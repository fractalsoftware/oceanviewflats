<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Integration\Api;

use OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender;
use OceanViewFlats\Domain\Payment\BookingPaymentRequest;
use OceanViewFlats\Domain\Payment\InMemoryPaymentGateway;
use OceanViewFlats\Domain\Payment\PaymentGatewayResult;
use OceanViewFlats\Domain\Reservation\ReservationLifecycleEngineInterface;
use OceanViewFlats\Domain\Reservation\ReservationStatus;
use OceanViewFlats\Domain\Security\CaptchaChallengeService;
use OceanViewFlats\Infrastructure\Reservation\ReservationLifecycleEngineFactory;
use OceanViewFlats\Tests\Support\RelativeStayDates;
use PDO;
use PHPUnit\Framework\TestCase;

final class BookingPaymentEndpointTest extends TestCase
{
    private const TEST_CAPTCHA_SECRET = 'test-booking-payment-captcha-secret';

    private PDO $pdo;
    private InMemoryPaymentGateway $gateway;
    private InMemoryEmailSender $emailSender;
    private ReservationLifecycleEngineInterface $engine;
    private string $nonceStorePath;

    protected function setUp(): void
    {
        parent::setUp();
        @unlink(sys_get_temp_dir() . '/ovf_api_abuse_strikes.json');
        $this->nonceStorePath = sys_get_temp_dir() . '/ovf_test_booking_nonces_' . bin2hex(random_bytes(6)) . '/store.json';

        // 1. In-memory SQLite database
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->createSchema();

        // 2. Dependencies
        $this->gateway = new InMemoryPaymentGateway();
        $this->emailSender = new InMemoryEmailSender();

        $this->engine = ReservationLifecycleEngineFactory::create($this->pdo, [
            'paymentGateway' => $this->gateway,
            'emailSender' => $this->emailSender,
            'publicSiteUrl' => 'https://oceanviewflats.com',
            'hostNotificationEmail' => 'reservas@oceanviewflats.com',
        ]);
    }

    private function createSchema(): void
    {
        $this->pdo->exec("
            CREATE TABLE reservations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reservation_uid TEXT UNIQUE,
                property_id TEXT,
                guest_name TEXT,
                guest_email TEXT,
                guest_phone TEXT,
                check_in TEXT,
                check_out TEXT,
                total_price REAL,
                refunded_amount REAL DEFAULT 0.0,
                status TEXT,
                payment_method_id TEXT,
                mercadopago_preference_id TEXT,
                mercadopago_payment_id TEXT,
                payment_status TEXT,
                payment_detail TEXT,
                notes TEXT,
                source TEXT DEFAULT 'web',
                external_confirmation_code TEXT DEFAULT NULL,
                channel_block_uid TEXT DEFAULT NULL,
                lang TEXT,
                registry_completed INTEGER DEFAULT 0,
                registry_completed_at TEXT,
                door_code TEXT,
                privacy_policy_version TEXT DEFAULT NULL,
                privacy_consent_at TEXT DEFAULT NULL,
                privacy_consent_ip TEXT DEFAULT NULL,
                pii_redacted_at TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE payment_idempotency (
                idempotency_key TEXT PRIMARY KEY,
                payment_id TEXT,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE admin_users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT NOT NULL UNIQUE
            );

            CREATE TABLE admin_audit_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                admin_user_id INTEGER,
                action TEXT,
                entity_type TEXT,
                entity_id TEXT,
                payload_before TEXT,
                payload_after TEXT,
                ip_address TEXT,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE calendar_blocks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                property_id TEXT NOT NULL,
                start_date TEXT NOT NULL,
                end_date TEXT NOT NULL,
                reason TEXT NOT NULL,
                created_by INTEGER DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE property_rates (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                property_id TEXT NOT NULL,
                start_date TEXT NOT NULL,
                end_date TEXT NOT NULL,
                season_name TEXT NOT NULL,
                price_per_night REAL NOT NULL,
                min_stay INTEGER NOT NULL DEFAULT 2,
                cleaning_fee REAL NOT NULL DEFAULT 0.0,
                created_by INTEGER DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
        ");
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createValidRequest(array $overrides = []): BookingPaymentRequest
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4);

        $data = array_merge([
            'property_id' => '1606',
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guest_name' => 'Carlos Rodriguez',
            'guest_email' => 'carlos@example.com',
            'guest_phone' => '+57 300 987 6543',
            'payment_method_id' => 'visa',
            'token' => 'tok_test_card_123',
            'installments' => 1,
            'lang' => 'en',
            'client_ip' => '190.24.12.34',
            'idempotency_key' => 'idem_' . bin2hex(random_bytes(6)),
            'privacy_consent' => true,
            'privacy_policy_version' => '2026-10',
        ], $overrides);

        return BookingPaymentRequest::fromArray($data);
    }

    /**
     * Card payment approved confirms booking and dispatches fulfillment emails.
     */
    public function testApprovedCreditCardPaymentConfirmsBookingAndDispatchesFulfillmentEmails(): void
    {
        $this->gateway->stageCreateResult(new PaymentGatewayResult(
            success: true,
            paymentId: 'pay_card_approved_101',
            status: 'approved',
            statusDetail: 'accredited',
            paymentMethodId: 'visa',
            transactionAmount: 1610000.0,
            externalResourceUrl: null,
            barcode: null,
            verificationCode: null,
            rawResponse: ['id' => 'pay_card_approved_101', 'status' => 'approved']
        ));

        $idempotencyKey = 'idem_card_valid_123';
        $request = $this->createValidRequest([
            'idempotency_key' => $idempotencyKey,
            'lang' => 'en',
        ]);

        $result = $this->engine->settleDirectCheckout($request);

        $this->assertTrue($result->success);
        $this->assertSame(200, $result->httpStatusCode);
        $this->assertSame('confirmed', $result->status);
        $this->assertNotNull($result->reservationUid);
        $this->assertSame('pay_card_approved_101', $result->extra['payment_id'] ?? null);
        $this->assertSame($result->reservationUid, $result->extra['reservation_code'] ?? null);

        // Verify gateway intent was recorded
        $intents = $this->gateway->getRecordedIntents();
        $this->assertCount(1, $intents);
        $this->assertSame('visa', $intents[0]->paymentMethodId);
        $this->assertSame('carlos@example.com', $intents[0]->payerEmail);
        $this->assertSame(
            'https://oceanviewflats.com/api/mercadopago-webhook.php?source_news=webhooks',
            $intents[0]->notificationUrl
        );
        $this->assertSame(
            'https://oceanviewflats.com/api/mercadopago-webhook.php?source_news=webhooks',
            $intents[0]->toArray()['notification_url'] ?? null
        );

        // Verify reservation in database
        $stmt = $this->pdo->prepare('SELECT * FROM reservations WHERE reservation_uid = :uid');
        $stmt->execute(['uid' => $result->reservationUid]);
        $row = $stmt->fetch();
        $this->assertIsArray($row);
        $this->assertSame(ReservationStatus::CONFIRMED->value, $row['status']);
        $this->assertSame('approved', $row['payment_status']);
        $this->assertSame('pay_card_approved_101', $row['mercadopago_payment_id']);
        $this->assertSame('1606', $row['property_id']);
        $this->assertSame('Carlos Rodriguez', $row['guest_name']);
        $this->assertSame('2026-10', $row['privacy_policy_version']);
        $this->assertNotEmpty($row['privacy_consent_at']);
        $this->assertSame('190.24.12.34', $row['privacy_consent_ip']);

        // Verify idempotency was saved
        $stmt = $this->pdo->prepare('SELECT payment_id FROM payment_idempotency WHERE idempotency_key = :k');
        $stmt->execute(['k' => $idempotencyKey]);
        $this->assertSame('pay_card_approved_101', $stmt->fetchColumn());

        // Verify audit log
        $auditStmt = $this->pdo->query('SELECT COUNT(*) FROM admin_audit_logs WHERE action = "reservation_confirmed"');
        $this->assertNotFalse($auditStmt);
        $auditCount = (int) $auditStmt->fetchColumn();
        $this->assertSame(1, $auditCount);

        // Verify emails were sent (guest + host)
        $sentEmails = $this->emailSender->getSentMessages();
        $this->assertCount(2, $sentEmails);
        // ADR 0001: Door codes must NEVER appear in confirmation emails
        foreach ($sentEmails as $email) {
            $this->assertStringNotContainsString('door code', strtolower($email['htmlBody']));
            $this->assertStringNotContainsString('smart lock', strtolower($email['htmlBody']));
        }
    }

    /**
     * PSE / cash voucher pending payment issues voucher and sends instructions.
     */
    public function testPendingPaymentForPseOrCashVoucherIssuesVoucherAndDispatchesInstructions(): void
    {
        $this->gateway->stageCreateResult(new PaymentGatewayResult(
            success: true,
            paymentId: 'pay_pse_pending_202',
            status: 'pending',
            statusDetail: 'pending_waiting_transfer',
            paymentMethodId: 'pse',
            transactionAmount: 1610000.0,
            externalResourceUrl: 'https://mercadopago.com/pse/redirect/202',
            barcode: null,
            verificationCode: null,
            rawResponse: ['id' => 'pay_pse_pending_202', 'status' => 'pending']
        ));

        $idempotencyKey = 'idem_pse_pending_456';
        $request = $this->createValidRequest([
            'payment_method_id' => 'pse',
            'token' => null,
            'idempotency_key' => $idempotencyKey,
            'lang' => 'es',
        ]);

        $result = $this->engine->settleDirectCheckout($request);

        $this->assertTrue($result->success);
        $this->assertSame(200, $result->httpStatusCode);
        $this->assertSame('pending_payment', $result->status);
        $this->assertNotNull($result->reservationUid);
        $this->assertSame('https://mercadopago.com/pse/redirect/202', $result->extra['external_resource_url'] ?? null);
        $this->assertSame('pay_pse_pending_202', $result->extra['payment_id'] ?? null);
        $this->assertSame($result->reservationUid, $result->extra['reservation_code'] ?? null);

        // Verify PSE gateway intent includes signed v2 webhook notification URL
        $intents = $this->gateway->getRecordedIntents();
        $this->assertCount(1, $intents);
        $this->assertSame('pse', $intents[0]->paymentMethodId);
        $this->assertSame(
            'https://oceanviewflats.com/api/mercadopago-webhook.php?source_news=webhooks',
            $intents[0]->notificationUrl
        );
        $this->assertSame(
            'https://oceanviewflats.com/api/mercadopago-webhook.php?source_news=webhooks',
            $intents[0]->toArray()['notification_url'] ?? null
        );

        // Verify reservation in database is pending_payment
        $stmt = $this->pdo->prepare('SELECT * FROM reservations WHERE reservation_uid = :uid');
        $stmt->execute(['uid' => $result->reservationUid]);
        $row = $stmt->fetch();
        $this->assertIsArray($row);
        $this->assertSame(ReservationStatus::PENDING_PAYMENT->value, $row['status']);
        $this->assertSame('pending', $row['payment_status']);
        $this->assertSame('pay_pse_pending_202', $row['mercadopago_payment_id']);

        // Verify instructions emails were dispatched (host notification + guest instructions)
        $sentEmails = $this->emailSender->getSentMessages();
        $this->assertCount(2, $sentEmails);
        $toAddresses = array_column($sentEmails, 'to');
        $this->assertContains('carlos@example.com', $toAddresses);
        $this->assertContains('reservas@oceanviewflats.com', $toAddresses);

        $guestEmail = null;
        foreach ($sentEmails as $email) {
            if ($email['to'] === 'carlos@example.com') {
                $guestEmail = $email;
                break;
            }
        }
        $this->assertNotNull($guestEmail);
        $this->assertStringContainsString('https://mercadopago.com/pse/redirect/202', $guestEmail['htmlBody']);

        // Verify audit log
        $auditStmt = $this->pdo->query('SELECT COUNT(*) FROM admin_audit_logs WHERE action = "direct_hold_created"');
        $this->assertNotFalse($auditStmt);
        $auditCount = (int) $auditStmt->fetchColumn();
        $this->assertSame(1, $auditCount);
    }

    /**
     * Cash voucher (Efecty) pending payment sends signed v2 webhook notification_url and preserves voucher hold flow.
     */
    public function testPendingCashVoucherPaymentSendsSignedWebhookNotificationUrl(): void
    {
        $this->gateway->stageCreateResult(new PaymentGatewayResult(
            success: true,
            paymentId: 'pay_efecty_pending_303',
            status: 'pending',
            statusDetail: 'pending_waiting_payment',
            paymentMethodId: 'efecty',
            transactionAmount: 1610000.0,
            externalResourceUrl: 'https://mercadopago.com/efecty/ticket/303',
            barcode: '303000999',
            verificationCode: 'VCH303',
            rawResponse: ['id' => 'pay_efecty_pending_303', 'status' => 'pending']
        ));

        $idempotencyKey = 'idem_efecty_303';
        $request = $this->createValidRequest([
            'payment_method_id' => 'efecty',
            'token' => null,
            'idempotency_key' => $idempotencyKey,
            'lang' => 'es',
        ]);

        $result = $this->engine->settleDirectCheckout($request);

        $this->assertTrue($result->success);
        $this->assertSame(200, $result->httpStatusCode);
        $this->assertSame('pending_payment', $result->status);
        $this->assertNotNull($result->reservationUid);
        $this->assertSame('https://mercadopago.com/efecty/ticket/303', $result->extra['printable_voucher_url'] ?? null);
        $this->assertSame('303000999', $result->extra['barcode'] ?? null);
        $this->assertSame('pay_efecty_pending_303', $result->extra['payment_id'] ?? null);

        $intents = $this->gateway->getRecordedIntents();
        $this->assertCount(1, $intents);
        $this->assertSame('efecty', $intents[0]->paymentMethodId);
        $this->assertSame(
            'https://oceanviewflats.com/api/mercadopago-webhook.php?source_news=webhooks',
            $intents[0]->notificationUrl
        );
        $this->assertSame(
            'https://oceanviewflats.com/api/mercadopago-webhook.php?source_news=webhooks',
            $intents[0]->toArray()['notification_url'] ?? null
        );

        $stmt = $this->pdo->prepare('SELECT status, payment_method_id, payment_status, mercadopago_payment_id FROM reservations WHERE reservation_uid = :uid');
        $stmt->execute(['uid' => $result->reservationUid]);
        $row = $stmt->fetch();
        $this->assertIsArray($row);
        $this->assertSame(ReservationStatus::PENDING_PAYMENT->value, $row['status']);
        $this->assertSame('efecty', $row['payment_method_id']);
        $this->assertSame('pending', $row['payment_status']);
        $this->assertSame('pay_efecty_pending_303', $row['mercadopago_payment_id']);
    }

    /**
     * Availability collision returns 409 conflict and prevents gateway charge.
     */
    public function testAvailabilityCollisionReturns409Conflict(): void
    {
        [$existingIn, $existingOut] = RelativeStayDates::future(47, 4);
        [$reqIn, $reqOut] = RelativeStayDates::future(45, 4);

        // Pre-insert an active confirmed reservation covering overlapping dates
        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, payment_status)
            VALUES ('ovf-exist-123', '1606', 'Existing Guest', 'exist@example.com', '+573001234567', '{$existingIn}', '{$existingOut}', 1500000.00, 'confirmed', 'approved');
        ");

        $request = $this->createValidRequest([
            'property_id' => '1606',
            'check_in' => $reqIn,
            'check_out' => $reqOut,
        ]);

        $result = $this->engine->settleDirectCheckout($request);

        $this->assertFalse($result->success);
        $this->assertSame(409, $result->httpStatusCode);
        $this->assertSame('error', $result->status);
        $this->assertStringContainsString('dates', strtolower($result->message));

        // Gateway should never have been invoked
        $this->assertEmpty($this->gateway->getRecordedIntents());
    }

    /**
     * Minimum stay violation returns 422 error.
     */
    public function testMinimumStayViolationReturns422Error(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 1);

        // Property 1606 requires at least 2 nights. Request only 1 night.
        $request = $this->createValidRequest([
            'property_id' => '1606',
            'check_in' => $checkIn,
            'check_out' => $checkOut, // 1 night
        ]);

        $result = $this->engine->settleDirectCheckout($request);

        $this->assertFalse($result->success);
        $this->assertSame(422, $result->httpStatusCode);
        $this->assertSame('error', $result->status);
        $this->assertStringContainsString('minimum stay', strtolower($result->message));

        // Gateway should never have been invoked
        $this->assertEmpty($this->gateway->getRecordedIntents());
    }

    /**
     * Invalid input validation rejects missing dates, short names, and invalid properties with 400.
     */
    public function testInvalidInputValidationRejectsInvalidParametersWith400(): void
    {
        // 1. Invalid property
        $resInvalidProp = $this->engine->settleDirectCheckout(
            $this->createValidRequest(['property_id' => '9999'])
        );
        $this->assertFalse($resInvalidProp->success);
        $this->assertSame(400, $resInvalidProp->httpStatusCode);

        // 2. Short guest name (< 3 characters)
        $resShortName = $this->engine->settleDirectCheckout(
            $this->createValidRequest(['guest_name' => 'Al'])
        );
        $this->assertFalse($resShortName->success);
        $this->assertSame(400, $resShortName->httpStatusCode);

        // 3. Invalid guest email
        $resBadEmail = $this->engine->settleDirectCheckout(
            $this->createValidRequest(['guest_email' => 'invalid-not-an-email'])
        );
        $this->assertFalse($resBadEmail->success);
        $this->assertSame(400, $resBadEmail->httpStatusCode);

        // 4. Missing / empty phone
        $resBadPhone = $this->engine->settleDirectCheckout(
            $this->createValidRequest(['guest_phone' => '12'])
        );
        $this->assertFalse($resBadPhone->success);
        $this->assertSame(400, $resBadPhone->httpStatusCode);

        // 5. Check-out date before or equal to check-in
        [$futureIn, $futureOut] = RelativeStayDates::future(45, 5);
        $resReversedDates = $this->engine->settleDirectCheckout(
            $this->createValidRequest(['check_in' => $futureOut, 'check_out' => $futureIn])
        );
        $this->assertFalse($resReversedDates->success);
        $this->assertSame(400, $resReversedDates->httpStatusCode);

        // 6. Past check-in date
        [$pastIn, $pastOut] = RelativeStayDates::past(30, 4);
        $resPastDate = $this->engine->settleDirectCheckout(
            $this->createValidRequest(['check_in' => $pastIn, 'check_out' => $pastOut])
        );
        $this->assertFalse($resPastDate->success);
        $this->assertSame(400, $resPastDate->httpStatusCode);

        // 7. Missing privacy consent (Ley 1581 of 2012)
        $resMissingConsent = $this->engine->settleDirectCheckout(
            $this->createValidRequest(['privacy_consent' => false])
        );
        $this->assertFalse($resMissingConsent->success);
        $this->assertSame(400, $resMissingConsent->httpStatusCode);
        $this->assertStringContainsString('personal data processing policy', strtolower($resMissingConsent->message));
    }

    /**
     * Replaying an already processed idempotency key returns existing payment without charging again.
     */
    public function testIdempotencyShieldPreventsDoubleChargingOnReplay(): void
    {
        // Stage pre-existing idempotency record
        $this->pdo->exec("
            INSERT INTO payment_idempotency (idempotency_key, payment_id)
            VALUES ('idem_replay_key_777', 'pay_already_processed_999');
        ");

        $request = $this->createValidRequest([
            'idempotency_key' => 'idem_replay_key_777',
        ]);

        $result = $this->engine->settleDirectCheckout($request);

        $this->assertTrue($result->success);
        $this->assertSame(200, $result->httpStatusCode);
        $this->assertSame('Payment already processed.', $result->message);
        $this->assertSame('pay_already_processed_999', $result->extra['payment_id'] ?? null);
        $this->assertEmpty($this->gateway->getRecordedIntents());
    }

    public function testIdempotencyShieldRespectsConfirmedReservationStatus(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4);
        $idempotencyKey = 'idem_replay_conf_777';
        $paymentId = 'pay_conf_888';
        $this->pdo->exec("INSERT INTO payment_idempotency (idempotency_key, payment_id) VALUES ('{$idempotencyKey}', '{$paymentId}')");
        $this->pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, mercadopago_payment_id)
            VALUES ('ovf_int_conf_1', '1606', 'Maria Gomez', 'maria@example.com', '+573009998888', '{$checkIn}', '{$checkOut}', 1610000, 'confirmed', '{$paymentId}')");

        $request = $this->createValidRequest([
            'idempotency_key' => $idempotencyKey,
        ]);

        $result = $this->engine->settleDirectCheckout($request);

        $this->assertTrue($result->success);
        $this->assertSame('confirmed', $result->status);
        $this->assertSame('Payment already processed.', $result->message);
        $this->assertSame('ovf_int_conf_1', $result->extra['reservation_code'] ?? null);
        $this->assertSame('confirmed', $result->extra['status'] ?? null);
        $this->assertEmpty($this->gateway->getRecordedIntents());
    }

    public function testIdempotencyShieldRespectsPendingPaymentReservationStatus(): void
    {
        [$checkIn, $checkOut] = RelativeStayDates::future(45, 4);
        $idempotencyKey = 'idem_replay_pend_777';
        $paymentId = 'pay_pend_888';
        $this->pdo->exec("INSERT INTO payment_idempotency (idempotency_key, payment_id) VALUES ('{$idempotencyKey}', '{$paymentId}')");
        $this->pdo->exec("INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, mercadopago_payment_id)
            VALUES ('ovf_int_pend_1', '1606', 'Maria Gomez', 'maria@example.com', '+573009998888', '{$checkIn}', '{$checkOut}', 1610000, 'pending_payment', '{$paymentId}')");

        $request = $this->createValidRequest([
            'idempotency_key' => $idempotencyKey,
        ]);

        $result = $this->engine->settleDirectCheckout($request);

        $this->assertTrue($result->success);
        $this->assertSame('pending_payment', $result->status);
        $this->assertSame('Payment already processed.', $result->message);
        $this->assertSame('ovf_int_pend_1', $result->extra['reservation_code'] ?? null);
        $this->assertSame('pending_payment', $result->extra['status'] ?? null);
        $this->assertEmpty($this->gateway->getRecordedIntents());
    }

    public function testPaymentEndpointRejectsNonPostMethodWith405(): void
    {
        $res = $this->callPaymentEndpoint([], 'GET');

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('Method Not Allowed', $res['json']['error']);
    }

    public function testPaymentEndpointCatchesHoneypotSubmission(): void
    {
        $res = $this->callPaymentEndpoint(['website_url' => 'http://spam-bot.xyz']);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertTrue($res['json']['success']);
        $this->assertSame('Booking request received.', $res['json']['message']);
    }

    public function testPaymentEndpointEnforcesRefererCheckForDirectBrowserAccess(): void
    {
        $res = $this->callPaymentEndpoint(
            ['property_id' => '1606'],
            'POST',
            [
                'HTTP_REFERER' => '',
                'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)',
            ]
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('Direct access to this processing script is not permitted.', $res['json']['error']);
    }

    public function testPaymentEndpointRejectsUnauthorizedRefererHost(): void
    {
        $res = $this->callPaymentEndpoint(
            ['property_id' => '1606'],
            'POST',
            [
                'HTTP_REFERER' => 'https://malicious-phishing.com/attack',
            ]
        );

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertSame('Unauthorized access origin.', $res['json']['error']);
    }

    public function testPaymentEndpointRejectsInvalidCaptchaChallenge(): void
    {
        $res = $this->callPaymentEndpoint([
            'property_id' => '1606',
            'captcha_challenge' => '3 + 4',
            'captcha_signature' => 'invalid_signature_hash',
            'captcha_response' => '7',
        ]);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertNotEmpty($res['json']['error']);
    }

    public function testBookRequestRefreshesStaleOrMissingAirbnbCacheAndRejectsOverlappingChannelBlock(): void
    {
        $tempCacheDir = sys_get_temp_dir() . '/ovf_book_sync_' . bin2hex(random_bytes(6));
        mkdir($tempCacheDir, 0755, true);

        $today = RelativeStayDates::today();
        $staleCacheDate = RelativeStayDates::date(10, $today);
        [$blockStart, $blockEnd] = RelativeStayDates::future(45, 3, $today);
        $expectedBlockNights = [
            RelativeStayDates::date(45, $today),
            RelativeStayDates::date(46, $today),
            RelativeStayDates::date(47, $today),
        ];
        [$reqCheckIn, $reqCheckOut] = RelativeStayDates::future(43, 4, $today);
        $icalDtStart = str_replace('-', '', $blockStart);
        $icalDtEnd = str_replace('-', '', $blockEnd);

        // Seed a stale cache (> 300s old) with no conflict on the upcoming Channel Block
        $availFile = $tempCacheDir . '/avail_1606.json';
        file_put_contents($availFile, json_encode([$staleCacheDate]));
        touch($availFile, time() - 360);

        $autoloadPath = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $cacheDirExport = var_export($tempCacheDir, true);
        $prependCode = <<<PHP
require_once {$autoloadPath};
\$pdo = new PDO('sqlite::memory:');
\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
\$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
\$pdo->exec("CREATE TABLE reservations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    reservation_uid TEXT UNIQUE,
    property_id TEXT,
    guest_name TEXT,
    guest_email TEXT,
    guest_phone TEXT,
    check_in TEXT,
    check_out TEXT,
    total_price REAL,
    refunded_amount REAL DEFAULT 0.0,
    status TEXT,
    payment_method_id TEXT,
    mercadopago_preference_id TEXT,
    mercadopago_payment_id TEXT,
    payment_status TEXT,
    payment_detail TEXT,
    notes TEXT,
    source TEXT DEFAULT 'web',
    external_confirmation_code TEXT DEFAULT NULL,
    channel_block_uid TEXT DEFAULT NULL,
    lang TEXT,
    registry_completed INTEGER DEFAULT 0,
    registry_completed_at TEXT,
    door_code TEXT,
    privacy_policy_version TEXT DEFAULT NULL,
    privacy_consent_at TEXT DEFAULT NULL,
    privacy_consent_ip TEXT DEFAULT NULL,
    pii_redacted_at TEXT DEFAULT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
\$pdo->exec("CREATE TABLE calendar_blocks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    property_id TEXT NOT NULL,
    start_date TEXT NOT NULL,
    end_date TEXT NOT NULL,
    reason TEXT NOT NULL,
    created_by INTEGER DEFAULT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
\$pdo->exec("CREATE TABLE admin_audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    admin_user_id INTEGER,
    action TEXT,
    entity_type TEXT,
    entity_id TEXT,
    payload_before TEXT,
    payload_after TEXT,
    ip_address TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
\$GLOBALS['TEST_PDO'] = \$pdo;
\$GLOBALS['TEST_EMAIL_SENDER'] = new \\OceanViewFlats\\Domain\\Fulfillment\\InMemoryEmailSender();
\$icalBody = "BEGIN:VCALENDAR\\nVERSION:2.0\\nBEGIN:VEVENT\\nDTSTART;VALUE=DATE:{$icalDtStart}\\nDTEND;VALUE=DATE:{$icalDtEnd}\\nUID:abnb-sync-1@airbnb.com\\nEND:VEVENT\\nEND:VCALENDAR";
\$mockTransport = new class(\$icalBody) implements \\OceanViewFlats\\Domain\\Reservation\\HttpTransportInterface {
    public function __construct(private string \$body) {}
    public function get(string \$url, array \$options = []): array {
        return ['statusCode' => 200, 'body' => \$this->body, 'error' => null];
    }
};
\$GLOBALS['TEST_CHANNEL_SYNC_SERVICE'] = new \\OceanViewFlats\\Domain\\Reservation\\InboundChannelSyncService(
    ['1606' => 'https://example.com/1606.ics'],
    {$cacheDirExport},
    \$mockTransport
);
PHP;

        try {
            $res = $this->callBookRequestEndpoint([
                'property_id' => '1606',
                'check_in' => $reqCheckIn,
                'check_out' => $reqCheckOut,
                'guest_name' => 'Carlos Rodriguez',
                'guest_email' => 'carlos@example.com',
                'guest_phone' => '+573001234567',
                'privacy_consent' => '1',
                'privacy_policy_version' => '2026-10',
                'lang' => 'en',
            ], $prependCode);

            $this->assertSame(0, $res['exitCode'], $res['stderr']);
            $this->assertIsArray($res['json']);
            $this->assertFalse($res['json']['success']);
            $this->assertStringContainsString($blockStart, (string) ($res['json']['error'] ?? ''));

            // Verify cache file was refreshed with the synced block
            $cachedDates = json_decode((string) file_get_contents($availFile), true);
            $this->assertSame($expectedBlockNights, $cachedDates);
        } finally {
            foreach (glob($tempCacheDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tempCacheDir);
        }
    }

    public function testBookRequestAllowsSameDayTurnoverWhenCheckOutEqualsSyncedChannelBlockStartDate(): void
    {
        $tempCacheDir = sys_get_temp_dir() . '/ovf_book_turnover_' . bin2hex(random_bytes(6));
        mkdir($tempCacheDir, 0755, true);

        $today = RelativeStayDates::today();
        [$blockStart, $blockEnd] = RelativeStayDates::future(45, 3, $today);
        [$reqCheckIn, $reqCheckOut] = RelativeStayDates::future(41, 4, $today);
        $icalDtStart = str_replace('-', '', $blockStart);
        $icalDtEnd = str_replace('-', '', $blockEnd);

        $autoloadPath = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $cacheDirExport = var_export($tempCacheDir, true);
        $prependCode = <<<PHP
require_once {$autoloadPath};
\$pdo = new PDO('sqlite::memory:');
\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
\$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
\$pdo->exec("CREATE TABLE reservations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    reservation_uid TEXT UNIQUE,
    property_id TEXT,
    guest_name TEXT,
    guest_email TEXT,
    guest_phone TEXT,
    check_in TEXT,
    check_out TEXT,
    total_price REAL,
    refunded_amount REAL DEFAULT 0.0,
    status TEXT,
    payment_method_id TEXT,
    mercadopago_preference_id TEXT,
    mercadopago_payment_id TEXT,
    payment_status TEXT,
    payment_detail TEXT,
    notes TEXT,
    source TEXT DEFAULT 'web',
    external_confirmation_code TEXT DEFAULT NULL,
    channel_block_uid TEXT DEFAULT NULL,
    lang TEXT,
    registry_completed INTEGER DEFAULT 0,
    registry_completed_at TEXT,
    door_code TEXT,
    privacy_policy_version TEXT DEFAULT NULL,
    privacy_consent_at TEXT DEFAULT NULL,
    privacy_consent_ip TEXT DEFAULT NULL,
    pii_redacted_at TEXT DEFAULT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
\$pdo->exec("CREATE TABLE calendar_blocks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    property_id TEXT NOT NULL,
    start_date TEXT NOT NULL,
    end_date TEXT NOT NULL,
    reason TEXT NOT NULL,
    created_by INTEGER DEFAULT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
\$pdo->exec("CREATE TABLE admin_audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    admin_user_id INTEGER,
    action TEXT,
    entity_type TEXT,
    entity_id TEXT,
    payload_before TEXT,
    payload_after TEXT,
    ip_address TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
\$GLOBALS['TEST_PDO'] = \$pdo;
\$GLOBALS['TEST_EMAIL_SENDER'] = new \\OceanViewFlats\\Domain\\Fulfillment\\InMemoryEmailSender();
\$icalBody = "BEGIN:VCALENDAR\\nVERSION:2.0\\nBEGIN:VEVENT\\nDTSTART;VALUE=DATE:{$icalDtStart}\\nDTEND;VALUE=DATE:{$icalDtEnd}\\nUID:abnb-sync-2@airbnb.com\\nEND:VEVENT\\nEND:VCALENDAR";
\$mockTransport = new class(\$icalBody) implements \\OceanViewFlats\\Domain\\Reservation\\HttpTransportInterface {
    public function __construct(private string \$body) {}
    public function get(string \$url, array \$options = []): array {
        return ['statusCode' => 200, 'body' => \$this->body, 'error' => null];
    }
};
\$GLOBALS['TEST_CHANNEL_SYNC_SERVICE'] = new \\OceanViewFlats\\Domain\\Reservation\\InboundChannelSyncService(
    ['1606' => 'https://example.com/1606.ics'],
    {$cacheDirExport},
    \$mockTransport
);
PHP;

        try {
            // 4 nights ending on the exact same-day turnover date as the synced Airbnb Channel Block start
            $res = $this->callBookRequestEndpoint([
                'property_id' => '1606',
                'check_in' => $reqCheckIn,
                'check_out' => $reqCheckOut,
                'guest_name' => 'Carlos Rodriguez',
                'guest_email' => 'carlos@example.com',
                'guest_phone' => '+573001234567',
                'privacy_consent' => '1',
                'privacy_policy_version' => '2026-10',
                'lang' => 'en',
            ], $prependCode);

            $this->assertSame(0, $res['exitCode'], $res['stderr']);
            $this->assertIsArray($res['json']);
            $this->assertTrue($res['json']['success'], (string) ($res['json']['error'] ?? ''));
            $this->assertNotEmpty($res['json']['reservation_uid'] ?? '');
        } finally {
            foreach (glob($tempCacheDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tempCacheDir);
        }
    }

    public function testBookRequestAndPaymentProcessorUseDatabaseSeasonalRateTiersAndMinimumStay(): void
    {
        $today = RelativeStayDates::today();
        [$tierStart, $tierEnd] = RelativeStayDates::future(60, 29, $today);
        [$shortIn, $shortOut] = RelativeStayDates::future(65, 3, $today);
        [$validIn, $validOut] = RelativeStayDates::future(65, 4, $today);
        [$holdIn, $holdOut] = RelativeStayDates::future(70, 4, $today);

        // Insert a database Seasonal Rate Tier for 1606: 500,000 COP/night, 4-night minimum stay
        $this->pdo->exec("
            INSERT INTO property_rates (property_id, start_date, end_date, season_name, price_per_night, min_stay)
            VALUES ('1606', '{$tierStart}', '{$tierEnd}', 'Seasonal Special Tier', 500000, 4)
        ");

        // 1. BookingPaymentProcessor rejects a 3-night stay (violating DB 4-night min_stay)
        $shortPaymentReq = $this->createValidRequest([
            'property_id' => '1606',
            'check_in' => $shortIn,
            'check_out' => $shortOut,
        ]);
        $shortResult = $this->engine->settleDirectCheckout($shortPaymentReq);
        $this->assertFalse($shortResult->success);
        $this->assertSame(422, $shortResult->httpStatusCode);
        $this->assertStringContainsString('4', $shortResult->message);

        // 2. BookingPaymentProcessor charges exact DB seasonal rate for a 4-night stay (4 * 500,000 + 80,000 = 2,080,000 COP)
        $this->gateway->stageCreateResult(new PaymentGatewayResult(
            success: true,
            paymentId: 'pay_db_tier_101',
            status: 'approved',
            statusDetail: 'accredited',
            paymentMethodId: 'visa',
            transactionAmount: 2080000.0,
            externalResourceUrl: null,
            barcode: null,
            verificationCode: null,
            rawResponse: ['id' => 'pay_db_tier_101', 'status' => 'approved']
        ));

        $validPaymentReq = $this->createValidRequest([
            'property_id' => '1606',
            'check_in' => $validIn,
            'check_out' => $validOut,
        ]);
        $validResult = $this->engine->settleDirectCheckout($validPaymentReq);
        $this->assertTrue($validResult->success);
        $intents = $this->gateway->getRecordedIntents();
        $this->assertCount(1, $intents);
        $this->assertSame(2080000.0, $intents[0]->transactionAmount);

        // 3. Direct Reservation hold endpoint (book-request.php) enforces DB tier pricing and min_stay
        $tempCacheDir = sys_get_temp_dir() . '/ovf_book_db_rate_' . bin2hex(random_bytes(6));
        mkdir($tempCacheDir, 0755, true);
        file_put_contents($tempCacheDir . '/avail_1606.json', json_encode([]));

        $autoloadPath = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $cacheDirExport = var_export($tempCacheDir, true);
        $prependCode = <<<PHP
require_once {$autoloadPath};
\$pdo = new PDO('sqlite::memory:');
\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
\$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
\$pdo->exec("CREATE TABLE reservations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    reservation_uid TEXT UNIQUE,
    property_id TEXT,
    guest_name TEXT,
    guest_email TEXT,
    guest_phone TEXT,
    check_in TEXT,
    check_out TEXT,
    total_price REAL,
    refunded_amount REAL DEFAULT 0.0,
    status TEXT,
    payment_method_id TEXT,
    mercadopago_preference_id TEXT,
    mercadopago_payment_id TEXT,
    payment_status TEXT,
    payment_detail TEXT,
    notes TEXT,
    source TEXT DEFAULT 'web',
    external_confirmation_code TEXT DEFAULT NULL,
    channel_block_uid TEXT DEFAULT NULL,
    lang TEXT,
    registry_completed INTEGER DEFAULT 0,
    registry_completed_at TEXT,
    door_code TEXT,
    privacy_policy_version TEXT DEFAULT NULL,
    privacy_consent_at TEXT DEFAULT NULL,
    privacy_consent_ip TEXT DEFAULT NULL,
    pii_redacted_at TEXT DEFAULT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
\$pdo->exec("CREATE TABLE calendar_blocks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    property_id TEXT NOT NULL,
    start_date TEXT NOT NULL,
    end_date TEXT NOT NULL,
    reason TEXT NOT NULL,
    created_by INTEGER DEFAULT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
\$pdo->exec("CREATE TABLE admin_audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    admin_user_id INTEGER,
    action TEXT,
    entity_type TEXT,
    entity_id TEXT,
    payload_before TEXT,
    payload_after TEXT,
    ip_address TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
\$pdo->exec("CREATE TABLE property_rates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    property_id TEXT NOT NULL,
    start_date TEXT NOT NULL,
    end_date TEXT NOT NULL,
    season_name TEXT NOT NULL,
    price_per_night REAL NOT NULL,
    min_stay INTEGER NOT NULL DEFAULT 2,
    cleaning_fee REAL NOT NULL DEFAULT 0.0,
    created_by INTEGER DEFAULT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
\$pdo->exec("
    INSERT INTO property_rates (property_id, start_date, end_date, season_name, price_per_night, min_stay)
    VALUES ('1606', '{$tierStart}', '{$tierEnd}', 'Seasonal Special Tier', 500000, 4)
");
\$GLOBALS['TEST_PDO'] = \$pdo;
\$GLOBALS['TEST_CACHE_DIR'] = {$cacheDirExport};
\$GLOBALS['TEST_EMAIL_SENDER'] = new \\OceanViewFlats\\Domain\\Fulfillment\\InMemoryEmailSender();
PHP;

        try {
            $resHold = $this->callBookRequestEndpoint([
                'property_id' => '1606',
                'check_in' => $holdIn,
                'check_out' => $holdOut,
                'guest_name' => 'Carlos Rodriguez',
                'guest_email' => 'carlos@example.com',
                'guest_phone' => '+573001234567',
                'privacy_consent' => '1',
                'privacy_policy_version' => '2026-10',
                'lang' => 'en',
            ], $prependCode);

            $this->assertSame(0, $resHold['exitCode'], $resHold['stderr']);
            $this->assertIsArray($resHold['json']);
            $this->assertTrue($resHold['json']['success'], (string) ($resHold['json']['error'] ?? ''));
            $this->assertSame(2080000, $resHold['json']['total_price']);
        } finally {
            foreach (glob($tempCacheDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tempCacheDir);
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (['ovf_payments_rate_limits.json', 'ovf_booking_rate_limits.json', 'ovf_api_abuse_strikes.json'] as $file) {
            $rateLimitFile = sys_get_temp_dir() . '/' . $file;
            if (file_exists($rateLimitFile)) {
                @unlink($rateLimitFile);
            }
        }
        if (file_exists($this->nonceStorePath)) {
            @unlink($this->nonceStorePath);
        }
        $nonceDir = dirname($this->nonceStorePath);
        if (is_dir($nonceDir)) {
            @rmdir($nonceDir);
        }
    }

    /**
     * @param array<string, mixed> $postData
     * @param string $prependCode
     * @param string $method
     * @param array<string, mixed> $getParams
     * @return array{exitCode: int, httpCode: int, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    private function callBookRequestEndpoint(
        array $postData,
        string $prependCode = '',
        string $method = 'POST',
        array $getParams = []
    ): array {
        $rateLimitFile = sys_get_temp_dir() . '/ovf_booking_rate_limits.json';
        if (file_exists($rateLimitFile)) {
            @unlink($rateLimitFile);
        }

        $statusFile = tempnam(sys_get_temp_dir(), 'ovf_book_status_');
        if ($statusFile === false) {
            $this->fail('Failed to allocate temporary status file for book-request endpoint test.');
        }

        $mergedPost = [];
        if ($method === 'POST') {
            $generated = CaptchaChallengeService::generate(self::TEST_CAPTCHA_SECRET);
            [$a, $b] = array_map('intval', explode('+', $generated['challenge']));

            $mergedPost = array_merge([
                'captcha_challenge' => $generated['challenge'],
                'captcha_signature' => $generated['signature'],
                'captcha_response' => (string) ($a + $b),
            ], $postData);
        }

        $mergedServer = [
            'REQUEST_METHOD' => $method,
            'HTTP_HOST' => 'oceanviewflats.com',
            'HTTP_REFERER' => 'https://oceanviewflats.com/Oceanview1606/index.html',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'REMOTE_ADDR' => '127.0.0.1',
        ];

        $phpCode = sprintf(
            'register_shutdown_function(function () { file_put_contents(%s, (string) (http_response_code() ?: 200)); }); '
            . '$_ENV["CAPTCHA_SECRET"] = %s; $_SERVER["CAPTCHA_SECRET"] = %s; $_ENV["CAPTCHA_NONCE_STORE_PATH"] = %s; '
            . '%s; $_SERVER = array_merge($_SERVER, %s); $_GET = %s; $_POST = %s; require %s;',
            var_export($statusFile, true),
            var_export(self::TEST_CAPTCHA_SECRET, true),
            var_export(self::TEST_CAPTCHA_SECRET, true),
            var_export($this->nonceStorePath, true),
            $prependCode,
            var_export($mergedServer, true),
            var_export($getParams, true),
            var_export($mergedPost, true),
            var_export(dirname(__DIR__, 3) . '/public/api/book-request.php', true)
        );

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
            @unlink($statusFile);
            $this->fail('Failed to spawn php process for book-request endpoint test.');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $statusRaw = is_file($statusFile) ? trim((string) file_get_contents($statusFile)) : '';
        @unlink($statusFile);
        $httpCode = is_numeric($statusRaw) ? (int) $statusRaw : 0;

        return [
            'exitCode' => $exitCode,
            'httpCode' => $httpCode,
            'stdout' => (string) $stdout,
            'stderr' => (string) $stderr,
            'json' => json_decode((string) $stdout, true),
        ];
    }

    /**
     * Executes public/api/payment.php via a sub-process to test HTTP guards in complete isolation.
     *
     * @param array<string, mixed> $bodyData
     * @param string $method
     * @param array<string, string> $serverVars
     * @param string $prependCode
     * @param array<string, mixed> $getParams
     * @return array{exitCode: int, httpCode: int, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    private function callPaymentEndpoint(
        array $bodyData = [],
        string $method = 'POST',
        array $serverVars = [],
        string $prependCode = '',
        array $getParams = []
    ): array {
        $rateLimitFile = sys_get_temp_dir() . '/ovf_payments_rate_limits.json';
        if (file_exists($rateLimitFile)) {
            @unlink($rateLimitFile);
        }

        $statusFile = tempnam(sys_get_temp_dir(), 'ovf_payment_status_');
        if ($statusFile === false) {
            $this->fail('Failed to allocate temporary status file for payment endpoint test.');
        }

        $defaultServer = [
            'REQUEST_METHOD' => $method,
            'HTTP_HOST' => 'oceanviewflats.com',
            'HTTP_REFERER' => 'https://oceanviewflats.com/booking',
            'REMOTE_ADDR' => '127.0.0.1',
        ];
        $mergedServer = array_merge($defaultServer, $serverVars);

        $jsonInput = json_encode($bodyData);

        $phpCode = sprintf(
            'register_shutdown_function(function () { file_put_contents(%s, (string) (http_response_code() ?: 200)); }); '
            . '$_ENV["CAPTCHA_SECRET"] = %s; $_SERVER["CAPTCHA_SECRET"] = %s; $_ENV["CAPTCHA_NONCE_STORE_PATH"] = %s; '
            . '%s; $_GET = %s; foreach (%s as $k => $v) { $_SERVER[$k] = $v; }; require %s;',
            var_export($statusFile, true),
            var_export(self::TEST_CAPTCHA_SECRET, true),
            var_export(self::TEST_CAPTCHA_SECRET, true),
            var_export($this->nonceStorePath, true),
            $prependCode,
            var_export($getParams, true),
            var_export($mergedServer, true),
            var_export(dirname(__DIR__, 3) . '/public/api/payment.php', true)
        );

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
            @unlink($statusFile);
            $this->fail('Failed to spawn php process for payment endpoint test.');
        }

        if ($jsonInput !== false) {
            fwrite($pipes[0], $jsonInput);
        }
        fclose($pipes[0]);

        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $statusRaw = is_file($statusFile) ? trim((string) file_get_contents($statusFile)) : '';
        @unlink($statusFile);
        $httpCode = is_numeric($statusRaw) ? (int) $statusRaw : 0;

        return [
            'exitCode' => $exitCode,
            'httpCode' => $httpCode,
            'stdout' => (string) $stdout,
            'stderr' => (string) $stderr,
            'json' => json_decode((string) $stdout, true),
        ];
    }

    public function testTwoStepBookRequestHoldSettlesInPlaceViaPaymentEndpointWithoutSelfCollision(): void
    {
        $tempDir = sys_get_temp_dir() . '/ovf_two_step_' . bin2hex(random_bytes(6));
        mkdir($tempDir, 0755, true);
        $dbFile = $tempDir . '/checkout.sqlite';
        $cacheDir = $tempDir . '/cache';
        mkdir($cacheDir, 0755, true);
        file_put_contents($cacheDir . '/avail_1606.json', json_encode([]));

        $sharedPdo = new PDO('sqlite:' . $dbFile);
        $sharedPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $sharedPdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $sharedPdo->exec("
            CREATE TABLE reservations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reservation_uid TEXT UNIQUE,
                property_id TEXT,
                guest_name TEXT,
                guest_email TEXT,
                guest_phone TEXT,
                check_in TEXT,
                check_out TEXT,
                total_price REAL,
                refunded_amount REAL DEFAULT 0.0,
                status TEXT,
                payment_method_id TEXT,
                mercadopago_preference_id TEXT,
                mercadopago_payment_id TEXT,
                payment_status TEXT,
                payment_detail TEXT,
                notes TEXT,
                source TEXT DEFAULT 'web',
                external_confirmation_code TEXT DEFAULT NULL,
                channel_block_uid TEXT DEFAULT NULL,
                lang TEXT,
                registry_completed INTEGER DEFAULT 0,
                registry_completed_at TEXT,
                door_code TEXT,
                max_guests INTEGER DEFAULT 6,
                privacy_policy_version TEXT DEFAULT NULL,
                privacy_consent_at TEXT DEFAULT NULL,
                privacy_consent_ip TEXT DEFAULT NULL,
                pii_redacted_at TEXT DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE payment_idempotency (
                idempotency_key TEXT PRIMARY KEY,
                payment_id TEXT,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE admin_audit_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                admin_user_id INTEGER,
                action TEXT,
                entity_type TEXT,
                entity_id TEXT,
                payload_before TEXT,
                payload_after TEXT,
                ip_address TEXT,
                user_agent TEXT,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE property_rates (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                property_id TEXT NOT NULL,
                start_date TEXT NOT NULL,
                end_date TEXT NOT NULL,
                season_name TEXT NOT NULL,
                price_per_night REAL NOT NULL,
                min_stay INTEGER NOT NULL DEFAULT 2,
                cleaning_fee REAL NOT NULL DEFAULT 0.0,
                resort_fee REAL NOT NULL DEFAULT 0.0,
                created_by INTEGER DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE calendar_blocks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                property_id TEXT NOT NULL,
                start_date TEXT NOT NULL,
                end_date TEXT NOT NULL,
                reason TEXT,
                created_by INTEGER DEFAULT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
        ");

        $autoloadExport = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $dbFileExport = var_export($dbFile, true);
        $cacheDirExport = var_export($cacheDir, true);

        $step1Prepend = <<<PHP
require_once {$autoloadExport};
\$pdo = new PDO('sqlite:' . {$dbFileExport});
\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
\$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
\$GLOBALS['TEST_PDO'] = \$pdo;
\$GLOBALS['TEST_CACHE_DIR'] = {$cacheDirExport};
\$GLOBALS['TEST_EMAIL_SENDER'] = new OceanViewFlats\\Domain\\Fulfillment\\InMemoryEmailSender();
\$mockTransport = new class implements \\OceanViewFlats\\Domain\\Reservation\\HttpTransportInterface {
    public function get(string \$url, array \$options = []): array {
        return ['statusCode' => 200, 'body' => "BEGIN:VCALENDAR\\nVERSION:2.0\\nEND:VCALENDAR", 'error' => null];
    }
};
\$GLOBALS['TEST_CHANNEL_SYNC_SERVICE'] = new \\OceanViewFlats\\Domain\\Reservation\\InboundChannelSyncService(
    ['1606' => 'https://example.com/1606.ics'],
    {$cacheDirExport},
    \$mockTransport
);
PHP;

        [$twoStepIn, $twoStepOut] = RelativeStayDates::future(50, 4);

        try {
            // Step 1: book-request.php creates Pending Reservation hold and issues payment_token
            $step1 = $this->callBookRequestEndpoint([
                'property_id' => '1606',
                'guest_name' => 'Maria TwoStep',
                'guest_email' => 'maria.twostep@example.com',
                'guest_phone' => '+573001112233',
                'check_in' => $twoStepIn,
                'check_out' => $twoStepOut,
                'total_price_cop' => '1480000',
                'lang' => 'en',
                'privacy_consent' => '1',
                'privacy_policy_version' => '2026-11',
            ], $step1Prepend);

            $this->assertIsArray($step1['json'], 'Step 1 stdout: ' . $step1['stdout'] . ' stderr: ' . $step1['stderr']);
            $this->assertTrue($step1['json']['success'] ?? false, 'Step 1 failed: ' . $step1['stdout']);
            $heldUid = (string) ($step1['json']['reservation_uid'] ?? '');
            $paymentToken = (string) ($step1['json']['payment_token'] ?? '');
            $this->assertStringStartsWith('ovf_', $heldUid);
            $this->assertNotEmpty($paymentToken);

            // Step 2: payment.php settles the EXACT held reservation_uid with payment_token without 409 self-collision
            $step2Prepend = <<<PHP
require_once {$autoloadExport};
\$pdo = new PDO('sqlite:' . {$dbFileExport});
\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
\$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
\$GLOBALS['TEST_PDO'] = \$pdo;
\$GLOBALS['TEST_CACHE_DIR'] = {$cacheDirExport};
\$GLOBALS['TEST_PAYMENT_GATEWAY'] = new OceanViewFlats\\Domain\\Payment\\InMemoryPaymentGateway();
\$GLOBALS['TEST_EMAIL_SENDER'] = new OceanViewFlats\\Domain\\Fulfillment\\InMemoryEmailSender();
PHP;

            $step2 = $this->callPaymentEndpoint([
                'reservation_uid' => $heldUid,
                'payment_token' => $paymentToken,
                'property_id' => '1606',
                'guest_name' => 'Maria TwoStep',
                'guest_email' => 'maria.twostep@example.com',
                'guest_phone' => '+573001112233',
                'check_in' => $twoStepIn,
                'check_out' => $twoStepOut,
                'payment_method_id' => 'visa',
                'token' => 'tok_twostep_card_123',
                'installments' => 1,
                'lang' => 'en',
                'privacy_consent' => true,
                'privacy_policy_version' => '2026-11',
            ], 'POST', [], $step2Prepend);

            $this->assertIsArray($step2['json'], 'Step 2 stdout: ' . $step2['stdout'] . ' stderr: ' . $step2['stderr']);
            $this->assertTrue($step2['json']['success'] ?? false, 'Step 2 failed: ' . $step2['stdout']);
            $this->assertSame($heldUid, $step2['json']['reservation_code'] ?? null);
            $this->assertSame('approved', $step2['json']['status'] ?? null);

            // Verify only ONE row exists in reservations and it was promoted in place to confirmed
            $stmt = $sharedPdo->query('SELECT reservation_uid, status, payment_status, mercadopago_payment_id FROM reservations');
            $this->assertNotFalse($stmt);
            $rows = $stmt->fetchAll();
            $this->assertCount(1, $rows);
            $this->assertSame($heldUid, $rows[0]['reservation_uid']);
            $this->assertSame('confirmed', $rows[0]['status']);
            $this->assertSame('approved', $rows[0]['payment_status']);
            $this->assertNotEmpty($rows[0]['mercadopago_payment_id']);
        } finally {
            @unlink($cacheDir . '/avail_1606.json');
            @rmdir($cacheDir);
            @unlink($dbFile);
            @rmdir($tempDir);
        }
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}>
     */
    public static function nonScalarBookRequestProvider(): array
    {
        $basePost = [
            'property_id' => '1606',
            'check_in' => '2026-11-10',
            'check_out' => '2026-11-14',
            'guest_name' => 'Carlos Rodriguez',
            'guest_email' => 'carlos@example.com',
            'guest_phone' => '+573001234567',
            'total_price_cop' => '1480000',
            'privacy_consent' => '1',
            'privacy_policy_version' => '2026-10',
            'lang' => 'en',
        ];

        return [
            'GET array action' => ['GET', ['action' => ['captcha']], []],
            'GET array lang' => ['GET', ['action' => 'captcha', 'lang' => ['es']], []],
            'POST array lang' => ['POST', [], array_merge($basePost, ['lang' => ['es']])],
            'POST array website_url' => ['POST', [], array_merge($basePost, ['website_url' => ['https://spam.example']])],
            'POST array property_id' => ['POST', [], array_merge($basePost, ['property_id' => ['1606']])],
            'POST boolean property_id' => ['POST', [], array_merge($basePost, ['property_id' => true])],
            'POST array check_in' => ['POST', [], array_merge($basePost, ['check_in' => ['2026-11-10']])],
            'POST array check_out' => ['POST', [], array_merge($basePost, ['check_out' => ['2026-11-14']])],
            'POST array guest_name' => ['POST', [], array_merge($basePost, ['guest_name' => ['Carlos Rodriguez']])],
            'POST array guest_email' => ['POST', [], array_merge($basePost, ['guest_email' => ['carlos@example.com']])],
            'POST array guest_phone' => ['POST', [], array_merge($basePost, ['guest_phone' => ['+573001234567']])],
            'POST array total_price_cop' => ['POST', [], array_merge($basePost, ['total_price_cop' => ['1480000']])],
            'POST array privacy_consent' => ['POST', [], array_merge($basePost, ['privacy_consent' => ['1']])],
            'POST array privacy_policy_version' => ['POST', [], array_merge($basePost, ['privacy_policy_version' => ['2026-10']])],
            'POST array captcha_challenge' => ['POST', [], array_merge($basePost, ['captcha_challenge' => ['3 + 4']])],
            'POST array captcha_signature' => ['POST', [], array_merge($basePost, ['captcha_signature' => ['v2.sig']])],
            'POST array captcha_response' => ['POST', [], array_merge($basePost, ['captcha_response' => ['7']])],
        ];
    }

    /**
     * @dataProvider nonScalarBookRequestProvider
     * @param array<string, mixed> $getParams
     * @param array<string, mixed> $postData
     */
    public function testBookRequestEndpointReturns400WithoutPhpErrorsOnNonScalarParameters(
        string $method,
        array $getParams,
        array $postData
    ): void {
        $res = $this->callBookRequestEndpoint($postData, '', $method, $getParams);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['httpCode'], $res['stdout']);
        $this->assertSame('', trim($res['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertIsString($res['json']['error'] ?? null);
        $this->assertStringContainsString('Invalid request parameter format', (string) $res['json']['error']);
    }

    public function testBookRequestEndpointGetCaptchaReturns200WithChallengePayload(): void
    {
        $res = $this->callBookRequestEndpoint([], '', 'GET', ['action' => 'captcha']);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(200, $res['httpCode'], $res['stdout']);
        $this->assertSame('', trim($res['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
        $this->assertIsArray($res['json']);
        $this->assertIsString($res['json']['challenge'] ?? null);
        $this->assertIsString($res['json']['signature'] ?? null);
        $this->assertIsInt($res['json']['expires_at'] ?? null);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1?: array<string, mixed>}>
     */
    public static function nonScalarPaymentPayloadProvider(): array
    {
        $base = [
            'property_id' => '1606',
            'check_in' => '2026-11-10',
            'check_out' => '2026-11-14',
            'guest_name' => 'Carlos Rodriguez',
            'guest_email' => 'carlos@example.com',
            'guest_phone' => '+573001234567',
            'payment_method_id' => 'visa',
            'token' => 'tok_test_123',
            'installments' => 1,
            'lang' => 'en',
            'privacy_consent' => true,
            'privacy_policy_version' => '2026-10',
        ];

        return [
            'query array lang' => [$base, ['lang' => ['es']]],
            'body array lang' => [array_merge($base, ['lang' => ['es']])],
            'body array website_url' => [array_merge($base, ['website_url' => ['http://spam.example']])],
            'body array payment_token' => [array_merge($base, ['payment_token' => ['p1.token']])],
            'body array reservation_uid' => [array_merge($base, ['reservation_uid' => ['ovf_123']])],
            'body array property_id' => [array_merge($base, ['property_id' => ['1606']])],
            'body nested object property_id' => [array_merge($base, ['property_id' => ['id' => '1606']])],
            'body array check_in' => [array_merge($base, ['check_in' => ['2026-11-10']])],
            'body array check_out' => [array_merge($base, ['check_out' => ['2026-11-14']])],
            'body array captcha_challenge' => [array_merge($base, ['captcha_challenge' => ['3 + 4']])],
            'body array captcha_signature' => [array_merge($base, ['captcha_signature' => ['v2.sig']])],
            'body array captcha_response' => [array_merge($base, ['captcha_response' => ['7']])],
            'body array guest_name' => [array_merge($base, ['guest_name' => ['Carlos Rodriguez']])],
            'body nested object guest_email' => [array_merge($base, ['guest_email' => ['address' => 'carlos@example.com']])],
            'body array guest_phone' => [array_merge($base, ['guest_phone' => ['+573001234567']])],
            'body array payment_method_id' => [array_merge($base, ['payment_method_id' => ['visa']])],
            'body array token' => [array_merge($base, ['token' => ['tok_123']])],
            'body array installments' => [array_merge($base, ['installments' => [1]])],
            'body boolean installments' => [array_merge($base, ['installments' => true])],
            'body array issuer_id' => [array_merge($base, ['issuer_id' => ['25']])],
            'body array identification_type' => [array_merge($base, ['identification_type' => ['CC']])],
            'body array identification_number' => [array_merge($base, ['identification_number' => ['12345678']])],
            'body array financial_institution' => [array_merge($base, ['financial_institution' => ['1007']])],
            'body array client_ip' => [array_merge($base, ['client_ip' => ['127.0.0.1']])],
            'body array idempotency_key' => [array_merge($base, ['idempotency_key' => ['idem_123']])],
            'body array privacy_policy_version' => [array_merge($base, ['privacy_policy_version' => ['2026-10']])],
            'body array privacyPolicyVersion' => [array_merge($base, ['privacyPolicyVersion' => ['2026-10']])],
            'body array privacy_consent' => [array_merge($base, ['privacy_consent' => ['1']])],
            'body nested object privacyConsent' => [array_merge($base, ['privacyConsent' => ['accepted' => true]])],
            'body scalar payer' => [array_merge($base, ['payer' => 'not-an-object'])],
            'body list payer' => [array_merge($base, ['payer' => ['carlos@example.com']])],
            'body array payer.email' => [array_merge($base, ['payer' => ['email' => ['carlos@example.com']]])],
            'body scalar payer.identification' => [array_merge($base, ['payer' => ['identification' => 'CC']])],
            'body array payer.identification.type' => [array_merge($base, ['payer' => ['identification' => ['type' => ['CC']]]])],
            'body nested object payer.identification.number' => [array_merge($base, ['payer' => ['identification' => ['number' => ['val' => '12345678']]]])],
            'body scalar transaction_details' => [array_merge($base, ['transaction_details' => '1007'])],
            'body array transaction_details.financial_institution' => [array_merge($base, ['transaction_details' => ['financial_institution' => ['1007']]])],
        ];
    }

    /**
     * @dataProvider nonScalarPaymentPayloadProvider
     * @param array<string, mixed> $bodyData
     * @param array<string, mixed> $getParams
     */
    public function testPaymentEndpointReturns400WithoutPhpErrorsOnNonScalarJsonParameters(
        array $bodyData,
        array $getParams = []
    ): void {
        $generated = CaptchaChallengeService::generate(self::TEST_CAPTCHA_SECRET);
        [$a, $b] = array_map('intval', explode('+', $generated['challenge']));
        $payload = array_merge([
            'captcha_challenge' => $generated['challenge'],
            'captcha_signature' => $generated['signature'],
            'captcha_response' => (string) ($a + $b),
        ], $bodyData);

        $res = $this->callPaymentEndpoint($payload, 'POST', [], '', $getParams);

        $this->assertSame(0, $res['exitCode'], $res['stderr']);
        $this->assertSame(400, $res['httpCode'], $res['stdout']);
        $this->assertSame('', trim($res['stderr']), 'Expected zero PHP warnings or fatals on stderr.');
        $this->assertIsArray($res['json']);
        $this->assertFalse($res['json']['success']);
        $this->assertIsString($res['json']['error'] ?? null);
        $this->assertStringContainsString('Invalid request parameter format', (string) $res['json']['error']);
    }
}
