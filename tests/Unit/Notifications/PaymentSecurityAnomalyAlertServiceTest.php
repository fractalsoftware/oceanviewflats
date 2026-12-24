<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender;
use OceanViewFlats\Domain\Notifications\AdminNotificationDeliveryRepositoryInterface;
use OceanViewFlats\Domain\Notifications\AdminNotificationDispatcher;
use OceanViewFlats\Domain\Notifications\NotificationCategory;
use OceanViewFlats\Domain\Notifications\PaymentSecurityAnomalyAlertService;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationDeliveryRepository;
use OceanViewFlats\Domain\Payment\PaymentDetails;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Reservation\ReservationStatus;
use PDO;
use PHPUnit\Framework\TestCase;

final class PaymentSecurityAnomalyAlertServiceTest extends TestCase
{
    private PDO $pdo;
    private InMemoryEmailSender $emailSender;
    private PdoAdminNotificationDeliveryRepository $deliveryRepo;
    private DateTimeZone $tz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tz = new DateTimeZone('America/Bogota');
        $this->pdo = AdminDatabaseTestHelper::createDatabase();
        $this->emailSender = new InMemoryEmailSender();
        $this->deliveryRepo = new PdoAdminNotificationDeliveryRepository($this->pdo);

        // Seed 4 active roles + 1 inactive admin to verify strict PRIVILEGED ceiling
        $this->pdo->exec("
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active) VALUES
                (1, 'super@oceanviewflats.com', 'hash', 'Sofia Super', 'superadmin', 1),
                (2, 'admin@oceanviewflats.com', 'hash', 'Andres Admin', 'admin', 1),
                (3, 'manager@oceanviewflats.com', 'hash', 'Mateo Manager', 'manager', 1),
                (4, 'viewer@oceanviewflats.com', 'hash', 'Valeria Viewer', 'viewer', 1),
                (5, 'inactive.admin@oceanviewflats.com', 'hash', 'Ivan Inactive', 'admin', 0);
        ");
    }

    private function createService(DateTimeImmutable $now): PaymentSecurityAnomalyAlertService
    {
        $dispatcher = AdminNotificationDispatcher::createDefault(
            pdo: $this->pdo,
            emailSender: $this->emailSender,
            fallbackEmail: 'fallback@oceanviewflats.com',
            now: $now
        );

        return new PaymentSecurityAnomalyAlertService($dispatcher, now: $now);
    }

    public function testResurrectionDefenseAlertEnforcesRbacPiiMaskingAndDeduplication(): void
    {
        $now = new DateTimeImmutable('2026-10-15 14:10:00', $this->tz);
        $service = $this->createService($now);

        $reservation = Reservation::create(
            reservationUid: 'ovf_resurrect_001',
            propertyId: '1606',
            guestName: 'Camila Guest',
            guestEmail: 'camila.secret@example.com',
            guestPhone: '+573105559876',
            checkIn: '2026-11-10',
            checkOut: '2026-11-14',
            totalPrice: 1800000.0,
            status: ReservationStatus::CANCELLED,
            doorCode: '048291#'
        );

        $payment = PaymentDetails::fromArray([
            'id' => 'mp_pay_990011',
            'status' => 'approved',
            'external_reference' => 'ovf_resurrect_001',
            'transaction_amount' => 1800000.0,
            'currency_id' => 'COP',
            'payment_method_id' => 'visa',
        ]);

        $first = $service->notifyResurrectionDefense($reservation, $payment, $now);
        $this->assertNotNull($first);
        $this->assertSame(2, $first->sentCount);
        $this->assertSame('resurrection_defense:ovf_resurrect_001:mp_pay_990011', $first->dedupeKey);

        $messages = $this->emailSender->getSentMessages();
        $this->assertCount(2, $messages);
        $recipients = array_column($messages, 'to');
        sort($recipients);
        $this->assertSame(['admin@oceanviewflats.com', 'super@oceanviewflats.com'], $recipients);

        // Strict ADR 0012 PII masking, PIN omission, and authenticated deep link
        $body = $messages[0]['htmlBody'];
        $this->assertStringContainsString('c****@example.com', $body);
        $this->assertStringContainsString('****9876', $body);
        $this->assertStringNotContainsString('camila.secret@example.com', $body);
        $this->assertStringNotContainsString('+573105559876', $body);
        $this->assertStringNotContainsString('048291#', $body);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/ovf_resurrect_001', $body);
        $this->assertStringContainsString('mp_pay_990011', $body);

        // Duplicate replay for same (reservation_uid, payment_id) sends zero additional emails
        $second = $service->notifyResurrectionDefense($reservation, $payment, $now->modify('+5 minutes'));
        $this->assertNotNull($second);
        $this->assertSame(0, $second->sentCount);
        $this->assertSame(2, $second->skippedDuplicateCount);
        $this->assertCount(2, $this->emailSender->getSentMessages());
    }

    public function testExternalRefundAlertDeduplicatesByUidPaymentAndAmountAndRealertsOnIncrease(): void
    {
        $now = new DateTimeImmutable('2026-10-15 15:00:00', $this->tz);
        $service = $this->createService($now);

        $reservation = Reservation::create(
            reservationUid: 'ovf_ref_002',
            propertyId: '1707',
            guestName: 'Diego Traveler',
            guestEmail: 'diego.raw@example.co',
            guestPhone: '+573201234567',
            checkIn: '2026-11-20',
            checkOut: '2026-11-24',
            totalPrice: 2000000.0,
            status: ReservationStatus::CONFIRMED,
            doorCode: '099112#'
        );

        $payment = PaymentDetails::fromArray([
            'id' => 'mp_pay_554433',
            'status' => 'partially_refunded',
            'external_reference' => 'ovf_ref_002',
            'transaction_amount' => 2000000.0,
            'transaction_amount_refunded' => 500000.0,
            'currency_id' => 'COP',
        ]);

        // 1. First partial refund (500,000 COP)
        $res1 = $service->notifyExternalRefund(
            PaymentSecurityAnomalyAlertService::EVENT_EXTERNAL_PARTIAL_REFUND,
            $reservation,
            $payment,
            500000.0,
            0.0,
            $now
        );
        $this->assertNotNull($res1);
        $this->assertSame(2, $res1->sentCount);
        $this->assertSame('external_refund:ovf_ref_002:mp_pay_554433:500000.00', $res1->dedupeKey);
        $this->assertCount(2, $this->emailSender->getSentMessages());

        $body = $this->emailSender->getSentMessages()[0]['htmlBody'];
        $this->assertStringContainsString('$ 2.000.000 COP', $body);
        $this->assertStringContainsString('$ 500.000 COP', $body);
        $this->assertStringContainsString('$ 1.500.000 COP', $body); // Net retained balance
        $this->assertStringContainsString('d****@example.co', $body);
        $this->assertStringContainsString('****4567', $body);
        $this->assertStringNotContainsString('diego.raw@example.co', $body);
        $this->assertStringNotContainsString('+573201234567', $body);
        $this->assertStringNotContainsString('099112#', $body);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/ovf_ref_002', $body);

        // 2. Same refunded amount replay -> deduplicated
        $res2 = $service->notifyExternalRefund(
            PaymentSecurityAnomalyAlertService::EVENT_EXTERNAL_PARTIAL_REFUND,
            $reservation,
            $payment,
            500000.0,
            0.0,
            $now->modify('+2 minutes')
        );
        $this->assertNotNull($res2);
        $this->assertSame(0, $res2->sentCount);
        $this->assertCount(2, $this->emailSender->getSentMessages());

        // 3. Cumulative refund increases to 900,000 COP -> dispatches fresh alert
        $res3 = $service->notifyExternalRefund(
            PaymentSecurityAnomalyAlertService::EVENT_EXTERNAL_PARTIAL_REFUND,
            $reservation,
            $payment,
            900000.0,
            500000.0,
            $now->modify('+10 minutes')
        );
        $this->assertNotNull($res3);
        $this->assertSame(2, $res3->sentCount);
        $this->assertSame('external_refund:ovf_ref_002:mp_pay_554433:900000.00', $res3->dedupeKey);
        $this->assertCount(4, $this->emailSender->getSentMessages());
    }

    public function testWebhookAnomalyEnforcesRollingHourlyThrottlingAndAccumulatesIncidentCount(): void
    {
        $t0 = new DateTimeImmutable('2026-10-15 14:50:00', $this->tz);
        $service = $this->createService($t0);

        // 1. First hmac_invalid at 14:50 -> sends immediately with 1 incident
        $r1 = $service->notifyWebhookAnomaly(
            PaymentSecurityAnomalyAlertService::ANOMALY_HMAC_INVALID,
            ['payment_id' => '9001', 'client_ip' => '198.51.100.10'],
            null,
            $t0
        );
        $this->assertNotNull($r1);
        $this->assertSame(2, $r1->sentCount);
        $this->assertSame('webhook_anomaly:hmac_invalid:2026-10-15-14', $r1->dedupeKey);
        $this->assertCount(2, $this->emailSender->getSentMessages());
        $this->assertStringContainsString('(1 incident)', $this->emailSender->getSentMessages()[0]['subject']);

        // 2. Second hmac_invalid in same clock hour (14:55) -> throttled (0 sent)
        $r2 = $service->notifyWebhookAnomaly(
            PaymentSecurityAnomalyAlertService::ANOMALY_HMAC_INVALID,
            ['payment_id' => '9002', 'client_ip' => '198.51.100.10'],
            null,
            $t0->modify('+5 minutes')
        );
        $this->assertNotNull($r2);
        $this->assertSame(0, $r2->sentCount);
        $this->assertCount(2, $this->emailSender->getSentMessages());

        // 3. Cross-clock-hour hit at 15:05 (only 15 min after 14:50) -> STILL throttled by rolling hour cooldown!
        $r3 = $service->notifyWebhookAnomaly(
            PaymentSecurityAnomalyAlertService::ANOMALY_HMAC_INVALID,
            ['payment_id' => '9003', 'client_ip' => '198.51.100.10'],
            null,
            $t0->modify('+15 minutes')
        );
        $this->assertNotNull($r3);
        $this->assertSame(0, $r3->sentCount);
        $this->assertSame(2, $r3->suppressedCount);
        $this->assertCount(2, $this->emailSender->getSentMessages());

        // 4. Different anomaly type (currency_mismatch) at 14:56 -> NOT throttled by hmac_invalid
        $rDiff = $service->notifyWebhookAnomaly(
            PaymentSecurityAnomalyAlertService::ANOMALY_CURRENCY_MISMATCH,
            [
                'payment_id' => '9004',
                'reservation_uid' => 'ovf_curr_1',
                'expected_currency' => 'COP',
                'observed_currency' => 'USD',
            ],
            null,
            $t0->modify('+6 minutes')
        );
        $this->assertNotNull($rDiff);
        $this->assertSame(2, $rDiff->sentCount);
        $this->assertCount(4, $this->emailSender->getSentMessages());
        $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/ovf_curr_1', $this->emailSender->getSentMessages()[2]['htmlBody']);

        // 5. hmac_invalid at 15:51 (>60 min after 14:50) -> sends with accumulated count = 3 (2 suppressed + 1 current)
        $r4 = $service->notifyWebhookAnomaly(
            PaymentSecurityAnomalyAlertService::ANOMALY_HMAC_INVALID,
            ['payment_id' => '9005', 'client_ip' => '198.51.100.10'],
            null,
            $t0->modify('+61 minutes')
        );
        $this->assertNotNull($r4);
        $this->assertSame(2, $r4->sentCount);
        $this->assertCount(6, $this->emailSender->getSentMessages());
        $this->assertStringContainsString('(3 incidents)', $this->emailSender->getSentMessages()[4]['subject']);
        $this->assertStringContainsString('3 incident(s)', $this->emailSender->getSentMessages()[4]['htmlBody']);

        // Internal suppressed incident markers must NOT pollute operator-facing Recent Delivery Log,
        // while real cooldown-suppressed dispatches (at 15:05) surface under status='suppressed'
        $recent = $this->deliveryRepo->listRecent(50, NotificationCategory::PAYMENT_SECURITY_ANOMALIES->value);
        $this->assertCount(8, $recent);
        foreach ($recent as $record) {
            $this->assertNotSame('operational_alert_state', $record->eventType);
        }
        $this->assertCount(
            6,
            $this->deliveryRepo->listRecent(
                50,
                NotificationCategory::PAYMENT_SECURITY_ANOMALIES->value,
                AdminNotificationDeliveryRepositoryInterface::STATUS_SENT
            )
        );
        $this->assertCount(
            2,
            $this->deliveryRepo->listRecent(
                50,
                NotificationCategory::PAYMENT_SECURITY_ANOMALIES->value,
                AdminNotificationDeliveryRepositoryInterface::STATUS_SUPPRESSED
            )
        );
    }

    public function testAdminLockoutAlertMasksEmailOmitsCredentialsAndDeduplicatesPerLockoutWindow(): void
    {
        $now = new DateTimeImmutable('2026-10-15 16:00:00', $this->tz);
        $service = $this->createService($now);

        $r1 = $service->notifyAdminLockout(
            userId: 3,
            email: 'manager@oceanviewflats.com',
            accountRole: 'manager',
            failedAttempts: 5,
            lockedUntil: '2026-10-15 16:15:00',
            clientIp: '203.0.113.77',
            now: $now
        );
        $this->assertNotNull($r1);
        $this->assertSame(2, $r1->sentCount);
        $this->assertSame('admin_lockout:3:2026-10-15T16:15:00', $r1->dedupeKey);

        $messages = $this->emailSender->getSentMessages();
        $this->assertCount(2, $messages);
        $recipients = array_column($messages, 'to');
        sort($recipients);
        $this->assertSame(['admin@oceanviewflats.com', 'super@oceanviewflats.com'], $recipients);

        $this->assertStringContainsString('m****@oceanviewflats.com', $messages[0]['subject']);
        $this->assertStringNotContainsString('manager@oceanviewflats.com', $messages[0]['subject']);
        $this->assertStringContainsString('m****@oceanviewflats.com', $messages[0]['htmlBody']);
        $this->assertStringNotContainsString('manager@oceanviewflats.com', $messages[0]['htmlBody']);
        $this->assertStringContainsString('203.0.113.77', $messages[0]['htmlBody']);
        $this->assertStringContainsString('Locked Until (COT)', $messages[0]['htmlBody']);
        $this->assertStringContainsString('2026-10-15 16:15:00 COT', $messages[0]['htmlBody']);
        $this->assertStringContainsString('https://admin.oceanviewflats.com/audit-logs', $messages[0]['htmlBody']);

        // Same lockout window deduplicates
        $r2 = $service->notifyAdminLockout(
            userId: 3,
            email: 'manager@oceanviewflats.com',
            accountRole: 'manager',
            failedAttempts: 5,
            lockedUntil: '2026-10-15 16:15:00',
            clientIp: '203.0.113.77',
            now: $now->modify('+2 minutes')
        );
        $this->assertNotNull($r2);
        $this->assertSame(0, $r2->sentCount);
        $this->assertCount(2, $this->emailSender->getSentMessages());
    }

    public function testWebhookAnomalyRendersOptionalHttpMethodAndOmitsWhenAbsent(): void
    {
        $now = new DateTimeImmutable('2026-10-15 17:00:00', $this->tz);
        $service = $this->createService($now);

        // 1. With http_method provided (including lowercase / control characters to verify sanitization)
        $rWithMethod = $service->notifyWebhookAnomaly(
            PaymentSecurityAnomalyAlertService::ANOMALY_HMAC_MISSING,
            [
                'http_method' => "post\r\n",
                'client_ip' => '198.51.100.77',
            ],
            null,
            $now
        );
        $this->assertNotNull($rWithMethod);
        $this->assertSame(2, $rWithMethod->sentCount);
        $withMethodHtml = $this->emailSender->getSentMessages()[0]['htmlBody'];
        $this->assertStringContainsString('HTTP Method', $withMethodHtml);
        $this->assertStringContainsString('>POST<', $withMethodHtml);

        // 2. Without http_method (e.g., domain-layer currency mismatch) -> HTTP Method row omitted
        $rWithoutMethod = $service->notifyWebhookAnomaly(
            PaymentSecurityAnomalyAlertService::ANOMALY_CURRENCY_MISMATCH,
            [
                'payment_id' => 'pay_no_method',
                'expected_currency' => 'COP',
                'observed_currency' => 'USD',
            ],
            null,
            $now
        );
        $this->assertNotNull($rWithoutMethod);
        $this->assertSame(2, $rWithoutMethod->sentCount);
        $withoutMethodHtml = $this->emailSender->getSentMessages()[2]['htmlBody'];
        $this->assertStringNotContainsString('HTTP Method', $withoutMethodHtml);
    }
}
