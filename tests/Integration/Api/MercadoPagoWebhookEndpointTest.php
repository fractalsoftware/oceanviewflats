<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Integration\Api;

use OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender;
use OceanViewFlats\Domain\Payment\InMemoryPaymentGateway;
use OceanViewFlats\Domain\Reservation\ActorContext;
use OceanViewFlats\Infrastructure\Reservation\ReservationLifecycleEngineFactory;
use OceanViewFlats\Domain\Payment\WebhookSettlementResult;
use OceanViewFlats\Tests\Support\PdoQueryAssertionsTrait;
use OceanViewFlats\Tests\Support\RelativeStayDates;
use PDO;
use PHPUnit\Framework\TestCase;

final class MercadoPagoWebhookEndpointTest extends TestCase
{
    use PdoQueryAssertionsTrait;
    private string $dbFile;
    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbFile = sys_get_temp_dir() . '/ovf_webhook_test_' . uniqid('', true) . '.sqlite';
        $this->pdo = new PDO('sqlite:' . $this->dbFile, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $this->pdo->exec('
            CREATE TABLE reservations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reservation_uid TEXT NOT NULL UNIQUE,
                property_id TEXT NOT NULL,
                guest_name TEXT NOT NULL,
                guest_email TEXT NOT NULL,
                guest_phone TEXT NOT NULL,
                check_in TEXT NOT NULL,
                check_out TEXT NOT NULL,
                total_price REAL NOT NULL,
                refunded_amount REAL NOT NULL DEFAULT 0.00,
                status TEXT NOT NULL,
                source TEXT NOT NULL DEFAULT "web",
                external_confirmation_code TEXT DEFAULT NULL,
                channel_block_uid TEXT DEFAULT NULL,
                mercadopago_preference_id TEXT DEFAULT NULL,
                mercadopago_payment_id TEXT DEFAULT NULL,
                payment_status TEXT DEFAULT NULL,
                payment_method_id TEXT DEFAULT NULL,
                payment_detail TEXT DEFAULT NULL,
                notes TEXT DEFAULT NULL,
                lang TEXT DEFAULT "en",
                registry_completed INTEGER DEFAULT 0,
                door_code TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE reservation_refunds (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reservation_uid TEXT NOT NULL,
                mercadopago_refund_id TEXT UNIQUE DEFAULT NULL,
                mercadopago_payment_id TEXT NOT NULL,
                amount REAL NOT NULL,
                status TEXT NOT NULL DEFAULT "approved",
                reason TEXT DEFAULT NULL,
                source TEXT NOT NULL DEFAULT "mercadopago_webhook",
                admin_user_id INTEGER DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE admin_audit_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                admin_user_id INTEGER DEFAULT NULL,
                action TEXT NOT NULL,
                entity_type TEXT NOT NULL,
                entity_id TEXT NOT NULL,
                payload_before TEXT DEFAULT NULL,
                payload_after TEXT DEFAULT NULL,
                ip_address TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
        ');

        foreach (['ovf_webhook_rate_limits.json', 'ovf_webhook_anomaly_throttle.json', 'ovf_api_abuse_strikes.json'] as $tempFile) {
            $path = sys_get_temp_dir() . '/' . $tempFile;
            if (file_exists($path)) {
                @unlink($path);
            }
        }
    }

    protected function tearDown(): void
    {
        if (file_exists($this->dbFile)) {
            @unlink($this->dbFile);
        }
        foreach (['ovf_webhook_rate_limits.json', 'ovf_webhook_anomaly_throttle.json', 'ovf_api_abuse_strikes.json'] as $tempFile) {
            $path = sys_get_temp_dir() . '/' . $tempFile;
            if (file_exists($path)) {
                @unlink($path);
            }
        }
        parent::tearDown();
    }

    /**
     * Rule 1: Resurrection Defense.
     * When a webhook payment approved event arrives for a reservation that is already 'cancelled',
     * the webhook must ignore it and refuse resurrection.
     */
    public function testResurrectionDefenseRule1CancelledReservationRefusesApprovalResurrection(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(20, 5);
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, payment_status, mercadopago_payment_id)
            VALUES ('ovf-resurrect-guard', '1606', 'Guarded Guest', 'guard@example.com', '+573001112233', '{$checkIn}', '{$checkOut}', 1500000.00, 'cancelled', 'cancelled', '99887766');
        ");

        $paymentPayload = [
            'id' => '99887766',
            'status' => 'approved',
            'status_detail' => 'accredited',
            'external_reference' => 'ovf-resurrect-guard',
            'transaction_amount' => 1500000.00,
            'transaction_amount_refunded' => 0.0,
            'payment_method_id' => 'visa',
        ];

        $res = $this->callWebhook('99887766', $paymentPayload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success'] ?? false);
        $this->assertSame('ignored_cancelled_terminal', $res['json']['status'] ?? null);

        // Verify database state remains cancelled
        $stmt = $this->assertQuery($this->pdo, "SELECT status, payment_status FROM reservations WHERE reservation_uid = 'ovf-resurrect-guard'");
        $row = $stmt->fetch();
        $this->assertIsArray($row);
        $this->assertSame('cancelled', $row['status']);
    }

    /**
     * Rule 2: External Full Refund Synchronization.
     * When an external full refund webhook arrives for a 'confirmed' reservation,
     * the webhook must auto-cancel the reservation, update refunded_amount, record the refund row,
     * and log an audit trail event.
     */
    public function testExternalFullRefundRule2AutoCancelsConfirmedReservationAndReleasesDates(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(30, 4);
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, payment_status, mercadopago_payment_id)
            VALUES ('ovf-external-refund', '1707', 'Refunder Guest', 'ref@example.com', '+573001112233', '{$checkIn}', '{$checkOut}', 1200000.00, 'confirmed', 'approved', '88776655');
        ");

        $paymentPayload = [
            'id' => '88776655',
            'status' => 'refunded',
            'status_detail' => 'refunded',
            'external_reference' => 'ovf-external-refund',
            'transaction_amount' => 1200000.00,
            'transaction_amount_refunded' => 1200000.00,
            'payment_method_id' => 'pse',
            'refunds' => [
                [
                    'id' => 771122,
                    'payment_id' => 88776655,
                    'amount' => 1200000.00,
                    'status' => 'approved',
                ],
            ],
        ];

        $res = $this->callWebhook('88776655', $paymentPayload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success'] ?? false);
        $this->assertSame(WebhookSettlementResult::STATUS_REFUND_CANCELLED, $res['json']['status'] ?? null);
        $this->assertSame('cancelled', $res['json']['data']['reservation_status'] ?? ($res['json']['reservation_status'] ?? null));

        // Verify reservation updated to cancelled
        $stmt = $this->assertQuery($this->pdo, "SELECT status, payment_status, refunded_amount, notes FROM reservations WHERE reservation_uid = 'ovf-external-refund'");
        $row = $stmt->fetch();
        $this->assertIsArray($row);
        $this->assertSame('cancelled', $row['status']);
        $this->assertSame('refunded', $row['payment_status']);
        $this->assertEquals(1200000.00, (float) $row['refunded_amount']);
        $this->assertStringContainsString('External Refund Sync', (string) $row['notes']);

        // Verify reservation_refunds record created
        $stmt = $this->assertQuery($this->pdo, "SELECT * FROM reservation_refunds WHERE reservation_uid = 'ovf-external-refund'");
        $refundRow = $stmt->fetch();
        $this->assertIsArray($refundRow);
        $this->assertSame('771122', (string) $refundRow['mercadopago_refund_id']);
        $this->assertEquals(1200000.00, (float) $refundRow['amount']);
        $this->assertSame('mercadopago_webhook', $refundRow['source']);

        // Verify audit log created
        $stmt = $this->assertQuery($this->pdo, "SELECT action FROM admin_audit_logs WHERE entity_id = 'ovf-external-refund' ORDER BY id ASC");
        $actions = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $this->assertTrue(in_array('refund_cancellation', $actions, true) || in_array('external_refund_cancellation', $actions, true));
    }

    /**
     * External Full Refund triggers localized cancellation email notification and audit log.
     */
    public function testExternalFullRefundDispatchesCancellationEmailNotificationAndRecordsAuditLog(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(30, 4);
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, payment_status, mercadopago_payment_id, lang)
            VALUES ('ovf-ext-email-test', '1707', 'Maria Host', 'maria@example.com', '+573009998877', '{$checkIn}', '{$checkOut}', 1200000.00, 'confirmed', 'approved', '99881122', 'es');
        ");

        $paymentPayload = [
            'id' => '99881122',
            'status' => 'refunded',
            'status_detail' => 'refunded',
            'external_reference' => 'ovf-ext-email-test',
            'transaction_amount' => 1200000.00,
            'transaction_amount_refunded' => 1200000.00,
            'payment_method_id' => 'pse',
            'refunds' => [
                [
                    'id' => 881122,
                    'payment_id' => 99881122,
                    'amount' => 1200000.00,
                    'status' => 'approved',
                ],
            ],
        ];

        $res = $this->callWebhook('99881122', $paymentPayload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success'] ?? false);

        // Verify audit logs
        $stmt = $this->assertQuery($this->pdo, "SELECT action, payload_after FROM admin_audit_logs WHERE entity_id = 'ovf-ext-email-test' ORDER BY id ASC");
        $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $actions = array_column($logs, 'action');
        $this->assertTrue(in_array('refund_cancellation', $actions, true) || in_array('external_refund_cancellation', $actions, true));
        $this->assertContains('cancellation_email_sent', $actions);

        $emailLog = null;
        foreach ($logs as $log) {
            if ($log['action'] === 'cancellation_email_sent') {
                $emailLog = json_decode((string) $log['payload_after'], true);
                break;
            }
        }
        $this->assertNotNull($emailLog);
        $this->assertSame('m****@example.com', $emailLog['recipient']);
        $this->assertStringNotContainsString('maria@example.com', (string) json_encode($emailLog));
        $this->assertEquals(1200000.0, (float) $emailLog['refund_amount']);
        $this->assertEquals(0.0, (float) $emailLog['policy_retention']);
        $this->assertSame('mercadopago_webhook', $emailLog['trigger']);
    }

    /**
     * External Partial Refund Synchronization.
     * When a partial refund arrives for a 'confirmed' reservation,
     * status stays confirmed, but payment_status becomes partially_refunded and refund item is recorded.
     */
    public function testExternalPartialRefundUpdatesRefundedAmountAndRetainsConfirmedStay(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(40, 5);
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, payment_status, mercadopago_payment_id)
            VALUES ('ovf-partial-sync', '1606', 'Partial Guest', 'part@example.com', '+573001112233', '{$checkIn}', '{$checkOut}', 2000000.00, 'confirmed', 'approved', '66554433');
        ");

        $paymentPayload = [
            'id' => '66554433',
            'status' => 'approved',
            'status_detail' => 'partially_refunded',
            'external_reference' => 'ovf-partial-sync',
            'transaction_amount' => 2000000.00,
            'transaction_amount_refunded' => 500000.00,
            'payment_method_id' => 'visa',
            'refunds' => [
                [
                    'id' => 332211,
                    'payment_id' => 66554433,
                    'amount' => 500000.00,
                    'status' => 'approved',
                ],
            ],
        ];

        $res = $this->callWebhook('66554433', $paymentPayload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success'] ?? false);
        $this->assertSame(WebhookSettlementResult::STATUS_PARTIAL_REFUND_SYNCED, $res['json']['status'] ?? null);
        $this->assertSame('confirmed', $res['json']['data']['reservation_status'] ?? ($res['json']['reservation_status'] ?? null));

        // Verify reservation stayed confirmed
        $stmt = $this->assertQuery($this->pdo, "SELECT status, payment_status, refunded_amount FROM reservations WHERE reservation_uid = 'ovf-partial-sync'");
        $row = $stmt->fetch();
        $this->assertIsArray($row);
        $this->assertSame('confirmed', $row['status']);
        $this->assertSame('partially_refunded', $row['payment_status']);
        $this->assertEquals(500000.00, (float) $row['refunded_amount']);

        // Verify refund recorded
        $stmt = $this->assertQuery($this->pdo, "SELECT * FROM reservation_refunds WHERE reservation_uid = 'ovf-partial-sync'");
        $refundRow = $stmt->fetch();
        $this->assertIsArray($refundRow);
        $this->assertSame('332211', (string) $refundRow['mercadopago_refund_id']);
        $this->assertEquals(500000.00, (float) $refundRow['amount']);
    }

    /**
     * Partial refund on an already cancelled reservation does NOT resurrect it.
     */
    public function testPartialRefundOnCancelledReservationDoesNotResurrect(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(46, 4);
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, payment_status, mercadopago_payment_id)
            VALUES ('ovf-cancel-partial', '1606', 'Cancel Part Guest', 'cpart@example.com', '+573001112233', '{$checkIn}', '{$checkOut}', 1000000.00, 'cancelled', 'cancelled', '55443322');
        ");

        $paymentPayload = [
            'id' => '55443322',
            'status' => 'partially_refunded',
            'status_detail' => 'partially_refunded',
            'external_reference' => 'ovf-cancel-partial',
            'transaction_amount' => 1000000.00,
            'transaction_amount_refunded' => 400000.00,
            'refunds' => [
                [
                    'id' => 443322,
                    'amount' => 400000.00,
                ],
            ],
        ];

        $res = $this->callWebhook('55443322', $paymentPayload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $stmt = $this->assertQuery($this->pdo, "SELECT status, payment_status, refunded_amount FROM reservations WHERE reservation_uid = 'ovf-cancel-partial'");
        $row = $stmt->fetch();
        $this->assertIsArray($row);
        $this->assertSame('cancelled', $row['status']);
        $this->assertSame('partially_refunded', $row['payment_status']);
        $this->assertEquals(400000.00, (float) $row['refunded_amount']);
    }

    /**
     * Full refund on an already cancelled reservation syncs refund line items without error.
     */
    public function testFullRefundOnAlreadyCancelledReservationSyncsRefundItems(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(52, 4);
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, payment_status, mercadopago_payment_id)
            VALUES ('ovf-already-cancel', '1707', 'Already Cancelled', 'ac@example.com', '+573001112233', '{$checkIn}', '{$checkOut}', 1500000.00, 'cancelled', 'cancelled', '44332211');
        ");

        $paymentPayload = [
            'id' => '44332211',
            'status' => 'refunded',
            'status_detail' => 'refunded',
            'external_reference' => 'ovf-already-cancel',
            'transaction_amount' => 1500000.00,
            'transaction_amount_refunded' => 1500000.00,
            'refunds' => [
                [
                    'id' => 556677,
                    'amount' => 1500000.00,
                ],
            ],
        ];

        $res = $this->callWebhook('44332211', $paymentPayload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $stmt = $this->assertQuery($this->pdo, "SELECT status, payment_status, refunded_amount FROM reservations WHERE reservation_uid = 'ovf-already-cancel'");
        $row = $stmt->fetch();
        $this->assertIsArray($row);
        $this->assertSame('cancelled', $row['status']);
        $this->assertSame('refunded', $row['payment_status']);
        $this->assertEquals(1500000.00, (float) $row['refunded_amount']);

        $stmt = $this->assertQuery($this->pdo, "SELECT * FROM reservation_refunds WHERE reservation_uid = 'ovf-already-cancel'");
        $refundRow = $stmt->fetch();
        $this->assertIsArray($refundRow);
        $this->assertSame('556677', (string) $refundRow['mercadopago_refund_id']);
    }

    /**
     * Initial approval confirms pending_payment reservation.
     */
    public function testApprovedWebhookConfirmsPendingPaymentReservation(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(58, 3);
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, payment_status)
            VALUES ('ovf-pending-approve', '1606', 'Pending Guest', 'pending@example.com', '+573001112233', '{$checkIn}', '{$checkOut}', 750000.00, 'pending_payment', 'pending');
        ");

        $paymentPayload = [
            'id' => '33445566',
            'status' => 'approved',
            'status_detail' => 'accredited',
            'external_reference' => 'ovf-pending-approve',
            'transaction_amount' => 750000.00,
            'transaction_amount_refunded' => 0.0,
            'currency_id' => 'COP',
            'payment_method_id' => 'pse',
        ];

        $res = $this->callWebhook('33445566', $paymentPayload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $stmt = $this->assertQuery($this->pdo, "SELECT status, payment_status, mercadopago_payment_id FROM reservations WHERE reservation_uid = 'ovf-pending-approve'");
        $row = $stmt->fetch();
        $this->assertIsArray($row);
        $this->assertSame('confirmed', $row['status']);
        $this->assertSame('approved', $row['payment_status']);
        $this->assertSame('33445566', (string) $row['mercadopago_payment_id']);
    }

    /**
     * Testing FUND, SECU, CALL, EXPI, FORM, OTHE scenarios (Rejected payments).
     * The processor should return unhandledStatus and keep the reservation pending.
     */
    public function testRejectedPaymentWebhookLeavesReservationPending(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(58, 3);
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, payment_status)
            VALUES ('ovf-pending-rejected', '1606', 'Rejected Guest', 'rejected@example.com', '+573001112233', '{$checkIn}', '{$checkOut}', 750000.00, 'pending_payment', 'pending');
        ");

        $paymentPayload = [
            'id' => '11223344',
            'status' => 'rejected',
            'status_detail' => 'cc_rejected_insufficient_amount', // FUND simulation
            'external_reference' => 'ovf-pending-rejected',
            'transaction_amount' => 750000.00,
            'transaction_amount_refunded' => 0.0,
            'payment_method_id' => 'mastercard',
        ];

        $res = $this->callWebhook('11223344', $paymentPayload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame('rejected', $res['json']['status'] ?? null);

        // Assert reservation was NOT modified
        $stmt = $this->assertQuery($this->pdo, "SELECT status, payment_status, mercadopago_payment_id FROM reservations WHERE reservation_uid = 'ovf-pending-rejected'");
        $row = $stmt->fetch();
        $this->assertSame('pending_payment', $row['status']);
        $this->assertSame('pending', $row['payment_status']);
        $this->assertNull($row['mercadopago_payment_id']); // Not confirmed
    }

    /**
     * Testing CONT scenario (Pending / in_process payment).
     * The processor should return unhandledStatus and keep the reservation pending without side-effects.
     */
    public function testInProcessPaymentWebhookLeavesReservationPending(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(58, 3);
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, payment_status)
            VALUES ('ovf-pending-cont', '1606', 'CONT Guest', 'cont@example.com', '+573001112233', '{$checkIn}', '{$checkOut}', 750000.00, 'pending_payment', 'pending');
        ");

        $paymentPayload = [
            'id' => '55667788',
            'status' => 'in_process',
            'status_detail' => 'pending_contingency', // CONT simulation
            'external_reference' => 'ovf-pending-cont',
            'transaction_amount' => 750000.00,
            'transaction_amount_refunded' => 0.0,
            'currency_id' => 'COP',
            'payment_method_id' => 'visa',
        ];

        $res = $this->callWebhook('55667788', $paymentPayload);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame('in_process', $res['json']['status'] ?? null);

        // Assert reservation was NOT modified
        $stmt = $this->assertQuery($this->pdo, "SELECT status, payment_status, mercadopago_payment_id FROM reservations WHERE reservation_uid = 'ovf-pending-cont'");
        $row = $stmt->fetch();
        $this->assertSame('pending_payment', $row['status']);
        $this->assertSame('pending', $row['payment_status']);
        $this->assertNull($row['mercadopago_payment_id']); // Not confirmed
    }

    /**
     * Valid x-signature and x-request-id headers pass HTTP boundary verification and settle the payment.
     */
    public function testWebhookHttpEndpointAcceptsValidSignatureAndConfirmsReservation(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(58, 3);
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, payment_status)
            VALUES ('ovf-sig-valid', '1606', 'Signed Guest', 'signed@example.com', '+573001112233', '{$checkIn}', '{$checkOut}', 750000.00, 'pending_payment', 'pending');
        ");

        $paymentId = '77889900';
        $secret = 'test_mp_webhook_secret_key_2026';
        $requestId = 'req-valid-12345';
        $ts = (string) time();
        $manifest = "id:{$paymentId};request-id:{$requestId};ts:{$ts};";
        $v1 = hash_hmac('sha256', $manifest, $secret);

        $paymentPayload = [
            'id' => $paymentId,
            'status' => 'approved',
            'status_detail' => 'accredited',
            'external_reference' => 'ovf-sig-valid',
            'transaction_amount' => 750000.00,
            'transaction_amount_refunded' => 0.0,
            'currency_id' => 'COP',
            'payment_method_id' => 'visa',
        ];

        $res = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => $paymentId]],
            query: [],
            server: [
                'HTTP_X_SIGNATURE' => "ts={$ts},v1={$v1}",
                'HTTP_X_REQUEST_ID' => $requestId,
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
            ],
            stagedPayment: $paymentPayload,
            injectTestPdo: true
        );

        $this->assertSame(200, $res['statusCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success'] ?? false);
        $this->assertSame('confirmed', $res['json']['status'] ?? null);

        $stmt = $this->assertQuery($this->pdo, "SELECT status, payment_status, mercadopago_payment_id FROM reservations WHERE reservation_uid = 'ovf-sig-valid'");
        $row = $stmt->fetch();
        $this->assertIsArray($row);
        $this->assertSame('confirmed', $row['status']);
        $this->assertSame('approved', $row['payment_status']);
        $this->assertSame($paymentId, (string) $row['mercadopago_payment_id']);
    }

    /**
     * Missing x-signature or x-request-id headers are rejected with 403 Forbidden and error_log before DB connection.
     */
    public function testWebhookHttpEndpointRejectsMissingSignatureOrRequestIdHeadersWith403(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(58, 3);
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, payment_status)
            VALUES ('ovf-sig-missing', '1606', 'Missing Header Guest', 'missing@example.com', '+573001112233', '{$checkIn}', '{$checkOut}', 750000.00, 'pending_payment', 'pending');
        ");

        $paymentId = '77889901';
        $secret = 'test_mp_webhook_secret_key_2026';
        $requestId = 'req-missing-12345';
        $ts = '1704908010';
        $manifest = "id:{$paymentId};request-id:{$requestId};ts:{$ts};";
        $v1 = hash_hmac('sha256', $manifest, $secret);

        // 1. Missing x-signature header (with unreachable DB_HOST and no TEST_PDO to prove DB connection is never opened)
        $resMissingSig = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => $paymentId]],
            query: [],
            server: [
                'HTTP_X_REQUEST_ID' => $requestId,
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
                'DB_HOST' => 'unreachable.invalid.local',
            ],
            stagedPayment: null,
            injectTestPdo: false
        );

        $this->assertSame(403, $resMissingSig['statusCode']);
        $this->assertIsArray($resMissingSig['json']);
        $this->assertFalse($resMissingSig['json']['success'] ?? true);
        $this->assertStringContainsString('[MercadoPago Webhook Security]', $resMissingSig['stderr']);

        // 2. Missing x-request-id header
        $resMissingReqId = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => $paymentId]],
            query: [],
            server: [
                'HTTP_X_SIGNATURE' => "ts={$ts},v1={$v1}",
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
                'DB_HOST' => 'unreachable.invalid.local',
            ],
            stagedPayment: null,
            injectTestPdo: false
        );

        $this->assertSame(403, $resMissingReqId['statusCode']);
        $this->assertIsArray($resMissingReqId['json']);
        $this->assertFalse($resMissingReqId['json']['success'] ?? true);
        $this->assertStringContainsString('[MercadoPago Webhook Security]', $resMissingReqId['stderr']);
        // Pre-throttle guard must prevent repeat DB connection attempts on already-throttled 403 floods
        $this->assertStringNotContainsString('[MercadoPago Webhook Security Alert Skipped]', $resMissingReqId['stderr']);

        // Verify no database side-effects occurred
        $stmt = $this->assertQuery($this->pdo, "SELECT status, payment_status, mercadopago_payment_id FROM reservations WHERE reservation_uid = 'ovf-sig-missing'");
        $row = $stmt->fetch();
        $this->assertIsArray($row);
        $this->assertSame('pending_payment', $row['status']);
        $this->assertSame('pending', $row['payment_status']);
        $this->assertNull($row['mercadopago_payment_id']);
    }

    /**
     * Invalid x-signature (tampered payment ID, wrong hash, or altered timestamp) returns 403 Forbidden
     * and logs an error before opening any database connection.
     */
    public function testWebhookHttpEndpointRejectsInvalidSignatureWith403AndNoDatabaseSideEffects(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(58, 3);
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, payment_status)
            VALUES ('ovf-sig-tampered', '1606', 'Tampered Guest', 'tampered@example.com', '+573001112233', '{$checkIn}', '{$checkOut}', 750000.00, 'pending_payment', 'pending');
        ");

        $paymentId = '77889902';
        $secret = 'test_mp_webhook_secret_key_2026';
        $requestId = 'req-tampered-12345';
        $ts = '1704908010';
        $validManifest = "id:{$paymentId};request-id:{$requestId};ts:{$ts};";
        $validV1 = hash_hmac('sha256', $validManifest, $secret);

        // 1. Tampered payment ID in payload (signed for 77889902, payload sends 99999999)
        $resTamperedId = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => '99999999']],
            query: [],
            server: [
                'HTTP_X_SIGNATURE' => "ts={$ts},v1={$validV1}",
                'HTTP_X_REQUEST_ID' => $requestId,
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
                'DB_HOST' => 'unreachable.invalid.local',
            ],
            stagedPayment: null,
            injectTestPdo: false
        );

        $this->assertSame(403, $resTamperedId['statusCode']);
        $this->assertIsArray($resTamperedId['json']);
        $this->assertFalse($resTamperedId['json']['success'] ?? true);
        $this->assertStringContainsString('[MercadoPago Webhook Security]', $resTamperedId['stderr']);

        // 2. Wrong HMAC hash (v1 forged with wrong secret)
        $wrongV1 = hash_hmac('sha256', $validManifest, 'wrong_attacker_secret');
        $resWrongHash = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => $paymentId]],
            query: [],
            server: [
                'HTTP_X_SIGNATURE' => "ts={$ts},v1={$wrongV1}",
                'HTTP_X_REQUEST_ID' => $requestId,
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
                'DB_HOST' => 'unreachable.invalid.local',
            ],
            stagedPayment: null,
            injectTestPdo: false
        );

        $this->assertSame(403, $resWrongHash['statusCode']);
        $this->assertIsArray($resWrongHash['json']);
        $this->assertFalse($resWrongHash['json']['success'] ?? true);
        $this->assertStringContainsString('[MercadoPago Webhook Security]', $resWrongHash['stderr']);

        // 2b. Valid HMAC signature but expired timestamp (>5 min replay window)
        $staleTs = (string) (time() - 600);
        $staleManifest = "id:{$paymentId};request-id:{$requestId};ts:{$staleTs};";
        $staleV1 = hash_hmac('sha256', $staleManifest, $secret);
        $resExpiredTs = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => $paymentId]],
            query: [],
            server: [
                'HTTP_X_SIGNATURE' => "ts={$staleTs},v1={$staleV1}",
                'HTTP_X_REQUEST_ID' => $requestId,
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
                'DB_HOST' => 'unreachable.invalid.local',
            ],
            stagedPayment: null,
            injectTestPdo: false
        );
        $this->assertSame(403, $resExpiredTs['statusCode']);
        $this->assertIsArray($resExpiredTs['json']);
        $this->assertFalse($resExpiredTs['json']['success'] ?? true);
        $this->assertStringContainsString('Expired webhook signature', (string) ($resExpiredTs['json']['error'] ?? ''));

        // 3. Altered timestamp in x-signature header
        $resAlteredTs = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => $paymentId]],
            query: [],
            server: [
                'HTTP_X_SIGNATURE' => "ts=1704999999,v1={$validV1}",
                'HTTP_X_REQUEST_ID' => $requestId,
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
                'DB_HOST' => 'unreachable.invalid.local',
            ],
            stagedPayment: null,
            injectTestPdo: false
        );

        $this->assertSame(403, $resAlteredTs['statusCode']);
        $this->assertIsArray($resAlteredTs['json']);
        $this->assertFalse($resAlteredTs['json']['success'] ?? true);
        $this->assertStringContainsString('[MercadoPago Webhook Security]', $resAlteredTs['stderr']);

        // Verify reservation in database was never touched
        $stmt = $this->assertQuery($this->pdo, "SELECT status, payment_status, mercadopago_payment_id FROM reservations WHERE reservation_uid = 'ovf-sig-tampered'");
        $row = $stmt->fetch();
        $this->assertIsArray($row);
        $this->assertSame('pending_payment', $row['status']);
        $this->assertSame('pending', $row['payment_status']);
        $this->assertNull($row['mercadopago_payment_id']);
    }

    /**
     * Ticket #419: Subprocess HTTP tests for HMAC missing/invalid/expired signature anomalies
     * verifying RBAC ceiling (superadmin/admin only), hourly rolling throttling, and incident count.
     */
    public function testWebhookHttpEndpointHmacAndReplayRejectionsDispatchThrottledPrivilegedAlertsWithIncidentCount(): void
    {
        $this->seedNotificationSchemaAndUsers();

        $paymentId = '77889955';
        $secret = 'test_mp_webhook_secret_key_2026';
        $requestId = 'req-anomaly-419';
        $t0Iso = '2026-10-15T14:10:00-05:00';
        $t0Epoch = (new \DateTimeImmutable($t0Iso))->getTimestamp();

        // 1. Missing headers at 14:10 -> 403 + privileged alert (hmac_missing)
        $resMissing = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => $paymentId]],
            query: [],
            server: [
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
                'REMOTE_ADDR' => '198.51.100.44',
            ],
            stagedPayment: null,
            injectTestPdo: true,
            testNow: $t0Iso,
            captureEmails: true
        );
        $this->assertSame(403, $resMissing['statusCode']);
        $this->assertCount(2, $resMissing['emails']);
        $recipients = array_column($resMissing['emails'], 'to');
        sort($recipients);
        $this->assertSame(['admin@oceanviewflats.com', 'super@oceanviewflats.com'], $recipients);
        $this->assertStringContainsString('Missing HMAC Signature Headers', $resMissing['emails'][0]['subject']);
        $this->assertStringContainsString('198.51.100.44', $resMissing['emails'][0]['htmlBody']);
        $this->assertStringContainsString('HTTP Method', $resMissing['emails'][0]['htmlBody']);
        $this->assertStringContainsString('>POST<', $resMissing['emails'][0]['htmlBody']);
        $this->assertStringContainsString('method=POST', $resMissing['stderr']);

        // 2. Invalid HMAC at 14:11 -> separate anomaly type, sends immediately (1 incident)
        $resInvalid1 = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => $paymentId]],
            query: [],
            server: [
                'HTTP_X_SIGNATURE' => "ts={$t0Epoch},v1=deadbeef0000",
                'HTTP_X_REQUEST_ID' => $requestId,
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
                'REMOTE_ADDR' => '198.51.100.45',
            ],
            stagedPayment: null,
            injectTestPdo: true,
            testNow: '2026-10-15T14:11:00-05:00',
            captureEmails: true
        );
        $this->assertSame(403, $resInvalid1['statusCode']);
        $this->assertCount(2, $resInvalid1['emails']);
        $this->assertStringContainsString('Invalid HMAC Signature (1 incident)', $resInvalid1['emails'][0]['subject']);
        $this->assertStringContainsString('HTTP Method', $resInvalid1['emails'][0]['htmlBody']);
        $this->assertStringContainsString('>POST<', $resInvalid1['emails'][0]['htmlBody']);
        $this->assertStringContainsString('method=POST', $resInvalid1['stderr']);
        $this->assertStringNotContainsString($secret, $resInvalid1['emails'][0]['htmlBody']);

        // 3. Second & third invalid HMAC in same hour (14:15 & 14:25) -> throttled (0 emails)
        $resInvalid2 = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => $paymentId]],
            query: [],
            server: [
                'HTTP_X_SIGNATURE' => "ts={$t0Epoch},v1=deadbeef1111",
                'HTTP_X_REQUEST_ID' => $requestId,
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
            ],
            stagedPayment: null,
            injectTestPdo: true,
            testNow: '2026-10-15T14:15:00-05:00',
            captureEmails: true
        );
        $this->assertSame(403, $resInvalid2['statusCode']);
        $this->assertCount(0, $resInvalid2['emails']);

        $resInvalid3 = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => $paymentId]],
            query: [],
            server: [
                'HTTP_X_SIGNATURE' => "ts={$t0Epoch},v1=deadbeef2222",
                'HTTP_X_REQUEST_ID' => $requestId,
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
            ],
            stagedPayment: null,
            injectTestPdo: true,
            testNow: '2026-10-15T14:25:00-05:00',
            captureEmails: true
        );
        $this->assertSame(403, $resInvalid3['statusCode']);
        $this->assertCount(0, $resInvalid3['emails']);

        // 4. Expired HMAC timestamp at 14:26 -> separate anomaly type (hmac_expired), sends immediately
        $staleTs = (string) ($t0Epoch - 600);
        $staleManifest = "id:{$paymentId};request-id:{$requestId};ts:{$staleTs};";
        $staleV1 = hash_hmac('sha256', $staleManifest, $secret);
        $resExpired = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => $paymentId]],
            query: [],
            server: [
                'HTTP_X_SIGNATURE' => "ts={$staleTs},v1={$staleV1}",
                'HTTP_X_REQUEST_ID' => $requestId,
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
            ],
            stagedPayment: null,
            injectTestPdo: true,
            testNow: '2026-10-15T14:26:00-05:00',
            captureEmails: true
        );
        $this->assertSame(403, $resExpired['statusCode']);
        $this->assertCount(2, $resExpired['emails']);
        $this->assertStringContainsString('Expired Signature Timestamp', $resExpired['emails'][0]['subject']);
        $this->assertStringContainsString('HTTP Method', $resExpired['emails'][0]['htmlBody']);
        $this->assertStringContainsString('>POST<', $resExpired['emails'][0]['htmlBody']);
        $this->assertStringContainsString('method=POST', $resExpired['stderr']);

        // 5. Invalid HMAC in next rolling hour (15:15, >60m after 14:11) -> sends with 3 incidents!
        $resInvalidNextHour = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => $paymentId]],
            query: [],
            server: [
                'HTTP_X_SIGNATURE' => "ts={$t0Epoch},v1=deadbeef3333",
                'HTTP_X_REQUEST_ID' => $requestId,
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
            ],
            stagedPayment: null,
            injectTestPdo: true,
            testNow: '2026-10-15T15:15:00-05:00',
            captureEmails: true
        );
        $this->assertSame(403, $resInvalidNextHour['statusCode']);
        $this->assertCount(2, $resInvalidNextHour['emails']);
        $this->assertStringContainsString('(3 incidents)', $resInvalidNextHour['emails'][0]['subject']);
        $this->assertStringContainsString('3 incident(s)', $resInvalidNextHour['emails'][0]['htmlBody']);
    }

    /**
     * Ticket #419: Subprocess HTTP tests for currency mismatch, underpayment, Resurrection Defense,
     * and external refunds verifying RBAC exclusion, PII masking, audit logging, and deduplication.
     */
    public function testWebhookHttpEndpointIntegrityResurrectionAndExternalRefundAlerts(): void
    {
        $this->seedNotificationSchemaAndUsers();
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4);

        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, payment_status, door_code)
            VALUES
                ('ovf-http-pending', '1606', 'Pending Check', 'pending.secret@example.com', '+573001112233', '{$checkIn}', '{$checkOut}', 750000.00, 'pending_payment', 'pending', '011223#'),
                ('ovf-http-cancelled', '1707', 'Cancelled Check', 'cancelled.secret@example.com', '+573009998877', '{$checkIn}', '{$checkOut}', 950000.00, 'cancelled', 'cancelled', '044556#'),
                ('ovf-http-partial', '1606', 'Partial Check', 'partial.secret@example.com', '+573007776655', '{$checkIn}', '{$checkOut}', 1200000.00, 'confirmed', 'approved', '077889#');
        ");

        $secret = 'test_mp_webhook_secret_key_2026';
        $t0Iso = '2026-10-15T16:00:00-05:00';
        $t0Epoch = (new \DateTimeImmutable($t0Iso))->getTimestamp();

        $signHeaders = static function (string $paymentId, string $reqId) use ($secret, $t0Epoch): array {
            $ts = (string) $t0Epoch;
            $v1 = hash_hmac('sha256', "id:{$paymentId};request-id:{$reqId};ts:{$ts};", $secret);

            return [
                'HTTP_X_SIGNATURE' => "ts={$ts},v1={$v1}",
                'HTTP_X_REQUEST_ID' => $reqId,
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
            ];
        };

        // 1. Currency mismatch (USD != COP) -> 422 + privileged alert
        $resUsd = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => 'pay_usd_1']],
            query: [],
            server: $signHeaders('pay_usd_1', 'req-usd-1'),
            stagedPayment: [
                'id' => 'pay_usd_1',
                'status' => 'approved',
                'external_reference' => 'ovf-http-pending',
                'transaction_amount' => 750000.00,
                'currency_id' => 'USD',
                'payment_method_id' => 'visa',
            ],
            injectTestPdo: true,
            testNow: $t0Iso,
            captureEmails: true
        );
        $this->assertSame(422, $resUsd['statusCode'], $resUsd['stderr']);
        $this->assertCount(2, $resUsd['emails']);
        $this->assertStringContainsString('Currency Mismatch', $resUsd['emails'][0]['subject']);

        // 2. Underpayment (300,000 < 750,000 COP) -> 422 + privileged alert
        $resUnder = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => 'pay_under_1']],
            query: [],
            server: $signHeaders('pay_under_1', 'req-under-1'),
            stagedPayment: [
                'id' => 'pay_under_1',
                'status' => 'approved',
                'external_reference' => 'ovf-http-pending',
                'transaction_amount' => 300000.00,
                'currency_id' => 'COP',
                'payment_method_id' => 'visa',
            ],
            injectTestPdo: true,
            testNow: $t0Iso,
            captureEmails: true
        );
        $this->assertSame(422, $resUnder['statusCode'], $resUnder['stderr']);
        $this->assertCount(2, $resUnder['emails']);
        $this->assertStringContainsString('Underpayment Rejected', $resUnder['emails'][0]['subject']);

        // 3. Resurrection Defense hit -> 200 ignored_cancelled_terminal + audit log + masked privileged alert + replay dedupe
        $resResurrect1 = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => 'pay_res_1']],
            query: [],
            server: $signHeaders('pay_res_1', 'req-res-1'),
            stagedPayment: [
                'id' => 'pay_res_1',
                'status' => 'approved',
                'external_reference' => 'ovf-http-cancelled',
                'transaction_amount' => 950000.00,
                'currency_id' => 'COP',
                'payment_method_id' => 'visa',
            ],
            injectTestPdo: true,
            testNow: $t0Iso,
            captureEmails: true
        );
        $this->assertSame(200, $resResurrect1['statusCode'], $resResurrect1['stderr']);
        $this->assertSame('ignored_cancelled_terminal', $resResurrect1['json']['status'] ?? null);
        $this->assertCount(2, $resResurrect1['emails']);
        $recipients = array_column($resResurrect1['emails'], 'to');
        sort($recipients);
        $this->assertSame(['admin@oceanviewflats.com', 'super@oceanviewflats.com'], $recipients);
        $this->assertStringContainsString('c****@example.com', $resResurrect1['emails'][0]['htmlBody']);
        $this->assertStringNotContainsString('cancelled.secret@example.com', $resResurrect1['emails'][0]['htmlBody']);
        $this->assertStringNotContainsString('044556#', $resResurrect1['emails'][0]['htmlBody']);

        // Audit log persisted
        $auditStmt = $this->assertQuery(
            $this->pdo,
            "SELECT action, entity_type, entity_id FROM admin_audit_logs WHERE entity_id = 'ovf-http-cancelled' AND action = 'resurrection_defense_blocked'"
        );
        $auditRow = $auditStmt->fetch();
        $auditStmt->closeCursor();
        $this->assertIsArray($auditRow);
        $this->assertSame('reservation', $auditRow['entity_type']);

        // Replay of same Resurrection Defense payment ID sends 0 additional emails
        $resResurrect2 = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => 'pay_res_1']],
            query: [],
            server: $signHeaders('pay_res_1', 'req-res-2'),
            stagedPayment: [
                'id' => 'pay_res_1',
                'status' => 'approved',
                'external_reference' => 'ovf-http-cancelled',
                'transaction_amount' => 950000.00,
                'currency_id' => 'COP',
                'payment_method_id' => 'visa',
            ],
            injectTestPdo: true,
            testNow: $t0Iso,
            captureEmails: true
        );
        $this->assertSame(200, $resResurrect2['statusCode']);
        $this->assertCount(0, $resResurrect2['emails']);

        // 4. External partial refund -> 200 + privileged alert + replay dedupe
        $resPartial1 = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => 'pay_part_1']],
            query: [],
            server: $signHeaders('pay_part_1', 'req-part-1'),
            stagedPayment: [
                'id' => 'pay_part_1',
                'status' => 'partially_refunded',
                'external_reference' => 'ovf-http-partial',
                'transaction_amount' => 1200000.00,
                'transaction_amount_refunded' => 350000.00,
                'currency_id' => 'COP',
                'refunds' => [
                    ['id' => 991100, 'payment_id' => 'pay_part_1', 'amount' => 350000.00, 'status' => 'approved'],
                ],
            ],
            injectTestPdo: true,
            testNow: $t0Iso,
            captureEmails: true
        );
        $this->assertSame(200, $resPartial1['statusCode'], $resPartial1['stderr']);
        $this->assertCount(2, $resPartial1['emails']);
        $this->assertStringContainsString('External Partial Refund', $resPartial1['emails'][0]['subject']);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/ovf-http-partial', $resPartial1['emails'][0]['htmlBody']);
        $this->assertStringNotContainsString('partial.secret@example.com', $resPartial1['emails'][0]['htmlBody']);

        // Replay of exact same partial refund amount sends 0 emails
        $resPartial2 = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => 'pay_part_1']],
            query: [],
            server: $signHeaders('pay_part_1', 'req-part-2'),
            stagedPayment: [
                'id' => 'pay_part_1',
                'status' => 'partially_refunded',
                'external_reference' => 'ovf-http-partial',
                'transaction_amount' => 1200000.00,
                'transaction_amount_refunded' => 350000.00,
                'currency_id' => 'COP',
                'refunds' => [
                    ['id' => 991100, 'payment_id' => 'pay_part_1', 'amount' => 350000.00, 'status' => 'approved'],
                ],
            ],
            injectTestPdo: true,
            testNow: $t0Iso,
            captureEmails: true
        );
        $this->assertSame(200, $resPartial2['statusCode']);
        $this->assertCount(0, $resPartial2['emails']);
    }

    /**
     * Ticket #437: HTTP GET (and non-POST/OPTIONS methods) must fail immediately with 405 Method Not Allowed
     * before rate-limiting, DB access, HMAC verification, or privileged ADR 0017 alert dispatch.
     */
    public function testWebhookHttpEndpointRejectsNonPostMethodsWith405AndZeroAlertsOrDbConnections(): void
    {
        $this->seedNotificationSchemaAndUsers();
        $secret = 'test_mp_webhook_secret_key_2026';

        // 1. GET probe with injected PDO + email capture -> 405, zero emails, zero delivery rows, zero security logs
        $resGet = $this->callWebhookHttpEndpoint(
            body: [],
            query: ['id' => '99887700', 'topic' => 'payment'],
            server: [
                'REQUEST_METHOD' => 'GET',
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
                'REMOTE_ADDR' => '13.212.243.9',
            ],
            stagedPayment: null,
            injectTestPdo: true,
            testNow: '2026-10-15T14:30:00-05:00',
            captureEmails: true
        );
        $this->assertSame(405, $resGet['statusCode'], $resGet['stderr']);
        $this->assertIsArray($resGet['json']);
        $this->assertFalse($resGet['json']['success'] ?? true);
        $this->assertSame('Method Not Allowed', $resGet['json']['error'] ?? null);
        $this->assertCount(0, $resGet['emails']);
        $this->assertStringNotContainsString('[MercadoPago Webhook Security]', $resGet['stderr']);

        $deliveryCount = (int) $this->assertQuery(
            $this->pdo,
            'SELECT COUNT(*) FROM admin_notification_deliveries'
        )->fetchColumn();
        $this->assertSame(0, $deliveryCount);

        // 2. GET & PUT probes without TEST_PDO and unreachable DB_HOST -> 405, zero DB attempts, no throttle file created
        foreach (['GET', 'PUT', 'HEAD'] as $method) {
            $resOther = $this->callWebhookHttpEndpoint(
                body: [],
                query: ['id' => '99887701'],
                server: [
                    'REQUEST_METHOD' => $method,
                    'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
                    'DB_HOST' => 'unreachable.invalid.local',
                ],
                stagedPayment: null,
                injectTestPdo: false,
                captureEmails: true
            );
            $this->assertSame(405, $resOther['statusCode'], "Method {$method}: {$resOther['stderr']}");
            $this->assertCount(0, $resOther['emails']);
            $this->assertStringNotContainsString('[MercadoPago Webhook Security]', $resOther['stderr']);
            $this->assertStringNotContainsString('[MercadoPago Webhook Security Alert Skipped]', $resOther['stderr']);
        }
        $this->assertFileDoesNotExist(sys_get_temp_dir() . '/ovf_webhook_anomaly_throttle.json');

        // 3. OPTIONS preflight returns 200 with zero emails
        $resOptions = $this->callWebhookHttpEndpoint(
            body: [],
            query: [],
            server: [
                'REQUEST_METHOD' => 'OPTIONS',
                'DB_HOST' => 'unreachable.invalid.local',
            ],
            stagedPayment: null,
            injectTestPdo: false,
            captureEmails: true
        );
        $this->assertSame(200, $resOptions['statusCode'], $resOptions['stderr']);
        $this->assertCount(0, $resOptions['emails']);
    }

    /**
     * Ticket #437: Signed POST webhooks must resolve x-signature and x-request-id by falling through
     * empty/whitespace $_SERVER['HTTP_X_*'] values to $_SERVER['REDIRECT_HTTP_X_*'] and getallheaders().
     */
    public function testWebhookHttpEndpointResolvesSignatureHeadersThroughEmptyServerVarsRedirectAndRequestHeaders(): void
    {
        [$checkIn1, $checkOut1] = RelativeStayDates::future(62, 3);
        [$checkIn2, $checkOut2] = RelativeStayDates::future(67, 3);
        [$checkIn3, $checkOut3] = RelativeStayDates::future(72, 3);
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, payment_status)
            VALUES
                ('ovf-hdr-empty-fallback', '1606', 'Empty Fallback Guest', 'emptyfb@example.com', '+573001112233', '{$checkIn1}', '{$checkOut1}', 750000.00, 'pending_payment', 'pending'),
                ('ovf-hdr-redirect-only', '1707', 'Redirect Header Guest', 'redirect@example.com', '+573001112234', '{$checkIn2}', '{$checkOut2}', 850000.00, 'pending_payment', 'pending'),
                ('ovf-hdr-getallheaders', '1606', 'AllHeaders Guest', 'allhdr@example.com', '+573001112235', '{$checkIn3}', '{$checkOut3}', 900000.00, 'pending_payment', 'pending');
        ");

        $secret = 'test_mp_webhook_secret_key_2026';
        $ts = (string) time();

        // Case 1: Standard HTTP_X_* are empty strings, valid values supplied via REDIRECT_HTTP_X_*
        $payId1 = '77889961';
        $reqId1 = 'req-empty-fallback-1';
        $v1_1 = hash_hmac('sha256', "id:{$payId1};request-id:{$reqId1};ts:{$ts};", $secret);

        $res1 = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => $payId1]],
            query: [],
            server: [
                'HTTP_X_SIGNATURE' => '',
                'HTTP_X_REQUEST_ID' => '',
                'REDIRECT_HTTP_X_SIGNATURE' => "ts={$ts},v1={$v1_1}",
                'REDIRECT_HTTP_X_REQUEST_ID' => $reqId1,
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
            ],
            stagedPayment: [
                'id' => $payId1,
                'status' => 'approved',
                'status_detail' => 'accredited',
                'external_reference' => 'ovf-hdr-empty-fallback',
                'transaction_amount' => 750000.00,
                'transaction_amount_refunded' => 0.0,
                'currency_id' => 'COP',
                'payment_method_id' => 'visa',
            ],
            injectTestPdo: true
        );
        $this->assertSame(200, $res1['statusCode'], $res1['stderr']);
        $this->assertSame('confirmed', $res1['json']['status'] ?? null);

        // Case 2: Standard HTTP_X_* unset, valid values supplied strictly via REDIRECT_HTTP_X_*
        $payId2 = '77889962';
        $reqId2 = 'req-redirect-only-2';
        $v1_2 = hash_hmac('sha256', "id:{$payId2};request-id:{$reqId2};ts:{$ts};", $secret);

        $res2 = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => $payId2]],
            query: [],
            server: [
                'REDIRECT_HTTP_X_SIGNATURE' => "ts={$ts},v1={$v1_2}",
                'REDIRECT_HTTP_X_REQUEST_ID' => $reqId2,
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
            ],
            stagedPayment: [
                'id' => $payId2,
                'status' => 'approved',
                'status_detail' => 'accredited',
                'external_reference' => 'ovf-hdr-redirect-only',
                'transaction_amount' => 850000.00,
                'transaction_amount_refunded' => 0.0,
                'currency_id' => 'COP',
                'payment_method_id' => 'pse',
            ],
            injectTestPdo: true
        );
        $this->assertSame(200, $res2['statusCode'], $res2['stderr']);
        $this->assertSame('confirmed', $res2['json']['status'] ?? null);

        // Case 3: Both HTTP_X_* and REDIRECT_HTTP_X_* are empty/whitespace, resolved via mixed-case getallheaders()
        $payId3 = '77889963';
        $reqId3 = 'req-getallheaders-3';
        $v1_3 = hash_hmac('sha256', "id:{$payId3};request-id:{$reqId3};ts:{$ts};", $secret);

        $res3 = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => $payId3]],
            query: [],
            server: [
                'HTTP_X_SIGNATURE' => '   ',
                'HTTP_X_REQUEST_ID' => '',
                'REDIRECT_HTTP_X_SIGNATURE' => '',
                'REDIRECT_HTTP_X_REQUEST_ID' => '  ',
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
            ],
            stagedPayment: [
                'id' => $payId3,
                'status' => 'approved',
                'status_detail' => 'accredited',
                'external_reference' => 'ovf-hdr-getallheaders',
                'transaction_amount' => 900000.00,
                'transaction_amount_refunded' => 0.0,
                'currency_id' => 'COP',
                'payment_method_id' => 'visa',
            ],
            injectTestPdo: true,
            requestHeaders: [
                'X-Signature' => "ts={$ts},v1={$v1_3}",
                'X-Request-Id' => $reqId3,
            ]
        );
        $this->assertSame(200, $res3['statusCode'], $res3['stderr']);
        $this->assertSame('confirmed', $res3['json']['status'] ?? null);
    }

    /**
     * Spec #435 regression: Boolean data.id ({"data":{"id":true}}) must not be coerced to payment ID "1"
     * in fail-closed 403 logs or privileged ADR 0017 security anomaly alerts.
     */
    public function testWebhookHttpEndpointDoesNotCoerceBooleanPaymentIdToOneInLogsOrAlerts(): void
    {
        $this->seedNotificationSchemaAndUsers();
        $secret = 'test_mp_webhook_secret_key_2026';

        // 1. Missing HMAC headers with {"data":{"id":true}} -> 403 + alert without Payment ID "1"
        $resMissing = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => true]],
            query: [],
            server: [
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
                'REMOTE_ADDR' => '198.51.100.77',
            ],
            stagedPayment: null,
            injectTestPdo: true,
            testNow: '2026-10-15T14:40:00-05:00',
            captureEmails: true
        );
        $this->assertSame(403, $resMissing['statusCode'], $resMissing['stderr']);
        $this->assertIsArray($resMissing['json']);
        $this->assertFalse($resMissing['json']['success'] ?? true);
        $this->assertCount(2, $resMissing['emails']);
        $this->assertStringNotContainsString('Payment ID', $resMissing['emails'][0]['htmlBody']);
        $this->assertStringNotContainsString('>1<', $resMissing['emails'][0]['htmlBody']);

        // 2. Invalid HMAC signature with {"data":{"id":true}} -> 403 + log/alert without Payment ID "1"
        $tEpoch = (new \DateTimeImmutable('2026-10-15T14:41:00-05:00'))->getTimestamp();
        $resInvalid = $this->callWebhookHttpEndpoint(
            body: ['type' => 'payment', 'data' => ['id' => true]],
            query: [],
            server: [
                'HTTP_X_SIGNATURE' => "ts={$tEpoch},v1=deadbeef9999",
                'HTTP_X_REQUEST_ID' => 'req-bool-id-435',
                'MERCADOPAGO_WEBHOOK_SECRET' => $secret,
                'REMOTE_ADDR' => '198.51.100.78',
            ],
            stagedPayment: null,
            injectTestPdo: true,
            testNow: '2026-10-15T14:41:00-05:00',
            captureEmails: true
        );
        $this->assertSame(403, $resInvalid['statusCode'], $resInvalid['stderr']);
        $this->assertIsArray($resInvalid['json']);
        $this->assertFalse($resInvalid['json']['success'] ?? true);
        $this->assertCount(2, $resInvalid['emails']);
        $this->assertStringNotContainsString('Payment ID', $resInvalid['emails'][0]['htmlBody']);
        $this->assertStringNotContainsString('payment ID: 1', $resInvalid['stderr']);
    }

    private function seedNotificationSchemaAndUsers(): void
    {
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS admin_users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL DEFAULT '',
                name TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT 'admin',
                is_active INTEGER NOT NULL DEFAULT 1,
                failed_login_attempts INTEGER NOT NULL DEFAULT 0,
                locked_until TEXT DEFAULT NULL,
                last_login_at TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS admin_notification_preferences (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                admin_user_id INTEGER NOT NULL,
                category TEXT NOT NULL,
                is_enabled INTEGER NOT NULL DEFAULT 1,
                updated_by INTEGER DEFAULT NULL,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (admin_user_id, category)
            );

            CREATE TABLE IF NOT EXISTS admin_notification_deliveries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                dedupe_key TEXT NOT NULL,
                recipient_scope TEXT NOT NULL,
                category TEXT NOT NULL,
                event_type TEXT NOT NULL,
                recipient_user_id INTEGER DEFAULT NULL,
                recipient_email_masked TEXT NOT NULL,
                subject TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'sent',
                error_message TEXT DEFAULT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (dedupe_key, recipient_scope)
            );

            INSERT INTO admin_users (id, email, password_hash, name, role, is_active) VALUES
                (1, 'super@oceanviewflats.com', 'hash', 'Sofia Super', 'superadmin', 1),
                (2, 'admin@oceanviewflats.com', 'hash', 'Andres Admin', 'admin', 1),
                (3, 'manager@oceanviewflats.com', 'hash', 'Mateo Manager', 'manager', 1),
                (4, 'viewer@oceanviewflats.com', 'hash', 'Valeria Viewer', 'viewer', 1);
        ");
    }

    /**
     * Executes public/api/mercadopago-webhook.php via an isolated PHP subprocess to test the HTTP boundary.
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $query
     * @param array<string, string> $server
     * @param array<string, mixed>|null $stagedPayment
     * @param bool $injectTestPdo
     * @param array<string, string> $requestHeaders Optional mixed-case headers returned by a stub getallheaders() in CLI
     * @return array{exitCode: int, statusCode: int, stdout: string, stderr: string, json: ?array<string, mixed>, emails: list<array{to: string, subject: string, htmlBody: string, headers: array<string, string>}>}
     */
    private function callWebhookHttpEndpoint(
        array $body,
        array $query = [],
        array $server = [],
        ?array $stagedPayment = null,
        bool $injectTestPdo = true,
        ?string $testNow = null,
        bool $captureEmails = false,
        array $requestHeaders = []
    ): array {
        $rateLimitFile = sys_get_temp_dir() . '/ovf_webhook_rate_limits.json';
        if (file_exists($rateLimitFile)) {
            @unlink($rateLimitFile);
        }

        $statusFile = sys_get_temp_dir() . '/ovf_webhook_status_' . uniqid('', true) . '.txt';
        $errorLogFile = sys_get_temp_dir() . '/ovf_webhook_errlog_' . uniqid('', true) . '.log';
        $emailsFile = sys_get_temp_dir() . '/ovf_webhook_emails_' . uniqid('', true) . '.json';

        $defaultServer = [
            'REQUEST_METHOD' => 'POST',
            'REMOTE_ADDR' => '127.0.0.1',
        ];
        $mergedServer = array_merge($defaultServer, $server);

        $prependLines = [
            'ini_set("log_errors", "1");',
            'ini_set("error_log", ' . var_export($errorLogFile, true) . ');',
            'register_shutdown_function(static function (): void {',
            '    $code = http_response_code();',
            '    file_put_contents(' . var_export($statusFile, true) . ', (string) (is_int($code) ? $code : 200));',
            '    if (isset($GLOBALS["TEST_EMAIL_SENDER"]) && $GLOBALS["TEST_EMAIL_SENDER"] instanceof \OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender) {',
            '        file_put_contents(' . var_export($emailsFile, true) . ', json_encode($GLOBALS["TEST_EMAIL_SENDER"]->getSentMessages()));',
            '    }',
            '});',
            'require_once ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';',
        ];

        foreach ($mergedServer as $k => $v) {
            $prependLines[] = sprintf('$_SERVER[%s] = %s;', var_export($k, true), var_export($v, true));
            if (str_starts_with($k, 'MERCADOPAGO_') || str_starts_with($k, 'DB_')) {
                $prependLines[] = sprintf('$_ENV[%s] = %s;', var_export($k, true), var_export($v, true));
                $prependLines[] = sprintf('putenv(%s);', var_export($k . '=' . $v, true));
            }
        }

        $prependLines[] = sprintf('$_GET = %s;', var_export($query, true));

        if ($testNow !== null) {
            $prependLines[] = sprintf('$GLOBALS["TEST_NOW"] = %s;', var_export($testNow, true));
        }

        if ($injectTestPdo) {
            $prependLines[] = sprintf(
                '$GLOBALS["TEST_PDO"] = new PDO(%s, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);',
                var_export('sqlite:' . $this->dbFile, true)
            );
            $prependLines[] = '$GLOBALS["TEST_PDO"]->exec("PRAGMA busy_timeout = 5000");';
        }

        if ($captureEmails || $stagedPayment !== null) {
            $prependLines[] = '$GLOBALS["TEST_EMAIL_SENDER"] = new \OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender();';
        }

        if ($stagedPayment !== null) {
            $prependLines[] = '$gateway = new \OceanViewFlats\Domain\Payment\InMemoryPaymentGateway();';
            $prependLines[] = sprintf('$gateway->stagePaymentArray(%s);', var_export($stagedPayment, true));
            $prependLines[] = '$GLOBALS["TEST_PAYMENT_GATEWAY"] = $gateway;';
        }

        if ($requestHeaders !== []) {
            $prependLines[] = sprintf(
                'if (!function_exists("getallheaders")) { function getallheaders(): array { return %s; } }',
                var_export($requestHeaders, true)
            );
        }

        $prependLines[] = sprintf('require %s;', var_export(dirname(__DIR__, 3) . '/public/api/mercadopago-webhook.php', true));
        $phpCode = implode("\n", $prependLines);

        $process = proc_open(
            ['php', '-r', $phpCode],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes
        );

        if (!is_resource($process)) {
            $this->fail('Failed to spawn php process for mercadopago-webhook endpoint test.');
        }

        $jsonInput = json_encode($body);
        if ($jsonInput !== false) {
            fwrite($pipes[0], $jsonInput);
        }
        fclose($pipes[0]);

        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $statusCode = file_exists($statusFile) ? (int) trim((string) file_get_contents($statusFile)) : 200;
        $loggedErrors = file_exists($errorLogFile) ? (string) file_get_contents($errorLogFile) : '';
        /** @var list<array{to: string, subject: string, htmlBody: string, headers: array<string, string>}> $capturedEmails */
        $capturedEmails = [];
        if (file_exists($emailsFile)) {
            $decoded = json_decode((string) file_get_contents($emailsFile), true);
            if (is_array($decoded)) {
                foreach ($decoded as $item) {
                    if (is_array($item)) {
                        /** @var array<string, string> $headers */
                        $headers = is_array($item['headers'] ?? null) ? $item['headers'] : [];
                        $capturedEmails[] = [
                            'to' => (string) ($item['to'] ?? ''),
                            'subject' => (string) ($item['subject'] ?? ''),
                            'htmlBody' => (string) ($item['htmlBody'] ?? ''),
                            'headers' => $headers,
                        ];
                    }
                }
            }
        }
        @unlink($statusFile);
        @unlink($errorLogFile);
        @unlink($emailsFile);

        $decodedStdout = json_decode((string) $stdout, true);

        return [
            'exitCode' => $exitCode,
            'statusCode' => $statusCode,
            'stdout' => (string) $stdout,
            'stderr' => (string) $stderr . $loggedErrors,
            'json' => is_array($decodedStdout) ? $decodedStdout : null,
            'emails' => $capturedEmails,
        ];
    }

    /**
     * Helper to invoke settlement processor in memory without subprocesses.
     *
     * @param string $paymentId
     * @param array<string, mixed> $paymentData
     * @return array{exitCode: int, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    private function callWebhook(string $paymentId, array $paymentData): array
    {
        $gateway = new InMemoryPaymentGateway();
        $gateway->stagePaymentArray($paymentData);

        $engine = ReservationLifecycleEngineFactory::create($this->pdo, [
            'paymentGateway' => $gateway,
            'emailSender' => new InMemoryEmailSender(),
        ]);
        $result = $engine->reconcileWebhookPayment($paymentId, ActorContext::webhook());

        return [
            'exitCode' => $result->httpStatusCode < 500 ? 0 : 1,
            'stdout' => (string) json_encode($result->toArray()),
            'stderr' => '',
            'json' => $result->toArray(),
        ];
    }
}
