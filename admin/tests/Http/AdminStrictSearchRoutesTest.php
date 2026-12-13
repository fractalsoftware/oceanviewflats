<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Http;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Http\Response;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Tests\Support\StrictMysqlPdo;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end Admin Console HTTP kernel tests proving all text-search flows
 * (Reservations, Audit Log, Financial Report Operational Expenses + CSV Export)
 * execute cleanly under MySQL native prepared-statement placeholder strictness.
 */
final class AdminStrictSearchRoutesTest extends TestCase
{
    private StrictMysqlPdo $pdo;
    private AdminApp $app;

    /** @var array<string, mixed> */
    private array $adminSession;

    protected function setUp(): void
    {
        $this->pdo = StrictMysqlPdo::sqliteMemory();
        AdminDatabaseTestHelper::initializeSchema($this->pdo);

        $this->seedAdminUsers();
        $this->seedReservations();
        $this->seedOperationalExpenses();
        $this->seedAuditLogs();

        $this->app = AdminApp::createDefault($this->pdo, [
            'financial_report_now' => new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota')),
        ]);

        $this->adminSession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Manuel Admin',
            'admin_user_email' => 'admin@oceanviewflats.com',
            'admin_user_role' => 'admin',
            'csrf_token' => 'strict-search-csrf-token',
        ];
    }

    private function dispatchAdmin(Request $request): Response
    {
        $session = $this->adminSession;

        return $this->app->handle($request, $session);
    }

    private function seedAdminUsers(): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES (:id, :email, :hash, :name, :role, 1)
        ');

        $stmt->execute([
            ':id' => 1,
            ':email' => 'admin@oceanviewflats.com',
            ':hash' => password_hash('secret123', PASSWORD_DEFAULT),
            ':name' => 'Manuel Admin',
            ':role' => 'admin',
        ]);

        $stmt->execute([
            ':id' => 2,
            ':email' => 'sofia.auditor@oceanviewflats.com',
            ':hash' => password_hash('secret123', PASSWORD_DEFAULT),
            ':name' => 'Sofia Auditor',
            ':role' => 'superadmin',
        ]);
    }

    private function seedReservations(): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, status, payment_status, source,
                external_confirmation_code, registry_completed, created_at
            ) VALUES (
                :uid, :property_id, :guest_name, :guest_email, :guest_phone,
                :check_in, :check_out, :total_price, :status, :payment_status, :source,
                :external_confirmation_code, :registry_completed, :created_at
            )
        ');

        $rows = [
            [
                ':uid' => 'res-man-1606a',
                ':property_id' => '1606',
                ':guest_name' => 'Camila Restrepo',
                ':guest_email' => 'camila.restrepo@example.com',
                ':guest_phone' => '+57 300 111 4401',
                ':check_in' => '2026-10-05',
                ':check_out' => '2026-10-09',
                ':total_price' => 2400000.00,
                ':status' => 'confirmed',
                ':payment_status' => 'approved',
                ':source' => 'bank_transfer',
                ':external_confirmation_code' => null,
                ':registry_completed' => 1,
                ':created_at' => '2026-10-01 09:00:00',
            ],
            [
                ':uid' => 'ovf_direct_1606b',
                ':property_id' => '1606',
                ':guest_name' => 'Mateo Silva',
                ':guest_email' => 'mateo.silva@oceanview.test',
                ':guest_phone' => '+57 310 222 5502',
                ':check_in' => '2026-10-12',
                ':check_out' => '2026-10-16',
                ':total_price' => 2800000.00,
                ':status' => 'confirmed',
                ':payment_status' => 'approved',
                ':source' => 'web',
                ':external_confirmation_code' => null,
                ':registry_completed' => 0,
                ':created_at' => '2026-10-02 10:00:00',
            ],
            [
                ':uid' => 'res-abnb-1707c',
                ':property_id' => '1707',
                ':guest_name' => 'Elena Vance',
                ':guest_email' => 'elena.vance@airbnb.test',
                ':guest_phone' => '+1 305 555 0199',
                ':check_in' => '2026-10-20',
                ':check_out' => '2026-10-24',
                ':total_price' => 0.00,
                ':status' => 'confirmed',
                ':payment_status' => 'approved',
                ':source' => 'airbnb',
                ':external_confirmation_code' => 'HM7AIRBNB99',
                ':registry_completed' => 1,
                ':created_at' => '2026-10-03 11:00:00',
            ],
            [
                ':uid' => 'res-man-1606d',
                ':property_id' => '1606',
                ':guest_name' => 'Camila Mendoza',
                ':guest_email' => 'camila.mendoza@example.com',
                ':guest_phone' => '+57 315 333 6604',
                ':check_in' => '2026-10-25',
                ':check_out' => '2026-10-29',
                ':total_price' => 2200000.00,
                ':status' => 'confirmed',
                ':payment_status' => 'approved',
                ':source' => 'bank_transfer',
                ':external_confirmation_code' => null,
                ':registry_completed' => 1,
                ':created_at' => '2026-10-04 12:00:00',
            ],
        ];

        foreach ($rows as $row) {
            $stmt->execute($row);
        }
    }

    private function seedOperationalExpenses(): void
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
            ':expense_uid' => 'exp_strict_1606',
            ':property_id' => '1606',
            ':category' => 'maintenance',
            ':title' => 'Balcony Glass Sealant Repair',
            ':amount' => 450000.00,
            ':expense_date' => '2026-10-08',
            ':vendor_name' => 'Vidrios Caribe SAS',
            ':reference_code' => 'VCS-2026-901',
            ':reservation_uid' => 'res-man-1606a',
            ':notes' => 'Weatherproofing before Camila arrival',
            ':created_by' => 1,
        ]);

        $stmt->execute([
            ':expense_uid' => 'exp_strict_1707',
            ':property_id' => '1707',
            ':category' => 'utilities',
            ':title' => 'October Air-e Power Bill',
            ':amount' => 510000.00,
            ':expense_date' => '2026-10-10',
            ':vendor_name' => 'Air-e Energia',
            ':reference_code' => 'AIRE-1707-10',
            ':reservation_uid' => null,
            ':notes' => 'Monthly electricity settlement',
            ':created_by' => 1,
        ]);
    }

    private function seedAuditLogs(): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO admin_audit_logs (
                id, admin_user_id, action, entity_type, entity_id,
                payload_before, payload_after, ip_address, user_agent, created_at
            ) VALUES (
                :id, :admin_user_id, :action, :entity_type, :entity_id,
                :payload_before, :payload_after, :ip_address, :user_agent, :created_at
            )
        ');

        $stmt->execute([
            ':id' => 501,
            ':admin_user_id' => 1,
            ':action' => 'reservation_manual_create',
            ':entity_type' => 'reservation',
            ':entity_id' => 'res-man-1606a',
            ':payload_before' => null,
            ':payload_after' => (string) json_encode(['guest_name' => 'Camila Restrepo']),
            ':ip_address' => '198.51.100.42',
            ':user_agent' => 'AdminBrowser',
            ':created_at' => '2026-10-01 09:05:00',
        ]);

        $stmt->execute([
            ':id' => 502,
            ':admin_user_id' => 2,
            ':action' => 'operational_expense_created',
            ':entity_type' => 'operational_expense',
            ':entity_id' => 'exp_strict_1606',
            ':payload_before' => null,
            ':payload_after' => (string) json_encode(['title' => 'Balcony Glass Sealant Repair']),
            ':ip_address' => '203.0.113.77',
            ':user_agent' => 'AuditorBrowser',
            ':created_at' => '2026-10-08 14:20:00',
        ]);

        $stmt->execute([
            ':id' => 503,
            ':admin_user_id' => 2,
            ':action' => 'door_code_override',
            ':entity_type' => 'reservation',
            ':entity_id' => 'res-abnb-1707c',
            ':payload_before' => (string) json_encode(['door_code' => '0111111#']),
            ':payload_after' => (string) json_encode(['door_code' => '0222222#']),
            ':ip_address' => '203.0.113.88',
            ':user_agent' => 'AuditorBrowser',
            ':created_at' => '2026-10-15 16:00:00',
        ]);
    }

    public function testReservationsSearchSupportsAllFieldsFiltersPaginationAndEmptyStateUnderStrictMysqlPdo(): void
    {
        $cases = [
            'manual reservation UID' => ['res-man-1606a', 'Camila Restrepo', 'Mateo Silva'],
            'direct reservation UID' => ['ovf_direct_1606b', 'Mateo Silva', 'Camila Restrepo'],
            'external reservation UID' => ['res-abnb-1707c', 'Elena Vance', 'Mateo Silva'],
            'primary guest name' => ['Elena Vance', 'res-abnb-1707c', 'Camila Restrepo'],
            'primary guest email' => ['mateo.silva@oceanview.test', 'ovf_direct_1606b', 'Elena Vance'],
            'primary guest phone' => ['+1 305 555 0199', 'res-abnb-1707c', 'Camila Restrepo'],
            'external confirmation code' => ['HM7AIRBNB99', 'Elena Vance', 'Mateo Silva'],
        ];

        foreach ($cases as $label => [$searchTerm, $expectedPresent, $expectedAbsent]) {
            // Full-page request
            $fullResp = $this->dispatchAdmin(new Request('GET', '/reservations', query: ['search' => $searchTerm]));
            $this->assertSame(200, $fullResp->getStatusCode(), "Full-page reservation search failed for {$label}");
            $this->assertStringContainsString('<!DOCTYPE html>', $fullResp->getBody());
            $this->assertStringContainsString($expectedPresent, $fullResp->getBody(), "Full-page search missing match for {$label}");
            $this->assertStringNotContainsString($expectedAbsent, $fullResp->getBody(), "Full-page search leaked non-match for {$label}");

            // HTMX live filtering request
            $htmxResp = $this->dispatchAdmin(new Request(
                'GET',
                '/reservations',
                query: ['search' => $searchTerm],
                server: ['HTTP_HX_REQUEST' => 'true']
            ));
            $this->assertSame(200, $htmxResp->getStatusCode(), "HTMX reservation search failed for {$label}");
            $this->assertStringNotContainsString('<!DOCTYPE html>', $htmxResp->getBody());
            $this->assertStringContainsString($expectedPresent, $htmxResp->getBody(), "HTMX search missing match for {$label}");
            $this->assertStringNotContainsString($expectedAbsent, $htmxResp->getBody(), "HTMX search leaked non-match for {$label}");
        }

        // Combined search + Property Filter + status + registry_status + source + check-in date range + pagination
        $combinedPage1 = $this->dispatchAdmin(new Request(
            'GET',
            '/reservations',
            query: [
                'search' => 'Camila',
                'property_id' => '1606',
                'status' => 'confirmed',
                'registry_status' => 'completed',
                'source' => 'bank_transfer',
                'check_in_from' => '2026-10-01',
                'check_in_to' => '2026-10-31',
                'sort_by' => 'check_in',
                'sort_dir' => 'asc',
                'page' => '1',
                'per_page' => '1',
            ],
            server: ['HTTP_HX_REQUEST' => 'true']
        ));
        $this->assertSame(200, $combinedPage1->getStatusCode());
        $this->assertStringContainsString('Camila Restrepo', $combinedPage1->getBody());
        $this->assertStringNotContainsString('Camila Mendoza', $combinedPage1->getBody());
        $this->assertStringContainsString('Page 1 of 2', $combinedPage1->getBody());

        $combinedPage2 = $this->dispatchAdmin(new Request(
            'GET',
            '/reservations',
            query: [
                'search' => 'Camila',
                'property_id' => '1606',
                'status' => 'confirmed',
                'registry_status' => 'completed',
                'source' => 'bank_transfer',
                'check_in_from' => '2026-10-01',
                'check_in_to' => '2026-10-31',
                'sort_by' => 'check_in',
                'sort_dir' => 'asc',
                'page' => '2',
                'per_page' => '1',
            ],
            server: ['HTTP_HX_REQUEST' => 'true']
        ));
        $this->assertSame(200, $combinedPage2->getStatusCode());
        $this->assertStringContainsString('Camila Mendoza', $combinedPage2->getBody());
        $this->assertStringNotContainsString('Camila Restrepo', $combinedPage2->getBody());
        $this->assertStringContainsString('Page 2 of 2', $combinedPage2->getBody());

        // Nonexistent Reservation UID renders clean empty state
        $emptyResp = $this->dispatchAdmin(new Request(
            'GET',
            '/reservations',
            query: ['search' => 'res-man-does-not-exist-999']
        ));
        $this->assertSame(200, $emptyResp->getStatusCode());
        $this->assertStringContainsString('No reservations found', $emptyResp->getBody());
    }

    public function testAuditLogSearchSupportsAllFieldsFullPageAndHtmxUnderStrictMysqlPdo(): void
    {
        $cases = [
            'entity ID' => ['res-man-1606a', 'res-man-1606a', 'exp_strict_1606'],
            'IP address' => ['203.0.113.77', 'exp_strict_1606', 'res-man-1606a'],
            'action' => ['door_code_override', 'res-abnb-1707c', 'exp_strict_1606'],
            'admin actor name' => ['Sofia Auditor', 'exp_strict_1606', 'res-man-1606a'],
        ];

        foreach ($cases as $label => [$searchTerm, $expectedPresent, $expectedAbsent]) {
            // Full-page request
            $fullResp = $this->dispatchAdmin(new Request('GET', '/audit-logs', query: ['search' => $searchTerm]));
            $this->assertSame(200, $fullResp->getStatusCode(), "Full-page audit search failed for {$label}");
            $this->assertStringContainsString('<!DOCTYPE html>', $fullResp->getBody());
            $this->assertStringContainsString($expectedPresent, $fullResp->getBody());
            $this->assertStringNotContainsString($expectedAbsent, $fullResp->getBody());

            // HTMX table-container live filtering request
            $htmxResp = $this->dispatchAdmin(new Request(
                'GET',
                '/audit-logs',
                query: ['search' => $searchTerm],
                server: [
                    'HTTP_HX_REQUEST' => 'true',
                    'HTTP_HX_TARGET' => 'audit-table-container',
                ]
            ));
            $this->assertSame(200, $htmxResp->getStatusCode(), "HTMX audit search failed for {$label}");
            $this->assertStringNotContainsString('<!DOCTYPE html>', $htmxResp->getBody());
            $this->assertStringContainsString($expectedPresent, $htmxResp->getBody());
            $this->assertStringNotContainsString($expectedAbsent, $htmxResp->getBody());
        }

        // Verify Audit Log deep links remain unchanged and resolve cleanly
        $auditTableResp = $this->dispatchAdmin(new Request('GET', '/audit-logs'));
        $this->assertSame(200, $auditTableResp->getStatusCode());
        $this->assertStringContainsString('/reservations?search=res-man-1606a', $auditTableResp->getBody());
        $this->assertStringContainsString('/financial-report?tab=expenses&amp;search=exp_strict_1606', $auditTableResp->getBody());

        $drawerResp = $this->dispatchAdmin(new Request(
            'GET',
            '/audit-logs/501',
            server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'drawer-container']
        ));
        $this->assertSame(200, $drawerResp->getStatusCode());
        $this->assertStringContainsString('/reservations?search=res-man-1606a', $drawerResp->getBody());
    }

    public function testFinancialReportOperationalExpenseSearchDeepLinksAndCsvExportUnderStrictMysqlPdo(): void
    {
        $cases = [
            'expense UID' => 'exp_strict_1606',
            'title' => 'Glass Sealant',
            'vendor name' => 'Vidrios Caribe',
            'reference code' => 'VCS-2026-901',
            'reservation UID' => 'res-man-1606a',
            'notes' => 'Weatherproofing',
        ];

        foreach ($cases as $label => $searchTerm) {
            // Full-page request
            $fullResp = $this->dispatchAdmin(new Request(
                'GET',
                '/financial-report',
                query: ['tab' => 'expenses', 'period' => 'this_month', 'search' => $searchTerm]
            ));
            $this->assertSame(200, $fullResp->getStatusCode(), "Full-page expense search failed for {$label}");
            $this->assertStringContainsString('<!DOCTYPE html>', $fullResp->getBody());
            $this->assertStringContainsString('Balcony Glass Sealant Repair', $fullResp->getBody());
            $this->assertStringNotContainsString('October Air-e Power Bill', $fullResp->getBody());

            // HTMX live filtering request
            $htmxResp = $this->dispatchAdmin(new Request(
                'GET',
                '/financial-report',
                query: ['tab' => 'expenses', 'period' => 'this_month', 'search' => $searchTerm],
                server: ['HTTP_HX_REQUEST' => 'true']
            ));
            $this->assertSame(200, $htmxResp->getStatusCode(), "HTMX expense search failed for {$label}");
            $this->assertStringNotContainsString('<!DOCTYPE html>', $htmxResp->getBody());
            $this->assertStringContainsString('Balcony Glass Sealant Repair', $htmxResp->getBody());
            $this->assertStringNotContainsString('October Air-e Power Bill', $htmxResp->getBody());
        }

        // Verify Financial Report deep links remain unchanged across expenses tab, attributed reservations, and unpriced Airbnb banner
        $expensesTabResp = $this->dispatchAdmin(new Request(
            'GET',
            '/financial-report',
            query: ['tab' => 'expenses', 'period' => 'this_month']
        ));
        $this->assertSame(200, $expensesTabResp->getStatusCode());
        $this->assertStringContainsString('/reservations?search=res-man-1606a', $expensesTabResp->getBody());

        $reservationsTabResp = $this->dispatchAdmin(new Request(
            'GET',
            '/financial-report',
            query: ['tab' => 'reservations', 'period' => 'this_month'],
            server: ['HTTP_HX_REQUEST' => 'true']
        ));
        $this->assertSame(200, $reservationsTabResp->getStatusCode());
        $this->assertStringContainsString('/reservations?search=res-man-1606a', $reservationsTabResp->getBody());
        $this->assertStringContainsString('/reservations?search=res-abnb-1707c', $reservationsTabResp->getBody());

        // Verify CSV export with active search query succeeds under StrictMysqlPdo
        $csvResp = $this->dispatchAdmin(new Request(
            'GET',
            '/financial-report/export/expenses.csv',
            query: ['period' => 'this_month', 'search' => 'Vidrios Caribe']
        ));
        $this->assertSame(200, $csvResp->getStatusCode());
        $this->assertStringContainsString('text/csv', (string) $csvResp->getHeader('Content-Type'));
        $this->assertStringContainsString('exp_strict_1606', $csvResp->getBody());
        $this->assertStringContainsString('Balcony Glass Sealant Repair', $csvResp->getBody());
        $this->assertStringNotContainsString('exp_strict_1707', $csvResp->getBody());
        $this->assertStringNotContainsString('October Air-e Power Bill', $csvResp->getBody());
    }

    public function testProductionDatabaseFactoryKeepsEmulatedPreparesDisabled(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/Db/DatabaseFactory.php');
        $this->assertIsString($source);
        $this->assertStringContainsString('PDO::ATTR_EMULATE_PREPARES => false', $source);
    }
}
