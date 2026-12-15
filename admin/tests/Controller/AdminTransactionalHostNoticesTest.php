<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Controller;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender;
use OceanViewFlats\Domain\Notifications\NotificationCategory;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationDeliveryRepository;
use OceanViewFlats\Domain\Notifications\PdoAdminNotificationPreferenceRepository;
use OceanViewFlats\Domain\Payment\InMemoryPaymentGateway;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Admin Console HTTP Kernel integration tests for Ticket #415:
 * Verifies RBAC-scoped host notice fan-out on cancellations & settlement adjustments,
 * ADR 0012 PII masking, PIN exclusion, manual registry completion silence, and
 * RECIPIENT_EMAIL emergency fallback through AdminApp::handle().
 */
final class AdminTransactionalHostNoticesTest extends TestCase
{
    private const FALLBACK_EMAIL = 'emergency-admin@oceanviewflats.com';

    private PDO $pdo;
    private InMemoryEmailSender $emailSender;
    private InMemoryPaymentGateway $paymentGateway;
    private AdminApp $app;
    private PdoAdminNotificationPreferenceRepository $preferenceRepo;
    private PdoAdminNotificationDeliveryRepository $deliveryRepo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pdo = AdminDatabaseTestHelper::createDatabase();
        $this->emailSender = new InMemoryEmailSender();
        $this->paymentGateway = new InMemoryPaymentGateway();
        $this->preferenceRepo = new PdoAdminNotificationPreferenceRepository($this->pdo);
        $this->deliveryRepo = new PdoAdminNotificationDeliveryRepository($this->pdo);

        $this->seedAdminTeam();
        $this->seedReservations();

        $this->app = AdminApp::createDefault($this->pdo, [
            'email_sender' => $this->emailSender,
            'payment_gateway' => $this->paymentGateway,
            'recipient_email' => self::FALLBACK_EMAIL,
            'condominium_clearance_sync' => null,
            'notifications_now' => new DateTimeImmutable('2026-10-20 10:00:00', new DateTimeZone('America/Bogota')),
        ]);
    }

    private function seedAdminTeam(): void
    {
        $hash = password_hash('Secret123!', PASSWORD_BCRYPT);
        $stmt = $this->pdo->prepare('
            INSERT INTO admin_users (id, name, email, password_hash, role, is_active)
            VALUES (:id, :name, :email, :hash, :role, :active)
        ');
        foreach ([
            [1, 'Super Operator', 'super@oceanviewflats.com', 'superadmin', 1],
            [2, 'Admin Operator', 'admin@oceanviewflats.com', 'admin', 1],
            [3, 'Manager Operator', 'manager@oceanviewflats.com', 'manager', 1],
            [4, 'Viewer Operator', 'viewer@oceanviewflats.com', 'viewer', 1],
            [5, 'Inactive Admin', 'inactive@oceanviewflats.com', 'admin', 0],
        ] as [$id, $name, $email, $role, $active]) {
            $stmt->execute([
                ':id' => $id,
                ':name' => $name,
                ':email' => $email,
                ':hash' => $hash,
                ':role' => $role,
                ':active' => $active,
            ]);
        }
    }

    private function seedReservations(): void
    {
        $checkIn = (new DateTimeImmutable('+40 days'))->format('Y-m-d');
        $checkOut = (new DateTimeImmutable('+44 days'))->format('Y-m-d');

        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, refunded_amount, status, payment_status,
                mercadopago_payment_id, source, door_code, lang, registry_completed
            ) VALUES (
                'res-admin-415-cancel', '1606', 'Andres Morales', 'andres.morales@example.co', '+57 320 111 4455',
                '{$checkIn}', '{$checkOut}', 1800000.00, 0.00, 'confirmed', 'approved',
                'mp-pay-415-admin', 'web', '0887766#', 'es', 0
            );

            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, refunded_amount, status, payment_status,
                source, door_code, lang, registry_completed
            ) VALUES (
                'res-admin-415-manual', '1707', 'Lucia Manual', 'lucia.manual@example.co', '+57 320 222 6677',
                '{$checkIn}', '{$checkOut}', 1400000.00, 0.00, 'confirmed', 'approved',
                'bank_transfer', NULL, 'en', 0
            );
        ");
    }

    /**
     * @return array<string, mixed>
     */
    private function makeAdminSession(int $userId = 2, string $role = 'admin'): array
    {
        return [
            'admin_user_id' => $userId,
            'admin_user_name' => 'Admin Operator',
            'admin_user_email' => 'admin@oceanviewflats.com',
            'admin_user_role' => $role,
            'csrf_token' => 'csrf-415-admin',
        ];
    }

    public function testAdminCancellationFansOutMaskedHostNoticesAndExcludesPinViewerInactiveAndFallback(): void
    {
        $session = $this->makeAdminSession();

        $response = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-admin-415-cancel/cancel',
                post: [
                    'csrf_token' => 'csrf-415-admin',
                    'reason' => 'Guest requested reschedule',
                    'refund_type' => 'full',
                    'send_cancellation_email' => '1',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );

        $this->assertSame(200, $response->getStatusCode());

        $sent = $this->emailSender->getSentMessages();
        // 1 guest notice + 3 individual host notices (super, admin, manager)
        $this->assertCount(4, $sent);
        $this->assertSame('andres.morales@example.co', $sent[0]['to']);

        $hostMessages = array_slice($sent, 1);
        $this->assertSame(
            ['super@oceanviewflats.com', 'admin@oceanviewflats.com', 'manager@oceanviewflats.com'],
            array_column($hostMessages, 'to')
        );

        foreach ($hostMessages as $msg) {
            $this->assertStringContainsString('[ADMIN] Reservation Cancelled:', $msg['subject']);
            $this->assertStringContainsString('Guest requested reschedule', $msg['htmlBody']);
            $this->assertStringContainsString('a****@example.co', $msg['htmlBody']);
            $this->assertStringContainsString('****4455', $msg['htmlBody']);
            $this->assertStringNotContainsString('andres.morales@example.co', $msg['htmlBody']);
            $this->assertStringNotContainsString('+57 320 111 4455', $msg['htmlBody']);
            $this->assertStringNotContainsString('0887766#', $msg['htmlBody']);
            $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/res-admin-415-cancel', $msg['htmlBody']);
        }

        // PII-free delivery ledger check
        $deliveries = $this->deliveryRepo->listRecent(50);
        $this->assertCount(3, $deliveries);
        foreach ($deliveries as $record) {
            $this->assertStringNotContainsString('Andres Morales', $record->subject);
            $this->assertStringNotContainsString('andres.morales@example.co', $record->subject);
            $this->assertStringNotContainsString('0887766#', $record->subject);
        }
    }

    public function testAdminManualRegistryCompletionStaysSilentForHostRegistryReports(): void
    {
        $session = $this->makeAdminSession(userId: 3, role: 'manager');

        $response = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-admin-415-manual/registry/complete',
                post: ['csrf_token' => 'csrf-415-admin'],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $this->emailSender->count());
        $this->assertCount(0, $this->deliveryRepo->listRecent(50));
    }

    public function testFallbackTriggeredWhenAllEligibleAdminsOptOutOfTransactionalHostNotices(): void
    {
        foreach ([1, 2, 3] as $userId) {
            $this->preferenceRepo->setUserPreference(
                adminUserId: $userId,
                category: NotificationCategory::TRANSACTIONAL_HOST_NOTICES,
                isEnabled: false,
                updatedBy: 1
            );
        }

        $session = $this->makeAdminSession();
        $response = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-admin-415-cancel/cancel',
                post: [
                    'csrf_token' => 'csrf-415-admin',
                    'reason' => 'Fallback verification cancellation',
                    'refund_type' => 'none',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );

        $this->assertSame(200, $response->getStatusCode());

        // Guest email unchecked -> strictly 1 emergency fallback host email
        $sent = $this->emailSender->getSentMessages();
        $this->assertCount(1, $sent);
        $this->assertSame(self::FALLBACK_EMAIL, $sent[0]['to']);
        $this->assertStringContainsString('Fallback verification cancellation', $sent[0]['htmlBody']);
        $this->assertStringContainsString('a****@example.co', $sent[0]['htmlBody']);
        $this->assertStringNotContainsString('andres.morales@example.co', $sent[0]['htmlBody']);

        $deliveries = $this->deliveryRepo->listRecent(10);
        $this->assertCount(1, $deliveries);
        $this->assertSame('fallback', $deliveries[0]->recipientScope);
        $this->assertNull($deliveries[0]->recipientUserId);
    }
}
