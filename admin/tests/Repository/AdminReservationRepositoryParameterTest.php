<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Repository;

use DateTimeImmutable;
use OceanViewFlats\Admin\Repository\AdminAuditLogRepository;
use OceanViewFlats\Admin\Repository\AdminReservationRepository;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Domain\Finance\PdoOperationalExpenseRepository;
use OceanViewFlats\Domain\Reservation\ChannelBlock;
use OceanViewFlats\Tests\Support\StrictMysqlPdo;
use PDO;
use PHPUnit\Framework\TestCase;

final class AdminReservationRepositoryParameterTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = AdminDatabaseTestHelper::createDatabaseWithDefaultAdmin();
        $this->assertInstanceOf(StrictMysqlPdo::class, $this->pdo);
    }

    public function testGetOperationalScheduleDoesNotDuplicateNamedParameters(): void
    {
        $repo = new AdminReservationRepository($this->pdo);
        $events = $repo->getOperationalSchedule('all', '2026-10-01', '2026-10-07');
        $this->assertCount(0, $events);
    }

    public function testGetIncompleteRegistryAlertsDoesNotDuplicateNamedParameters(): void
    {
        $repo = new AdminReservationRepository($this->pdo);
        $alerts = $repo->getIncompleteRegistryAlerts('all', 3);
        $this->assertCount(0, $alerts);
    }

    public function testGetActiveStaysCountDoesNotDuplicateNamedParameters(): void
    {
        $repo = new AdminReservationRepository($this->pdo);
        $count = $repo->getActiveStaysCount('all');
        $this->assertSame(0, $count);
    }

    public function testGetUnonboardedChannelBlockAlertsDoesNotDuplicateNamedParameters(): void
    {
        $repo = new AdminReservationRepository($this->pdo);
        $block = new ChannelBlock('1606', '2026-10-05', '2026-10-08', 'airbnb', 'Airbnb hold');
        $alerts = $repo->getUnonboardedChannelBlockAlerts([$block], 'all', new DateTimeImmutable('2026-10-06'));
        $this->assertCount(1, $alerts);
    }

    public function testSearchReservationsDoesNotDuplicateNamedParameters(): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, status, source, external_confirmation_code
            ) VALUES (
                :uid, :property_id, :guest_name, :guest_email, :guest_phone,
                :check_in, :check_out, :total_price, :status, :source, :external_code
            )
        ');
        $stmt->execute([
            ':uid' => 'res_param_1606',
            ':property_id' => '1606',
            ':guest_name' => 'Camila Navarro',
            ':guest_email' => 'camila@example.com',
            ':guest_phone' => '+573001112233',
            ':check_in' => '2026-10-10',
            ':check_out' => '2026-10-14',
            ':total_price' => 1200000,
            ':status' => 'confirmed',
            ':source' => 'direct',
            ':external_code' => 'HM-PARAM-99',
        ]);

        $repo = new AdminReservationRepository($this->pdo);

        $byUid = $repo->searchReservations([
            'search' => 'res_param_1606',
            'property_id' => '1606',
            'status' => 'confirmed',
            'source' => 'direct',
            'page' => 1,
            'per_page' => 10,
        ]);
        $this->assertSame(1, $byUid['total']);
        $this->assertSame('res_param_1606', $byUid['items'][0]['reservation_uid']);

        $byExternalCode = $repo->searchReservations(['search' => 'HM-PARAM-99']);
        $this->assertSame(1, $byExternalCode['total']);
        $this->assertSame('Camila Navarro', $byExternalCode['items'][0]['guest_name']);
    }

    public function testAuditLogSearchDoesNotDuplicateNamedParameters(): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO admin_audit_logs (
                admin_user_id, action, entity_type, entity_id, ip_address, created_at
            ) VALUES (
                :admin_user_id, :action, :entity_type, :entity_id, :ip_address, :created_at
            )
        ');
        $stmt->execute([
            ':admin_user_id' => 1,
            ':action' => 'manual_reservation_created',
            ':entity_type' => 'reservation',
            ':entity_id' => 'res_param_1606',
            ':ip_address' => '198.51.100.42',
            ':created_at' => '2026-10-10 15:00:00',
        ]);

        $repo = new AdminAuditLogRepository($this->pdo);
        $result = $repo->search([
            'search' => 'res_param_1606',
            'action' => 'cat:reservations',
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-31',
            'page' => 1,
            'per_page' => 10,
        ]);

        $this->assertSame(1, $result['total']);
        $this->assertSame('res_param_1606', $result['items'][0]['entity_id']);
    }

    public function testOperationalExpenseSearchDoesNotDuplicateNamedParameters(): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO operational_expenses (
                expense_uid, property_id, category, title, amount, expense_date,
                vendor_name, reference_code, reservation_uid, notes, created_by
            ) VALUES (
                :expense_uid, :property_id, :category, :title, :amount, :expense_date,
                :vendor_name, :reference_code, :reservation_uid, :notes, :created_by
            )
        ');
        $stmt->execute([
            ':expense_uid' => 'exp_param_1',
            ':property_id' => '1606',
            ':category' => 'maintenance',
            ':title' => 'AC Compressor Service',
            ':amount' => 320000,
            ':expense_date' => '2026-10-12',
            ':vendor_name' => 'Clima Caribe SAS',
            ':reference_code' => 'FAC-PARAM-1',
            ':reservation_uid' => 'res_param_1606',
            ':notes' => 'Preventive coil cleaning',
            ':created_by' => 1,
        ]);

        $repo = new PdoOperationalExpenseRepository($this->pdo);
        $expenses = $repo->listForPeriod(
            startDate: '2026-10-01',
            endDate: '2026-11-01',
            propertyId: '1606',
            category: 'maintenance',
            search: 'FAC-PARAM-1'
        );

        $this->assertCount(1, $expenses);
        $this->assertSame('exp_param_1', $expenses[0]->expenseUid);
    }
}
