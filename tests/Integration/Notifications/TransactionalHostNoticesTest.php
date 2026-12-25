<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Integration\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Access\ConfigPropertyCredentialsProvider;
use OceanViewFlats\Domain\Database\MigrationRunner;
use OceanViewFlats\Domain\Fulfillment\AdminContext;
use OceanViewFlats\Domain\Fulfillment\EmailSenderInterface;
use OceanViewFlats\Domain\Fulfillment\GuestLifecycleFulfillmentService;
use OceanViewFlats\Domain\Fulfillment\GuestRegistrySubmission;
use OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender;
use OceanViewFlats\Domain\Fulfillment\OccupantDetails;
use OceanViewFlats\Domain\Notifications\AdminNotificationDeliveryRepositoryInterface;
use OceanViewFlats\Domain\Notifications\NotificationCategory;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationDeliveryRepository;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationPreferenceRepository;
use OceanViewFlats\Domain\Payment\BookingPaymentRequest;
use OceanViewFlats\Domain\Payment\InMemoryPaymentGateway;
use OceanViewFlats\Domain\Payment\PaymentGatewayResult;
use OceanViewFlats\Domain\Reservation\ActorContext;
use OceanViewFlats\Domain\Reservation\CancellationSettlementAdjustmentRequest;
use OceanViewFlats\Domain\Reservation\DirectHoldRequest;
use OceanViewFlats\Domain\Reservation\PrimaryGuest;
use OceanViewFlats\Domain\Security\CaptchaChallengeService;
use OceanViewFlats\Infrastructure\Reservation\ReservationLifecycleEngineFactory;
use OceanViewFlats\Tests\Support\RelativeStayDates;
use OceanViewFlats\Tests\Support\StrictMysqlPdo;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * End-to-end integration tests for Ticket #415:
 * Unified Reservation Transactional Host Notices & ADR 0012 PII Masking Retrofit.
 *
 * Exercises ReservationLifecycleEngineFactory, GuestLifecycleFulfillmentService,
 * and real public HTTP endpoint subprocesses (registry-processor.php & mercadopago-webhook.php)
 * backed by StrictMysqlPdo + MigrationRunner and InMemoryEmailSender.
 */
final class TransactionalHostNoticesTest extends TestCase
{
    private const EMERGENCY_FALLBACK_EMAIL = 'emergency-fallback@oceanviewflats.com';
    private const TEST_CAPTCHA_SECRET = 'test-415-captcha-secret';

    private PDO $pdo;
    private PdoAdminNotificationPreferenceRepository $preferenceRepo;
    private PdoAdminNotificationDeliveryRepository $deliveryRepo;
    private DateTimeImmutable $fixedNow;

    protected function setUp(): void
    {
        parent::setUp();
        @unlink(sys_get_temp_dir() . '/ovf_api_abuse_strikes.json');
        $_ENV['APP_ENCRYPTION_KEY'] = 'test-415-encryption-key-32-bytes';

        $this->fixedNow = new DateTimeImmutable('2026-10-20 11:00:00', new DateTimeZone('America/Bogota'));
        $this->pdo = StrictMysqlPdo::sqliteMemory();
        MigrationRunner::run($this->pdo, 'memory_db');

        $this->preferenceRepo = new PdoAdminNotificationPreferenceRepository($this->pdo);
        $this->deliveryRepo = new PdoAdminNotificationDeliveryRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        unset($_ENV['APP_ENCRYPTION_KEY']);
        @unlink(sys_get_temp_dir() . '/ovf_api_abuse_strikes.json');
        parent::tearDown();
    }

    private function seedMixedAdminTeam(): void
    {
        $this->pdo->exec("
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES
                (1, 'super@oceanviewflats.com', 'hash', 'Super Admin', 'superadmin', 1),
                (2, 'admin@oceanviewflats.com', 'hash', 'Primary Admin', 'admin', 1),
                (3, 'manager@oceanviewflats.com', 'hash', 'Ops Manager', 'manager', 1),
                (4, 'optedout@oceanviewflats.com', 'hash', 'Opted Out Manager', 'manager', 1),
                (5, 'viewer@oceanviewflats.com', 'hash', 'Readonly Viewer', 'viewer', 1),
                (6, 'inactive@oceanviewflats.com', 'hash', 'Inactive Admin', 'admin', 0);
        ");

        $this->preferenceRepo->setUserPreference(
            adminUserId: 4,
            category: NotificationCategory::TRANSACTIONAL_HOST_NOTICES,
            isEnabled: false,
            updatedBy: 4,
            now: $this->fixedNow
        );
    }

    /**
     * @param list<array{to: string, subject: string, htmlBody: string, headers: array<string, string>}> $messages
     * @return list<array{to: string, subject: string, htmlBody: string, headers: array<string, string>}>
     */
    private function filterHostMessages(array $messages, string $guestEmail): array
    {
        return array_values(array_filter(
            $messages,
            static fn (array $m): bool => strcasecmp($m['to'], $guestEmail) !== 0
        ));
    }

    public function testAllFiveReservationHostNoticesFanOutMaskPiiEnforcePinBoundaryAndPreservePiiFreeLedger(): void
    {
        $this->seedMixedAdminTeam();

        $emailSender = new InMemoryEmailSender();
        $gateway = new InMemoryPaymentGateway();
        $engine = ReservationLifecycleEngineFactory::create($this->pdo, [
            'paymentGateway' => $gateway,
            'emailSender' => $emailSender,
            'hostNotificationEmail' => self::EMERGENCY_FALLBACK_EMAIL,
            'notificationsNow' => $this->fixedNow,
        ]);

        $fulfillmentService = GuestLifecycleFulfillmentService::createDefault($this->pdo, [
            'email_sender' => $emailSender,
            'host_notification_email' => self::EMERGENCY_FALLBACK_EMAIL,
            'clearance_sync' => null,
            'notifications_now' => $this->fixedNow,
            'credentials_provider' => new ConfigPropertyCredentialsProvider([
                '1606' => ['door_code' => '0111606#', 'wifi_password' => 'TestPass1606'],
                '1707' => ['door_code' => '0111707#', 'wifi_password' => 'TestPass1707'],
            ]),
        ]);

        $expectedHostRecipients = [
            'super@oceanviewflats.com',
            'admin@oceanviewflats.com',
            'manager@oceanviewflats.com',
        ];

        $guestName = 'Valentina Ospina';
        $guestEmail = 'valentina.ospina@example.co';
        $guestPhone = '+57 311 444 7788';
        $guestDoc = 'CC1098765432';
        [$checkIn1, $checkOut1] = RelativeStayDates::future(35, 4);
        [$checkIn2, $checkOut2] = RelativeStayDates::future(45, 4);

        // -----------------------------------------------------------------
        // 1. Direct Reservation Hold
        // -----------------------------------------------------------------
        $holdResult = $engine->holdDirect(DirectHoldRequest::create(
            propertyId: '1606',
            checkIn: $checkIn1,
            checkOut: $checkOut1,
            primaryGuest: PrimaryGuest::create($guestName, $guestEmail, $guestPhone, 'es'),
            actor: ActorContext::guest('190.10.20.30'),
            sendHoldEmail: true
        ));
        $holdUid = $holdResult->reservation->reservationUid;
        $holdDoorPin = (string) ($holdResult->reservation->doorCode ?? '');
        $this->assertNotSame('', $holdDoorPin);

        $holdHosts = $this->filterHostMessages($emailSender->getSentMessages(), $guestEmail);
        $this->assertSame($expectedHostRecipients, array_column($holdHosts, 'to'));
        foreach ($holdHosts as $msg) {
            $this->assertStringContainsString('v****@example.co', $msg['htmlBody']);
            $this->assertStringContainsString('****7788', $msg['htmlBody']);
            $this->assertStringNotContainsString($guestEmail, $msg['htmlBody']);
            $this->assertStringNotContainsString($guestPhone, $msg['htmlBody']);
            $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/' . $holdUid, $msg['htmlBody']);
            $this->assertStringNotContainsString($holdDoorPin, $msg['htmlBody']);
        }
        $emailSender->clear();

        // -----------------------------------------------------------------
        // 2. Pending Reservation Hold (PSE / Cash Voucher)
        // -----------------------------------------------------------------
        $gateway->stageCreateResult(new PaymentGatewayResult(
            success: true,
            paymentId: 'pay_pse_415_pending',
            status: 'pending',
            statusDetail: 'pending_waiting_transfer',
            paymentMethodId: 'pse',
            transactionAmount: 1610000.0,
            externalResourceUrl: 'https://mercadopago.com/pse/415',
            barcode: null,
            verificationCode: null
        ));
        $pendingResult = $engine->settleDirectCheckout(BookingPaymentRequest::fromArray([
            'property_id' => '1707',
            'check_in' => $checkIn2,
            'check_out' => $checkOut2,
            'guest_name' => $guestName,
            'guest_email' => $guestEmail,
            'guest_phone' => $guestPhone,
            'payment_method_id' => 'pse',
            'lang' => 'es',
            'idempotency_key' => 'idem_415_pse',
            'privacy_consent' => true,
        ]));
        $this->assertTrue($pendingResult->success);
        $pendingUid = (string) $pendingResult->reservationUid;

        $pendingHosts = $this->filterHostMessages($emailSender->getSentMessages(), $guestEmail);
        $this->assertSame($expectedHostRecipients, array_column($pendingHosts, 'to'));
        foreach ($pendingHosts as $msg) {
            $this->assertStringContainsString('PENDING RESERVATION HOLD:', $msg['subject']);
            $this->assertStringContainsString('v****@example.co', $msg['htmlBody']);
            $this->assertStringContainsString('****7788', $msg['htmlBody']);
            $this->assertStringNotContainsString($guestEmail, $msg['htmlBody']);
            $this->assertStringNotContainsString($guestPhone, $msg['htmlBody']);
            $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/' . $pendingUid, $msg['htmlBody']);
            $this->assertDoesNotMatchRegularExpression('/0\d{6}#/', $msg['htmlBody']);
        }
        $emailSender->clear();

        // -----------------------------------------------------------------
        // 3. Reservation Confirmation (via approved Mercado Pago webhook)
        // -----------------------------------------------------------------
        $stmtTotal = $this->pdo->prepare('SELECT total_price FROM reservations WHERE reservation_uid = :uid');
        $stmtTotal->execute([':uid' => $pendingUid]);
        $pendingTotal = (float) $stmtTotal->fetchColumn();

        $gateway->stagePaymentArray([
            'id' => 'pay_pse_415_pending',
            'status' => 'approved',
            'status_detail' => 'accredited',
            'external_reference' => $pendingUid,
            'transaction_amount' => $pendingTotal,
            'transaction_amount_refunded' => 0.0,
            'currency_id' => 'COP',
            'payment_method_id' => 'pse',
        ]);
        $confirmResult = $engine->reconcileWebhookPayment('pay_pse_415_pending', ActorContext::webhook('127.0.0.1'));
        $this->assertTrue($confirmResult->success);

        $confirmHosts = $this->filterHostMessages($emailSender->getSentMessages(), $guestEmail);
        $this->assertSame($expectedHostRecipients, array_column($confirmHosts, 'to'));
        foreach ($confirmHosts as $msg) {
            $this->assertStringContainsString('DIRECT BOOKING PAID CONFIRMED:', $msg['subject']);
            $this->assertStringContainsString('v****@example.co', $msg['htmlBody']);
            $this->assertStringContainsString('****7788', $msg['htmlBody']);
            $this->assertStringNotContainsString($guestEmail, $msg['htmlBody']);
            $this->assertStringNotContainsString($guestPhone, $msg['htmlBody']);
            $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/' . $pendingUid, $msg['htmlBody']);
            $this->assertDoesNotMatchRegularExpression('/0\d{6}#/', $msg['htmlBody']);
        }
        $emailSender->clear();

        // -----------------------------------------------------------------
        // 4. Real-Time Guest Registry Report (ONLY host notice with plaintext PIN!)
        // -----------------------------------------------------------------
        $submission = new GuestRegistrySubmission(
            reservationCode: $pendingUid,
            propertyId: '1707',
            checkIn: $checkIn2,
            checkOut: $checkOut2,
            occupants: [
                new OccupantDetails(
                    index: 1,
                    name: $guestName,
                    age: 31,
                    docType: 'Cédula de Ciudadanía',
                    docNum: $guestDoc,
                    email: $guestEmail,
                    phone: $guestPhone
                ),
            ],
            primaryGuestEmail: $guestEmail,
            ipAddress: '190.10.20.30',
            lang: 'es',
            privacyConsent: true
        );
        $regResult = $fulfillmentService->submitRegistry($submission);
        $this->assertTrue($regResult->success);
        $this->assertTrue($regResult->hostReportDispatched);
        $registryPin = (string) $regResult->doorCode;
        $this->assertMatchesRegularExpression('/^0[1-9]\d{5}#$/', $registryPin);

        $registryHosts = $this->filterHostMessages($emailSender->getSentMessages(), $guestEmail);
        $this->assertSame($expectedHostRecipients, array_column($registryHosts, 'to'));
        foreach ($registryHosts as $msg) {
            $this->assertStringContainsString('OceanViewFlats Guest Registry Report', $msg['subject']);
            // Plaintext smart-lock Access Credential PIN MUST appear here
            $this->assertStringContainsString($registryPin, $msg['htmlBody']);
            // ADR 0012 PII masking for email, phone, and government document number
            $this->assertStringContainsString('v****@example.co', $msg['htmlBody']);
            $this->assertStringContainsString('****7788', $msg['htmlBody']);
            $this->assertStringContainsString('****5432', $msg['htmlBody']);
            $this->assertStringNotContainsString($guestEmail, $msg['htmlBody']);
            $this->assertStringNotContainsString($guestPhone, $msg['htmlBody']);
            $this->assertStringNotContainsString($guestDoc, $msg['htmlBody']);
            // Authenticated Admin Console deep link
            $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/' . $pendingUid, $msg['htmlBody']);
        }
        $emailSender->clear();

        // -----------------------------------------------------------------
        // 5. Automated Mercado Pago Full-Refund Webhook Cancellation Notice
        // -----------------------------------------------------------------
        $gateway->stagePaymentArray([
            'id' => 'pay_pse_415_pending',
            'status' => 'refunded',
            'status_detail' => 'refunded',
            'external_reference' => $pendingUid,
            'transaction_amount' => $pendingTotal,
            'transaction_amount_refunded' => $pendingTotal,
            'currency_id' => 'COP',
            'payment_method_id' => 'pse',
            'refunds' => [
                ['id' => 'ref_415_full', 'amount' => $pendingTotal, 'status' => 'approved'],
            ],
        ]);
        $refundWebhookResult = $engine->reconcileWebhookPayment('pay_pse_415_pending', ActorContext::webhook('127.0.0.1'));
        $this->assertTrue($refundWebhookResult->success);

        $cancelHosts = $this->filterHostMessages($emailSender->getSentMessages(), $guestEmail);
        $this->assertSame($expectedHostRecipients, array_column($cancelHosts, 'to'));
        foreach ($cancelHosts as $msg) {
            $this->assertStringContainsString('[ADMIN] Reservation Cancelled:', $msg['subject']);
            $this->assertStringContainsString('External Refund Sync: Mercado Pago full refund webhook', $msg['htmlBody']);
            $this->assertStringContainsString('v****@example.co', $msg['htmlBody']);
            $this->assertStringContainsString('****7788', $msg['htmlBody']);
            $this->assertStringNotContainsString($guestEmail, $msg['htmlBody']);
            $this->assertStringNotContainsString($guestPhone, $msg['htmlBody']);
            $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/' . $pendingUid, $msg['htmlBody']);
            $this->assertStringNotContainsString($registryPin, $msg['htmlBody']);
        }
        $emailSender->clear();

        // -----------------------------------------------------------------
        // 6. Cancellation Settlement Adjustment Notice
        // -----------------------------------------------------------------
        $engine->cancel(
            $holdUid,
            new \OceanViewFlats\Domain\Reservation\CancellationRequest(
                reason: 'Manual cancellation prior to adjustment',
                refundAmountCop: 0.0,
                actor: ActorContext::admin(1, '127.0.0.1', 'PHPUnit'),
                sendCancellationEmail: false
            )
        );
        $emailSender->clear();

        $this->pdo->prepare("UPDATE reservations SET payment_status = 'approved' WHERE reservation_uid = :uid")
            ->execute([':uid' => $holdUid]);

        $engine->adjustCancellationSettlement(
            $holdUid,
            CancellationSettlementAdjustmentRequest::partialRefund(
                reason: 'Goodwill offline settlement adjustment',
                targetRefundedAmountCop: 500000.0,
                actor: ActorContext::admin(2, '127.0.0.1', 'PHPUnit'),
                sendCancellationEmail: false
            )
        );

        $adjHosts = $this->filterHostMessages($emailSender->getSentMessages(), $guestEmail);
        $this->assertSame($expectedHostRecipients, array_column($adjHosts, 'to'));
        // Guest email was not opted in -> 0 guest emails
        $this->assertCount(3, $emailSender->getSentMessages());
        foreach ($adjHosts as $msg) {
            $this->assertStringContainsString('Cancellation Settlement Adjusted:', $msg['subject']);
            $this->assertStringContainsString('Goodwill offline settlement adjustment', $msg['htmlBody']);
            $this->assertStringContainsString('v****@example.co', $msg['htmlBody']);
            $this->assertStringNotContainsString($guestEmail, $msg['htmlBody']);
            $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/' . $holdUid, $msg['htmlBody']);
            $this->assertStringNotContainsString($holdDoorPin, $msg['htmlBody']);
        }

        // -----------------------------------------------------------------
        // 7. Verify PII-Free Delivery Ledger (ZERO guest PII or PIN stored!)
        // -----------------------------------------------------------------
        $deliveries = $this->deliveryRepo->listRecent(100);
        $this->assertCount(21, $deliveries); // 7 host events * 3 eligible admins
        foreach ($deliveries as $record) {
            $this->assertSame(NotificationCategory::TRANSACTIONAL_HOST_NOTICES->value, $record->category);
            $this->assertSame(AdminNotificationDeliveryRepositoryInterface::STATUS_SENT, $record->status);
            $this->assertStringNotContainsString($guestName, $record->subject);
            $this->assertStringNotContainsString($guestEmail, $record->subject);
            $this->assertStringNotContainsString($guestPhone, $record->subject);
            $this->assertStringNotContainsString($guestDoc, $record->subject);
            $this->assertStringNotContainsString($registryPin, $record->subject);
            $this->assertStringNotContainsString(self::EMERGENCY_FALLBACK_EMAIL, $record->recipientEmailMasked);
        }
    }

    public function testCompleteRegistryManuallyRemainsSilentForHostRegistryReports(): void
    {
        $this->seedMixedAdminTeam();
        $emailSender = new InMemoryEmailSender();

        [$checkIn, $checkOut] = RelativeStayDates::future(25, 3);
        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, status, payment_status, registry_completed
            ) VALUES (
                'ovf_manual_silent_415', '1606', 'Manual Guest', 'manual@example.com', '+573001112233',
                '{$checkIn}', '{$checkOut}', 1200000.0, 'confirmed', 'approved', 0
            )
        ");

        $service = GuestLifecycleFulfillmentService::createDefault($this->pdo, [
            'email_sender' => $emailSender,
            'host_notification_email' => self::EMERGENCY_FALLBACK_EMAIL,
            'clearance_sync' => null,
            'notifications_now' => $this->fixedNow,
        ]);

        $result = $service->completeRegistryManually(
            reservationUid: 'ovf_manual_silent_415',
            admin: new AdminContext(adminUserId: 1, ipAddress: '127.0.0.1', userAgent: 'PHPUnit')
        );

        $this->assertTrue($result->success);
        $this->assertFalse($result->hostReportDispatched);
        $this->assertSame(0, $emailSender->count());
        $this->assertCount(0, $this->deliveryRepo->listRecent(50));
    }

    public function testEmergencyFallbackInvokedStrictlyWhenZeroEligibleActiveAdminsMatch(): void
    {
        // Only a viewer and an inactive admin exist -> zero eligible active recipients
        $this->pdo->exec("
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES
                (10, 'viewer@oceanviewflats.com', 'hash', 'Viewer', 'viewer', 1),
                (11, 'inactive@oceanviewflats.com', 'hash', 'Inactive', 'admin', 0);
        ");

        $emailSender = new InMemoryEmailSender();
        $engine = ReservationLifecycleEngineFactory::create($this->pdo, [
            'paymentGateway' => new InMemoryPaymentGateway(),
            'emailSender' => $emailSender,
            'hostNotificationEmail' => self::EMERGENCY_FALLBACK_EMAIL,
            'notificationsNow' => $this->fixedNow,
        ]);

        [$checkIn, $checkOut] = RelativeStayDates::future(40, 3);
        $hold = $engine->holdDirect(DirectHoldRequest::create(
            propertyId: '1606',
            checkIn: $checkIn,
            checkOut: $checkOut,
            primaryGuest: PrimaryGuest::create('Fallback Guest', 'fb.guest@example.com', '+573009990011', 'en'),
            actor: ActorContext::guest('127.0.0.1'),
            sendHoldEmail: true
        ));

        $hostMessages = $this->filterHostMessages($emailSender->getSentMessages(), 'fb.guest@example.com');
        $this->assertCount(1, $hostMessages);
        $this->assertSame(self::EMERGENCY_FALLBACK_EMAIL, $hostMessages[0]['to']);
        $this->assertStringContainsString('f****@example.com', $hostMessages[0]['htmlBody']);
        $this->assertStringNotContainsString('fb.guest@example.com', $hostMessages[0]['htmlBody']);
        $this->assertStringContainsString(
            'https://admin.oceanviewflats.com/reservations/' . $hold->reservation->reservationUid,
            $hostMessages[0]['htmlBody']
        );

        $fallbackRow = $this->deliveryRepo->findByDedupeKeyAndScope(
            'host_direct_hold:' . $hold->reservation->reservationUid,
            'fallback'
        );
        $this->assertNotNull($fallbackRow);
        $this->assertNull($fallbackRow->recipientUserId);
        $this->assertSame('sent', $fallbackRow->status);
    }

    public function testPerRecipientFailureIsolationDeliversToRemainingAdminsWithoutRecursiveAlerts(): void
    {
        $this->seedMixedAdminTeam();

        // Recipient-selective failing double: returns false for super@, throws for admin@, succeeds for manager@ & guest
        $selectiveSender = new class implements EmailSenderInterface {
            /** @var list<array{to: string, subject: string, htmlBody: string}> */
            public array $attempts = [];
            /** @var list<array{to: string, subject: string, htmlBody: string}> */
            public array $delivered = [];

            public function send(string $to, string $subject, string $htmlBody, array $headers = []): bool
            {
                $this->attempts[] = ['to' => $to, 'subject' => $subject, 'htmlBody' => $htmlBody];
                if ($to === 'super@oceanviewflats.com') {
                    return false;
                }
                if ($to === 'admin@oceanviewflats.com') {
                    throw new RuntimeException('Simulated per-recipient SMTP rejection');
                }
                $this->delivered[] = ['to' => $to, 'subject' => $subject, 'htmlBody' => $htmlBody];

                return true;
            }
        };

        $gateway = new InMemoryPaymentGateway();
        $gateway->stageCreateResult(new PaymentGatewayResult(
            success: true,
            paymentId: 'pay_iso_415',
            status: 'approved',
            statusDetail: 'accredited',
            paymentMethodId: 'visa',
            transactionAmount: 1610000.0
        ));

        $engine = ReservationLifecycleEngineFactory::create($this->pdo, [
            'paymentGateway' => $gateway,
            'emailSender' => $selectiveSender,
            'hostNotificationEmail' => self::EMERGENCY_FALLBACK_EMAIL,
            'notificationsNow' => $this->fixedNow,
        ]);

        [$checkIn, $checkOut] = RelativeStayDates::future(50, 4);
        $result = $engine->settleDirectCheckout(BookingPaymentRequest::fromArray([
            'property_id' => '1606',
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guest_name' => 'Isolation Guest',
            'guest_email' => 'iso.guest@example.com',
            'guest_phone' => '+573002223344',
            'payment_method_id' => 'visa',
            'token' => 'tok_iso_123',
            'installments' => 1,
            'lang' => 'en',
            'idempotency_key' => 'idem_iso_415',
            'privacy_consent' => true,
        ]));
        $this->assertTrue($result->success);

        // 1 guest email + 3 individual admin attempts (strictly zero recursive failure-alert emails)
        $this->assertCount(4, $selectiveSender->attempts);
        $deliveredRecipients = array_column($selectiveSender->delivered, 'to');
        $this->assertSame(['iso.guest@example.com', 'manager@oceanviewflats.com'], $deliveredRecipients);

        // Delivery ledger captures 2 failed + 1 sent with isolated error recording
        $failedRows = $this->deliveryRepo->listRecent(50, null, AdminNotificationDeliveryRepositoryInterface::STATUS_FAILED);
        $sentRows = $this->deliveryRepo->listRecent(50, null, AdminNotificationDeliveryRepositoryInterface::STATUS_SENT);
        $this->assertCount(2, $failedRows);
        $this->assertCount(1, $sentRows);
        $this->assertSame('user:3', $sentRows[0]->recipientScope);
    }

    public function testSubprocessRegistryAndWebhookEndpointsFanOutToSubscribedAdminsWithAdr0012Masking(): void
    {
        $dbFile = sys_get_temp_dir() . '/ovf_415_e2e_' . bin2hex(random_bytes(6)) . '.sqlite';
        $mailLogFile = sys_get_temp_dir() . '/ovf_415_mail_' . bin2hex(random_bytes(6)) . '.json';
        $nonceStorePath = sys_get_temp_dir() . '/ovf_415_nonces_' . bin2hex(random_bytes(6)) . '/store.json';

        try {
            $filePdo = new PDO('sqlite:' . $dbFile, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            MigrationRunner::run($filePdo, 'e2e_db');

            [$checkIn, $checkOut] = RelativeStayDates::future(32, 4);
            $filePdo->exec("
                INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
                VALUES
                    (1, 'super@oceanviewflats.com', 'hash', 'Super Admin', 'superadmin', 1),
                    (2, 'admin@oceanviewflats.com', 'hash', 'Primary Admin', 'admin', 1),
                    (3, 'manager@oceanviewflats.com', 'hash', 'Ops Manager', 'manager', 1),
                    (4, 'viewer@oceanviewflats.com', 'hash', 'Viewer', 'viewer', 1);

                INSERT INTO reservations (
                    reservation_uid, property_id, guest_name, guest_email, guest_phone,
                    check_in, check_out, total_price, status, payment_status,
                    mercadopago_payment_id, lang, registry_completed
                ) VALUES (
                    'ovf_e2e_415', '1606', 'Mateo Silva', 'mateo.silva@example.co', '+57 310 555 8899',
                    '{$checkIn}', '{$checkOut}', 1600000.0, 'confirmed', 'approved',
                    'mp_e2e_415', 'es', 0
                );
            ");

            // 1. Subprocess: public/api/registry-processor.php
            $captcha = CaptchaChallengeService::generate(self::TEST_CAPTCHA_SECRET);
            [$a, $b] = array_map('intval', explode('+', $captcha['challenge']));
            $registryPayload = [
                'reservation_code' => 'ovf_e2e_415',
                'property' => '1606',
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'guest_count' => 1,
                'guest_email_1' => 'mateo.silva@example.co',
                'guest_phone_1' => '+57 310 555 8899',
                'guest_name_1' => 'Mateo Silva',
                'guest_age_1' => 33,
                'guest_doc_type_1' => 'Passport',
                'guest_doc_num_1' => 'CO99887766',
                'privacy_consent' => '1',
                'privacy_policy_version' => '2026-10',
                'lang' => 'es',
                'captcha_challenge' => $captcha['challenge'],
                'captcha_signature' => $captcha['signature'],
                'captcha_response' => (string) ($a + $b),
            ];

            $regRes = $this->runRegistrySubprocess($dbFile, $mailLogFile, $nonceStorePath, $registryPayload);
            $this->assertSame(0, $regRes['exitCode'], $regRes['stderr']);
            $this->assertTrue($regRes['json']['success'] ?? false, $regRes['stdout']);
            $doorCode = (string) ($regRes['json']['door_code'] ?? '');
            $this->assertMatchesRegularExpression('/^0[1-9]\d{5}#$/', $doorCode);

            $rawRegMessages = json_decode((string) file_get_contents($mailLogFile), true);
            $this->assertIsArray($rawRegMessages);
            /** @var list<array{to: string, subject: string, htmlBody: string}> $regMessages */
            $regMessages = $rawRegMessages;
            // 3 host Registry Reports + 1 guest Access Dispatch
            $this->assertCount(4, $regMessages);
            $regHostMessages = array_values(array_filter(
                $regMessages,
                static fn (array $m): bool => $m['to'] !== 'mateo.silva@example.co'
            ));
            $this->assertSame(
                ['super@oceanviewflats.com', 'admin@oceanviewflats.com', 'manager@oceanviewflats.com'],
                array_column($regHostMessages, 'to')
            );
            foreach ($regHostMessages as $hostMsg) {
                $this->assertStringContainsString($doorCode, $hostMsg['htmlBody']);
                $this->assertStringContainsString('m****@example.co', $hostMsg['htmlBody']);
                $this->assertStringContainsString('****8899', $hostMsg['htmlBody']);
                $this->assertStringContainsString('****7766', $hostMsg['htmlBody']);
                $this->assertStringNotContainsString('mateo.silva@example.co', $hostMsg['htmlBody']);
                $this->assertStringNotContainsString('CO99887766', $hostMsg['htmlBody']);
                $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/ovf_e2e_415', $hostMsg['htmlBody']);
            }

            // 2. Subprocess: public/api/mercadopago-webhook.php (automated full-refund cancellation)
            @unlink($mailLogFile);
            $webhookRes = $this->runWebhookFullRefundSubprocess($dbFile, $mailLogFile, 'mp_e2e_415', 'ovf_e2e_415', 1600000.0);
            $this->assertSame(0, $webhookRes['exitCode'], $webhookRes['stderr']);
            $this->assertTrue($webhookRes['json']['success'] ?? false, $webhookRes['stdout']);

            $rawWhMessages = json_decode((string) file_get_contents($mailLogFile), true);
            $this->assertIsArray($rawWhMessages);
            /** @var list<array{to: string, subject: string, htmlBody: string}> $whMessages */
            $whMessages = $rawWhMessages;
            // 1 guest cancellation notice + 3 individual host cancellation notices
            $this->assertCount(4, $whMessages);
            $whHostMessages = array_values(array_filter(
                $whMessages,
                static fn (array $m): bool => $m['to'] !== 'mateo.silva@example.co'
            ));
            $this->assertSame(
                ['super@oceanviewflats.com', 'admin@oceanviewflats.com', 'manager@oceanviewflats.com'],
                array_column($whHostMessages, 'to')
            );
            foreach ($whHostMessages as $hostMsg) {
                $this->assertStringContainsString('[ADMIN] Reservation Cancelled:', $hostMsg['subject']);
                $this->assertStringContainsString('m****@example.co', $hostMsg['htmlBody']);
                $this->assertStringContainsString('****8899', $hostMsg['htmlBody']);
                $this->assertStringNotContainsString('mateo.silva@example.co', $hostMsg['htmlBody']);
                $this->assertStringNotContainsString('+57 310 555 8899', $hostMsg['htmlBody']);
                $this->assertStringNotContainsString($doorCode, $hostMsg['htmlBody']);
                $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/ovf_e2e_415', $hostMsg['htmlBody']);
            }
        } finally {
            @unlink($dbFile);
            @unlink($mailLogFile);
            @unlink($nonceStorePath);
            if (is_dir(dirname($nonceStorePath))) {
                @rmdir(dirname($nonceStorePath));
            }
            @unlink(sys_get_temp_dir() . '/ovf_registry_rate_limits.json');
            @unlink(sys_get_temp_dir() . '/ovf_webhook_rate_limits.json');
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{exitCode: int, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    private function runRegistrySubprocess(string $dbFile, string $mailLogFile, string $nonceStorePath, array $payload): array
    {
        @unlink(sys_get_temp_dir() . '/ovf_registry_rate_limits.json');
        $autoload = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $endpoint = var_export(dirname(__DIR__, 3) . '/public/api/registry-processor.php', true);
        $dbExport = var_export('sqlite:' . $dbFile, true);
        $mailLogExport = var_export($mailLogFile, true);
        $secretExport = var_export(self::TEST_CAPTCHA_SECRET, true);
        $nonceExport = var_export($nonceStorePath, true);
        $fallbackExport = var_export(self::EMERGENCY_FALLBACK_EMAIL, true);

        $code = <<<PHP
require_once {$autoload};
\$_SERVER['REQUEST_METHOD'] = 'POST';
\$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
\$_SERVER['HTTP_REFERER'] = 'https://www.oceanviewflats.com/registry/';
\$_ENV['CAPTCHA_SECRET'] = {$secretExport};
\$_ENV['CAPTCHA_NONCE_STORE_PATH'] = {$nonceExport};
\$testEncKey = str_repeat('a', 32);
\$_ENV['APP_ENCRYPTION_KEY'] = \$testEncKey;
\$_ENV['RECIPIENT_EMAIL'] = {$fallbackExport};
putenv('CAPTCHA_SECRET=' . {$secretExport});
putenv('CAPTCHA_NONCE_STORE_PATH=' . {$nonceExport});
putenv('APP_ENCRYPTION_KEY=' . \$testEncKey);
putenv('RECIPIENT_EMAIL=' . {$fallbackExport});
\$_ENV['HUESPED_MANAGER_1606_CHECK'] = 'test-check-1606';
\$_ENV['HUESPED_MANAGER_1707_CHECK'] = 'test-check-1707';
\$GLOBALS['TEST_PDO'] = new PDO({$dbExport}, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
\$GLOBALS['TEST_CLEARANCE_TRANSPORT'] = new class implements \\OceanViewFlats\\Domain\\Fulfillment\\HttpTransportInterface {
    public function post(string \$url, array|string \$data = [], array \$headers = [], array \$options = []): array {
        if (str_contains(\$url, 'reg_guest_owner_pre.php')) {
            return ['statusCode' => 200, 'body' => json_encode(['last_id' => 415]), 'headers' => [], 'cookies' => ['PHPSESSID' => 'sess-415'], 'error' => null];
        }
        return ['statusCode' => 302, 'body' => '', 'headers' => ['location' => 'success.php?hpsucc=succ&book=415'], 'cookies' => [], 'error' => null];
    }
};
\$GLOBALS['TEST_EMAIL_SENDER'] = new class({$mailLogExport}) implements \\OceanViewFlats\\Domain\\Fulfillment\\EmailSenderInterface {
    public function __construct(private readonly string \$logFile) {}
    public function send(string \$to, string \$subject, string \$htmlBody, array \$headers = []): bool {
        \$list = file_exists(\$this->logFile) ? json_decode((string) file_get_contents(\$this->logFile), true) : [];
        if (!is_array(\$list)) { \$list = []; }
        \$list[] = ['to' => \$to, 'subject' => \$subject, 'htmlBody' => \$htmlBody];
        file_put_contents(\$this->logFile, json_encode(\$list));
        return true;
    }
};
require {$endpoint};
PHP;

        return $this->execPhp($code, (string) json_encode($payload));
    }

    /**
     * @return array{exitCode: int, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    private function runWebhookFullRefundSubprocess(
        string $dbFile,
        string $mailLogFile,
        string $paymentId,
        string $reservationUid,
        float $totalPrice
    ): array {
        @unlink(sys_get_temp_dir() . '/ovf_webhook_rate_limits.json');
        $secret = 'test_webhook_secret_415';
        $requestId = 'req-415-refund';
        $ts = (string) time();
        $v1 = hash_hmac('sha256', "id:{$paymentId};request-id:{$requestId};ts:{$ts};", $secret);

        $autoload = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $endpoint = var_export(dirname(__DIR__, 3) . '/public/api/mercadopago-webhook.php', true);
        $dbExport = var_export('sqlite:' . $dbFile, true);
        $mailLogExport = var_export($mailLogFile, true);
        $sigExport = var_export("ts={$ts},v1={$v1}", true);
        $reqIdExport = var_export($requestId, true);
        $secretExport = var_export($secret, true);
        $fallbackExport = var_export(self::EMERGENCY_FALLBACK_EMAIL, true);
        $paymentArrayExport = var_export([
            'id' => $paymentId,
            'status' => 'refunded',
            'status_detail' => 'refunded',
            'external_reference' => $reservationUid,
            'transaction_amount' => $totalPrice,
            'transaction_amount_refunded' => $totalPrice,
            'currency_id' => 'COP',
            'payment_method_id' => 'pse',
            'refunds' => [
                ['id' => 991122, 'payment_id' => $paymentId, 'amount' => $totalPrice, 'status' => 'approved'],
            ],
        ], true);

        $code = <<<PHP
require_once {$autoload};
\$_SERVER['REQUEST_METHOD'] = 'POST';
\$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
\$_SERVER['HTTP_X_SIGNATURE'] = {$sigExport};
\$_SERVER['HTTP_X_REQUEST_ID'] = {$reqIdExport};
\$_ENV['MERCADOPAGO_WEBHOOK_SECRET'] = {$secretExport};
\$_ENV['RECIPIENT_EMAIL'] = {$fallbackExport};
putenv('MERCADOPAGO_WEBHOOK_SECRET=' . {$secretExport});
putenv('RECIPIENT_EMAIL=' . {$fallbackExport});
\$GLOBALS['TEST_PDO'] = new PDO({$dbExport}, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
\$gateway = new \\OceanViewFlats\\Domain\\Payment\\InMemoryPaymentGateway();
\$gateway->stagePaymentArray({$paymentArrayExport});
\$GLOBALS['TEST_PAYMENT_GATEWAY'] = \$gateway;
\$GLOBALS['TEST_EMAIL_SENDER'] = new class({$mailLogExport}) implements \\OceanViewFlats\\Domain\\Fulfillment\\EmailSenderInterface {
    public function __construct(private readonly string \$logFile) {}
    public function send(string \$to, string \$subject, string \$htmlBody, array \$headers = []): bool {
        \$list = file_exists(\$this->logFile) ? json_decode((string) file_get_contents(\$this->logFile), true) : [];
        if (!is_array(\$list)) { \$list = []; }
        \$list[] = ['to' => \$to, 'subject' => \$subject, 'htmlBody' => \$htmlBody];
        file_put_contents(\$this->logFile, json_encode(\$list));
        return true;
    }
};
require {$endpoint};
PHP;

        return $this->execPhp($code, (string) json_encode(['type' => 'payment', 'data' => ['id' => $paymentId]]));
    }

    /**
     * @return array{exitCode: int, stdout: string, stderr: string, json: ?array<string, mixed>}
     */
    private function execPhp(string $phpCode, string $stdin): array
    {
        $process = proc_open(
            ['php', '-r', $phpCode],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);

        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $decoded = json_decode($stdout, true);

        return [
            'exitCode' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'json' => is_array($decoded) ? $decoded : null,
        ];
    }
}
