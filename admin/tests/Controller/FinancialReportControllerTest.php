<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Controller;

use DateTimeImmutable;
use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Http\Response;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Admin\Tests\Support\ErrorHandlingTestHelper;
use OceanViewFlats\Domain\Finance\ExpenseCategory;
use OceanViewFlats\Domain\Finance\PdoOperationalExpenseRepository;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FinancialReportControllerTest extends TestCase
{
    private PDO $pdo;
    private AdminApp $app;
    private PdoOperationalExpenseRepository $expenseRepo;

    /** @var array<string, mixed> */
    private array $adminSession;

    /** @var array<string, mixed> */
    private array $superadminSession;

    /** @var array<string, mixed> */
    private array $managerSession;

    /** @var array<string, mixed> */
    private array $viewerSession;

    protected function setUp(): void
    {
        $this->pdo = AdminDatabaseTestHelper::createDatabase();
        $this->expenseRepo = new PdoOperationalExpenseRepository($this->pdo);

        $this->pdo->exec("
            INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
            VALUES
                (1, 'admin@oceanviewflats.com', 'hash', 'Manuel Admin', 'admin', 1),
                (2, 'super@oceanviewflats.com', 'hash', 'Super Dave', 'superadmin', 1),
                (3, 'manager@oceanviewflats.com', 'hash', 'Manager Bob', 'manager', 1),
                (4, 'viewer@oceanviewflats.com', 'hash', 'Viewer Charlie', 'viewer', 1);
        ");

        $this->pdo->exec("
            INSERT INTO reservations (reservation_uid, property_id, guest_name, guest_email, guest_phone, check_in, check_out, total_price, status, source)
            VALUES
                ('ovf_1606_stay', '1606', 'Markus Vance', 'markus@example.com', '+573001112233', '2026-10-05', '2026-10-11', 2880000, 'confirmed', 'web'),
                ('ovf_1707_stay', '1707', 'Elena Rostova', 'elena@example.com', '+573004445566', '2026-10-02', '2026-10-08', 3120000, 'confirmed', 'web');
        ");

        $this->app = AdminApp::createDefault($this->pdo, [
            'financial_report_now' => new DateTimeImmutable('2026-10-17 12:00:00', new \DateTimeZone('America/Bogota')),
        ]);

        $this->adminSession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Manuel Admin',
            'admin_user_email' => 'admin@oceanviewflats.com',
            'admin_user_role' => 'admin',
            'csrf_token' => 'valid-csrf-token',
        ];

        $this->superadminSession = [
            'admin_user_id' => 2,
            'admin_user_name' => 'Super Dave',
            'admin_user_email' => 'super@oceanviewflats.com',
            'admin_user_role' => 'superadmin',
            'csrf_token' => 'valid-csrf-token',
        ];

        $this->managerSession = [
            'admin_user_id' => 3,
            'admin_user_name' => 'Manager Bob',
            'admin_user_email' => 'manager@oceanviewflats.com',
            'admin_user_role' => 'manager',
            'csrf_token' => 'valid-csrf-token',
        ];

        $this->viewerSession = [
            'admin_user_id' => 4,
            'admin_user_name' => 'Viewer Charlie',
            'admin_user_email' => 'viewer@oceanviewflats.com',
            'admin_user_role' => 'viewer',
            'csrf_token' => 'valid-csrf-token',
        ];
    }

    public function testUnauthenticatedRequestsRedirectToLogin(): void
    {
        $session = [];
        $response = $this->app->handle(new Request('GET', '/financial-report'), $session);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeader('Location'));

        $htmxSession = [];
        $htmxResponse = $this->app->handle(
            new Request('GET', '/financial-report/expenses/new', server: ['HTTP_HX_REQUEST' => 'true']),
            $htmxSession
        );
        $this->assertSame(401, $htmxResponse->getStatusCode());
        $this->assertSame('/login', $htmxResponse->getHeader('HX-Redirect'));
    }

    public function testNavigationLinkVisibilityAndRbacForAdminAndSuperadmin(): void
    {
        $adminResp = $this->app->handle(new Request('GET', '/financial-report'), $this->adminSession);
        $this->assertSame(200, $adminResp->getStatusCode());
        $adminBody = $adminResp->getBody();
        $this->assertStringContainsString('Financial Report', $adminBody);
        $this->assertStringContainsString('Settlement Currency: COP', $adminBody);
        $this->assertMatchesRegularExpression(
            '/<a href="\/financial-report" aria-current="page" class="[^"]*text-sm font-medium[^"]*bg-indigo-50 text-indigo-700 font-semibold"/',
            $adminBody
        );
        $this->assertMatchesRegularExpression(
            '/<a href="\/financial-report" aria-current="page" class="[^"]*block[^"]*text-base font-medium[^"]*bg-indigo-50 text-indigo-700 font-semibold"/',
            $adminBody
        );

        $superResp = $this->app->handle(new Request('GET', '/financial-report'), $this->superadminSession);
        $this->assertSame(200, $superResp->getStatusCode());
        $this->assertMatchesRegularExpression(
            '/<a href="\/financial-report" aria-current="page" class="[^"]*text-sm font-medium[^"]*bg-indigo-50 text-indigo-700 font-semibold"/',
            $superResp->getBody()
        );
        $this->assertMatchesRegularExpression(
            '/<a href="\/financial-report" aria-current="page" class="[^"]*block[^"]*text-base font-medium[^"]*bg-indigo-50 text-indigo-700 font-semibold"/',
            $superResp->getBody()
        );

        // Manager and Viewer do not see the Financial Report link in layout navigation
        $managerDash = $this->app->handle(new Request('GET', '/rates'), $this->managerSession);
        $this->assertSame(200, $managerDash->getStatusCode());
        $this->assertStringNotContainsString('href="/financial-report"', $managerDash->getBody());

        $viewerDash = $this->app->handle(new Request('GET', '/rates'), $this->viewerSession);
        $this->assertSame(200, $viewerDash->getStatusCode());
        $this->assertStringNotContainsString('href="/financial-report"', $viewerDash->getBody());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function protectedFinancialRoutesProvider(): array
    {
        return [
            'GET /financial-report' => ['GET', '/financial-report'],
            'GET /financial-report/export/expenses.csv' => ['GET', '/financial-report/export/expenses.csv'],
            'GET /financial-report/export/reservations.csv' => ['GET', '/financial-report/export/reservations.csv'],
            'GET /financial-report/expenses/new' => ['GET', '/financial-report/expenses/new'],
            'POST /financial-report/expenses' => ['POST', '/financial-report/expenses'],
            'GET /financial-report/expenses/1/edit' => ['GET', '/financial-report/expenses/1/edit'],
            'POST /financial-report/expenses/1' => ['POST', '/financial-report/expenses/1'],
            'DELETE /financial-report/expenses/1' => ['DELETE', '/financial-report/expenses/1'],
            'POST /financial-report/expenses/1/delete' => ['POST', '/financial-report/expenses/1/delete'],
            'GET /financial-report/parafiscal/2026-Q3/1606/modal' => ['GET', '/financial-report/parafiscal/2026-Q3/1606/modal'],
            'GET /financial-report/parafiscal/2026-Q3/1606/settle' => ['GET', '/financial-report/parafiscal/2026-Q3/1606/settle'],
            'POST /financial-report/parafiscal/2026-Q3/1606/settle' => ['POST', '/financial-report/parafiscal/2026-Q3/1606/settle'],
            'POST /financial-report/parafiscal/2026-Q3/1606/revert' => ['POST', '/financial-report/parafiscal/2026-Q3/1606/revert'],
        ];
    }

    #[DataProvider('protectedFinancialRoutesProvider')]
    public function testManagerAndViewerRolesReceive403OnAllFinancialReportRoutes(string $method, string $uri): void
    {
        $post = $method !== 'GET' ? ['csrf_token' => 'valid-csrf-token'] : [];

        // Full page request for Manager
        $respManager = $this->app->handle(new Request($method, $uri, post: $post), $this->managerSession);
        $this->assertSame(403, $respManager->getStatusCode());
        $this->assertStringContainsString('Access Restricted', $respManager->getBody());

        // Full page request for Viewer
        $respViewer = $this->app->handle(new Request($method, $uri, post: $post), $this->viewerSession);
        $this->assertSame(403, $respViewer->getStatusCode());
        $this->assertStringContainsString('Access Restricted', $respViewer->getBody());

        // HTMX request for Manager
        $respHtmx = $this->app->handle(
            new Request($method, $uri, post: $post, server: ['HTTP_HX_REQUEST' => 'true']),
            $this->managerSession
        );
        $this->assertSame(403, $respHtmx->getStatusCode());
        $this->assertStringContainsString('Access Restricted', $respHtmx->getBody());
        $this->assertStringNotContainsString('<!DOCTYPE html>', $respHtmx->getBody());
    }

    public function testCreateEditDuplicateAndDeleteOperationalExpensesAcrossAllCategoriesAndProperties(): void
    {
        // 1. Create an expense for each of the 8 canonical categories across 1606, 1707, and shared
        $properties = ['1606', '1707', 'shared'];
        $createdIds = [];

        foreach (ExpenseCategory::cases() as $index => $category) {
            $prop = $properties[$index % 3];
            $resUid = $prop === '1606' && $category === ExpenseCategory::CLEANING ? 'ovf_1606_stay' : '';

            $createReq = new Request(
                method: 'POST',
                uri: '/financial-report/expenses',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'property_id' => $prop,
                    'category' => $category->value,
                    'title' => 'Expense for ' . $category->label(),
                    'amount' => (string) ((1 + $index) * 100000),
                    'expense_date' => sprintf('2026-10-%02d', 2 + $index),
                    'vendor_name' => 'Vendor ' . $category->value,
                    'reference_code' => 'REF-' . strtoupper($category->value),
                    'reservation_uid' => $resUid,
                    'notes' => 'Note for ' . $category->value,
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            );

            $createResp = $this->app->handle($createReq, $this->adminSession);
            $this->assertSame(200, $createResp->getStatusCode());
            $this->assertSame('expenseSaved', $createResp->getHeader('HX-Trigger'));
            $this->assertStringContainsString('Expense for ' . htmlspecialchars($category->label(), ENT_QUOTES, 'UTF-8'), $createResp->getBody());
            $this->assertStringContainsString('<div id="modal-container" hx-swap-oob="innerHTML"></div>', $createResp->getBody());
        }

        $allExpenses = $this->expenseRepo->listForPeriod('2026-10-01', '2026-11-01', 'all');
        $this->assertCount(8, $allExpenses);

        foreach ($allExpenses as $exp) {
            $this->assertMatchesRegularExpression('/^exp_[0-9a-f]{16}$/', $exp->expenseUid);
            $createdIds[] = (int) $exp->id;
        }

        // 2. Test Duplicate workflow (?duplicate_from={id})
        $targetExpense = $allExpenses[0];
        $dupReq = new Request(
            method: 'GET',
            uri: '/financial-report/expenses/new',
            query: ['duplicate_from' => (string) $targetExpense->id],
            server: ['HTTP_HX_REQUEST' => 'true']
        );
        $dupResp = $this->app->handle($dupReq, $this->adminSession);
        $this->assertSame(200, $dupResp->getStatusCode());
        $dupBody = $dupResp->getBody();

        $this->assertStringContainsString('Duplicate Operational Expense', $dupBody);
        $this->assertStringContainsString('value="' . htmlspecialchars($targetExpense->title, ENT_QUOTES, 'UTF-8') . '"', $dupBody);
        $this->assertStringContainsString('value="' . (int) $targetExpense->amount . '"', $dupBody);
        $this->assertStringContainsString('value="' . htmlspecialchars((string) $targetExpense->vendorName, ENT_QUOTES, 'UTF-8') . '"', $dupBody);
        $this->assertStringContainsString(htmlspecialchars((string) $targetExpense->notes, ENT_QUOTES, 'UTF-8'), $dupBody);
        // Expense date defaults to today in America/Bogota (2026-10-17) and reference_code is cleared
        $this->assertStringContainsString('name="expense_date"' . "\n" . '                           required' . "\n" . '                           value="2026-10-17"', $dupBody);
        $this->assertStringNotContainsString((string) $targetExpense->referenceCode, $dupBody);

        // 3. Test ?reservation_uid={uid} pre-fill on new expense modal
        $resPrefillReq = new Request(
            method: 'GET',
            uri: '/financial-report/expenses/new',
            query: ['reservation_uid' => 'ovf_1707_stay'],
            server: ['HTTP_HX_REQUEST' => 'true']
        );
        $resPrefillResp = $this->app->handle($resPrefillReq, $this->adminSession);
        $this->assertSame(200, $resPrefillResp->getStatusCode());
        $this->assertStringContainsString('value="ovf_1707_stay"', $resPrefillResp->getBody());
        $this->assertStringContainsString('<option value="1707" selected>', $resPrefillResp->getBody());

        // 4. Test Edit modal and Update across a past date
        $editId = (int) $targetExpense->id;
        $editModalResp = $this->app->handle(
            new Request('GET', "/financial-report/expenses/{$editId}/edit", server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $editModalResp->getStatusCode());
        $this->assertStringContainsString('Edit Operational Expense', $editModalResp->getBody());

        $updateReq = new Request(
            method: 'POST',
            uri: "/financial-report/expenses/{$editId}",
            post: [
                'csrf_token' => 'valid-csrf-token',
                'property_id' => '1707',
                'category' => 'maintenance',
                'title' => 'Retroactive AC Repair 1707',
                'amount' => '450000',
                'expense_date' => '2026-03-15',
                'vendor_name' => 'ClimaCaribe SAS',
                'reference_code' => 'MNT-2026-03',
                'reservation_uid' => '',
                'notes' => 'Updated to past date',
            ],
            server: ['HTTP_HX_REQUEST' => 'true']
        );
        $updateResp = $this->app->handle($updateReq, $this->adminSession);
        $this->assertSame(200, $updateResp->getStatusCode());
        $this->assertStringContainsString('Retroactive AC Repair 1707', $updateResp->getBody());

        $reloaded = $this->expenseRepo->findById($editId);
        $this->assertNotNull($reloaded);
        $this->assertSame('1707', $reloaded->propertyId);
        $this->assertSame(ExpenseCategory::MAINTENANCE, $reloaded->category);
        $this->assertSame('Retroactive AC Repair 1707', $reloaded->title);
        $this->assertSame(450000.0, $reloaded->amount);
        $this->assertSame('2026-03-15', $reloaded->expenseDate);

        // 5. Test Delete via DELETE and POST .../delete
        $deleteResp1 = $this->app->handle(
            new Request(
                method: 'DELETE',
                uri: "/financial-report/expenses/{$editId}",
                server: [
                    'HTTP_HX_REQUEST' => 'true',
                    'HTTP_HX_CSRF_TOKEN' => 'valid-csrf-token',
                ]
            ),
            $this->adminSession
        );
        $this->assertSame(200, $deleteResp1->getStatusCode());
        $this->assertNull($this->expenseRepo->findById($editId));

        $secondDeleteId = (int) $allExpenses[1]->id;
        $deleteResp2 = $this->app->handle(
            new Request(
                method: 'POST',
                uri: "/financial-report/expenses/{$secondDeleteId}/delete",
                post: ['csrf_token' => 'valid-csrf-token'],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $deleteResp2->getStatusCode());
        $this->assertNull($this->expenseRepo->findById($secondDeleteId));
    }

    public function testValidationErrorsReturn422AndPreserve100PercentOfOperatorInput(): void
    {
        // Case 1: 'shared' property with a reservation_uid
        $sharedWithResReq = new Request(
            method: 'POST',
            uri: '/financial-report/expenses',
            post: [
                'csrf_token' => 'valid-csrf-token',
                'property_id' => 'shared',
                'category' => 'cleaning',
                'title' => 'Shared Turnover Attempt',
                'amount' => '185000',
                'expense_date' => '2026-10-12',
                'vendor_name' => 'Marta Ospina',
                'reference_code' => 'CLN-901',
                'reservation_uid' => 'ovf_1606_stay',
                'notes' => 'Preserve this exact note text',
            ],
            server: ['HTTP_HX_REQUEST' => 'true']
        );

        $resp1 = $this->app->handle($sharedWithResReq, $this->adminSession);
        $this->assertSame(422, $resp1->getStatusCode());
        $this->assertSame('#modal-container', $resp1->getHeader('HX-Retarget'));
        $this->assertSame('innerHTML', $resp1->getHeader('HX-Reswap'));
        $body1 = $resp1->getBody();
        $this->assertStringContainsString('Stay-linked expenses cannot be assigned to Shared Portfolio', $body1);
        $this->assertStringContainsString('<option value="shared" selected>', $body1);
        $this->assertStringContainsString('value="Shared Turnover Attempt"', $body1);
        $this->assertStringContainsString('value="185000"', $body1);
        $this->assertStringContainsString('value="2026-10-12"', $body1);
        $this->assertStringContainsString('value="Marta Ospina"', $body1);
        $this->assertStringContainsString('value="CLN-901"', $body1);
        $this->assertStringContainsString('value="ovf_1606_stay"', $body1);
        $this->assertStringContainsString('Preserve this exact note text', $body1);

        // Case 2: Non-existent reservation_uid
        $missingResReq = new Request(
            method: 'POST',
            uri: '/financial-report/expenses',
            post: [
                'csrf_token' => 'valid-csrf-token',
                'property_id' => '1606',
                'category' => 'cleaning',
                'title' => 'Missing Stay Turnover',
                'amount' => '160000',
                'expense_date' => '2026-10-14',
                'vendor_name' => 'Vendor X',
                'reference_code' => 'REF-X',
                'reservation_uid' => 'ovf_nonexistent_999',
                'notes' => 'Notes for missing stay',
            ],
            server: ['HTTP_HX_REQUEST' => 'true']
        );

        $resp2 = $this->app->handle($missingResReq, $this->adminSession);
        $this->assertSame(422, $resp2->getStatusCode());
        $body2 = $resp2->getBody();
        $this->assertStringContainsString('Reservation UID &quot;ovf_nonexistent_999&quot; was not found in the ledger.', $body2);
        $this->assertStringContainsString('value="Missing Stay Turnover"', $body2);
        $this->assertStringContainsString('value="ovf_nonexistent_999"', $body2);
        $this->assertStringContainsString('Notes for missing stay', $body2);

        // Case 3: Property mismatch between expense (1606) and reservation (1707)
        $mismatchReq = new Request(
            method: 'POST',
            uri: '/financial-report/expenses',
            post: [
                'csrf_token' => 'valid-csrf-token',
                'property_id' => '1606',
                'category' => 'maintenance',
                'title' => 'Mismatched Property Expense',
                'amount' => '310000',
                'expense_date' => '2026-10-15',
                'vendor_name' => 'Tech Repair',
                'reference_code' => 'INV-771',
                'reservation_uid' => 'ovf_1707_stay',
                'notes' => 'Mismatched unit note',
            ],
            server: ['HTTP_HX_REQUEST' => 'true']
        );

        $resp3 = $this->app->handle($mismatchReq, $this->adminSession);
        $this->assertSame(422, $resp3->getStatusCode());
        $body3 = $resp3->getBody();
        $this->assertStringContainsString('Reservation &quot;ovf_1707_stay&quot; belongs to Property 1707, not Property 1606.', $body3);
        $this->assertStringContainsString('value="Mismatched Property Expense"', $body3);
        $this->assertStringContainsString('value="310000"', $body3);
        $this->assertStringContainsString('value="Tech Repair"', $body3);
        $this->assertStringContainsString('value="INV-771"', $body3);
        $this->assertStringContainsString('value="ovf_1707_stay"', $body3);
        $this->assertStringContainsString('Mismatched unit note', $body3);
    }

    public function testAuditLogRecordingFilteringAndInspectorDeepLink(): void
    {
        // 1. Create an expense
        $this->app->handle(new Request(
            method: 'POST',
            uri: '/financial-report/expenses',
            post: [
                'csrf_token' => 'valid-csrf-token',
                'property_id' => '1606',
                'category' => 'hoa_admin',
                'title' => 'HOA Oct 2026',
                'amount' => '720000',
                'expense_date' => '2026-10-02',
                'vendor_name' => 'Edificio Salguero Sunset',
                'reference_code' => 'HOA-101',
                'reservation_uid' => '',
                'notes' => 'Initial entry',
            ],
            server: ['HTTP_HX_REQUEST' => 'true', 'REMOTE_ADDR' => '190.10.20.30']
        ), $this->adminSession);

        $expenses = $this->expenseRepo->listForPeriod('2026-10-01', '2026-11-01', 'all');
        $this->assertCount(1, $expenses);
        $expense = $expenses[0];
        $expenseId = (int) $expense->id;
        $expenseUid = $expense->expenseUid;

        // 2. Update the expense
        $this->app->handle(new Request(
            method: 'POST',
            uri: "/financial-report/expenses/{$expenseId}",
            post: [
                'csrf_token' => 'valid-csrf-token',
                'property_id' => '1606',
                'category' => 'hoa_admin',
                'title' => 'HOA Oct 2026 (Updated)',
                'amount' => '740000',
                'expense_date' => '2026-10-02',
                'vendor_name' => 'Edificio Salguero Sunset',
                'reference_code' => 'HOA-101-REV',
                'reservation_uid' => '',
                'notes' => 'Updated entry',
            ],
            server: ['HTTP_HX_REQUEST' => 'true', 'REMOTE_ADDR' => '190.10.20.30']
        ), $this->adminSession);

        // 3. Delete the expense
        $this->app->handle(new Request(
            method: 'POST',
            uri: "/financial-report/expenses/{$expenseId}/delete",
            post: ['csrf_token' => 'valid-csrf-token'],
            server: ['HTTP_HX_REQUEST' => 'true', 'REMOTE_ADDR' => '190.10.20.30']
        ), $this->adminSession);

        // 4. Verify all 3 audit log records exist in admin_audit_logs with accurate before/after diffs
        $stmt = $this->pdo->prepare("
            SELECT id, action, entity_type, entity_id, payload_before, payload_after
            FROM admin_audit_logs
            WHERE entity_type = 'operational_expense' AND entity_id = :uid
            ORDER BY id ASC
        ");
        $stmt->execute(['uid' => $expenseUid]);
        $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertCount(3, $logs);

        // Created log
        $this->assertSame('operational_expense_created', $logs[0]['action']);
        $this->assertNull($logs[0]['payload_before']);
        $afterCreate = json_decode((string) $logs[0]['payload_after'], true);
        $this->assertSame('HOA Oct 2026', $afterCreate['title']);
        $this->assertEquals(720000.0, $afterCreate['amount']);

        // Updated log
        $this->assertSame('operational_expense_updated', $logs[1]['action']);
        $beforeUpdate = json_decode((string) $logs[1]['payload_before'], true);
        $afterUpdate = json_decode((string) $logs[1]['payload_after'], true);
        $this->assertSame('HOA Oct 2026', $beforeUpdate['title']);
        $this->assertSame('HOA Oct 2026 (Updated)', $afterUpdate['title']);
        $this->assertEquals(720000.0, $beforeUpdate['amount']);
        $this->assertEquals(740000.0, $afterUpdate['amount']);

        // Deleted log
        $this->assertSame('operational_expense_deleted', $logs[2]['action']);
        $beforeDelete = json_decode((string) $logs[2]['payload_before'], true);
        $this->assertSame('HOA Oct 2026 (Updated)', $beforeDelete['title']);
        $this->assertNull($logs[2]['payload_after']);

        // 5. Verify /audit-logs filtering by cat:expenses and Inspector Drawer deep link
        $auditListResp = $this->app->handle(
            new Request('GET', '/audit-logs', query: ['action' => 'cat:expenses']),
            $this->adminSession
        );
        $this->assertSame(200, $auditListResp->getStatusCode());
        $auditListBody = $auditListResp->getBody();
        $this->assertStringContainsString('All Operational Expenses', $auditListBody);
        $this->assertStringContainsString('Operational Expense Created', $auditListBody);
        $this->assertStringContainsString($expenseUid, $auditListBody);
        $this->assertStringContainsString('/financial-report?tab=expenses&amp;search=' . urlencode($expenseUid), $auditListBody);

        $logId = (int) $logs[1]['id'];
        $drawerResp = $this->app->handle(
            new Request(
                'GET',
                "/audit-logs/{$logId}",
                server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'drawer-container']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $drawerResp->getStatusCode());
        $this->assertStringContainsString(
            '/financial-report?tab=expenses&amp;search=' . urlencode($expenseUid),
            $drawerResp->getBody()
        );
    }

    public function testAccrualProrationScorecardsUnpricedAirbnbBannerAnd5050SharedAllocationInViews(): void
    {
        // Clear baseline reservations and seed rich October 2026 scenario
        $this->pdo->exec('DELETE FROM reservations');
        $this->pdo->exec('DELETE FROM calendar_blocks');
        $this->pdo->exec('DELETE FROM operational_expenses');

        // 1. Cross-month web stay: Sep 28 -> Oct 03 (5 nights total, 2 nights in Oct = 40% proration)
        // Total: 2,250,000 COP => Oct attributed: 900,000 COP (2 occupied & priced nights)
        // 2. Full-month web stay on 1606: Oct 05 -> Oct 11 (6 nights, 2,880,000 COP)
        // 3. Direct manual stay on 1707 with partial refund: Oct 10 -> Oct 15 (5 nights, total 2,450,000, refunded 200,000 => net 2,250,000)
        // 4. Unpriced ($0 COP) Airbnb stay on 1707: Oct 22 -> Oct 26 (4 occupied nights, 0 priced nights)
        // 5. Settled cancelled reservation on 1707: Oct 17 -> Oct 20 (total 1,500,000, refunded 750,000 => 750,000 Policy Retention, 0 occupied nights)
        // 6. Unpaid cancelled pending hold on 1606: Oct 12 -> Oct 14 (total 1,800,000, payment_status='pending' => excluded!)
        // 7. Confirmed owner_stay on 1707: Oct 28 -> Oct 31 (3 nights deducted from capacity)
        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, refunded_amount, status, payment_status, source
            ) VALUES
                ('ovf_cross_sep_oct', '1606', 'Camila Restrepo', 'camila@example.com', '+573001112233', '2026-09-28', '2026-10-03', 2250000, 0, 'confirmed', 'approved', 'web'),
                ('ovf_oct_1606', '1606', 'Markus Vance', 'markus@example.com', '+573001112234', '2026-10-05', '2026-10-11', 2880000, 0, 'confirmed', 'approved', 'web'),
                ('res-man-1707', '1707', 'Lucia Fernandez', 'lucia@example.com', '+573001112235', '2026-10-10', '2026-10-15', 2450000, 200000, 'confirmed', 'partially_refunded', 'cash'),
                ('res-abnb-zero', '1707', 'Sophie Laurent', 'sophie@guest.oceanviewflats.com', '+336000000', '2026-10-22', '2026-10-26', 0, 0, 'confirmed', 'approved', 'airbnb'),
                ('ovf_cancelled_ret', '1707', 'Carlos Mendoza', 'carlos@example.com', '+573001112236', '2026-10-17', '2026-10-20', 1500000, 750000, 'cancelled', 'partially_refunded', 'web'),
                ('ovf_unpaid_void', '1606', 'Unpaid Void Guest', 'void@example.com', '+573001112237', '2026-10-12', '2026-10-14', 1800000, 0, 'cancelled', 'pending', 'web'),
                ('res-owner-1707', '1707', 'Owner Personal Stay', 'owner@oceanviewflats.com', '+573000000000', '2026-10-28', '2026-10-31', 0, 0, 'confirmed', 'approved', 'owner_stay'),
                ('ovf_oct25_yoy', '1606', 'YoY Guest', 'yoy@example.com', '+573009999999', '2025-10-05', '2025-10-10', 3390000, 0, 'confirmed', 'approved', 'web');
        ");

        // Maintenance block on 1606: Oct 29 -> Oct 31 (2 nights deducted from capacity)
        $this->pdo->exec("
            INSERT INTO calendar_blocks (property_id, start_date, end_date, reason, created_by)
            VALUES ('1606', '2026-10-29', '2026-10-31', 'Deep AC servicing', 1);
        ");

        // Operational expenses in Oct 2026:
        // Direct 1606: 720,000 COP; Direct 1707: 480,000 COP; Shared: 640,000 COP (320,000 per property)
        $this->pdo->exec("
            INSERT INTO operational_expenses (expense_uid, property_id, category, title, amount, expense_date, vendor_name, reference_code, created_by)
            VALUES
                ('exp_direct_1606', '1606', 'hoa_admin', 'HOA 1606 Oct', 720000, '2026-10-02', 'Edificio Salguero', 'ADM-1606', 1),
                ('exp_direct_1707', '1707', 'utilities', 'Utilities 1707 Oct', 480000, '2026-10-06', 'Air-e', 'UTIL-1707', 1),
                ('exp_shared_pool', 'shared', 'supplies', 'Bulk Hotel Linens', 640000, '2026-10-09', 'Makro', 'FAC-99201', 1);
        ");

        // 1. Portfolio View (All Properties, this_month):
        // Active Stay Revenue = 900,000 + 2,880,000 + 2,250,000 = 6,030,000 COP
        // Policy Retention = 750,000 COP (Unpaid void hold contributes 0!)
        // Gross Revenue = 6,780,000 COP
        // Refunded = 200,000 + 750,000 = 950,000 COP
        // Total Expenses = 720,000 + 480,000 + 640,000 = 1,840,000 COP
        // NOI = 6,780,000 - 1,840,000 = 4,940,000 COP
        // Capacity: 62 total calendar nights - 5 deducted (2 maint + 3 owner) = 57 Available Nights
        // Occupied Nights: 2 + 6 + 5 + 4 ($0 Airbnb) = 17 Occupied Nights (17 / 57 = 29.8%)
        // Priced Occupied Nights: 2 + 6 + 5 = 13 Priced Nights (ADR = 6,030,000 / 13 = 463,846 COP)
        $respAll = $this->app->handle(new Request('GET', '/financial-report'), $this->adminSession);
        $this->assertSame(200, $respAll->getStatusCode());
        $bodyAll = $respAll->getBody();

        // Verify hx-push-url="true" on filter form
        $this->assertStringContainsString('hx-push-url="true"', $bodyAll);

        // Verify Row 1 P&L Hero Cards
        $this->assertStringContainsString('Gross Revenue (Realized)', $bodyAll);
        $this->assertStringContainsString('$ 6.780.000 COP', $bodyAll);
        $this->assertStringContainsString('$ 6.030.000', $bodyAll); // Active Stays
        $this->assertStringContainsString('$ 750.000', $bodyAll);   // Policy Retention
        $this->assertStringContainsString('$ 950.000', $bodyAll);   // Refunded
        $this->assertStringContainsString('$ 1.840.000 COP', $bodyAll); // Total Operational Expenses
        $this->assertStringContainsString('Shared Pool (100%)', $bodyAll);
        $this->assertStringContainsString('$ 4.940.000 COP', $bodyAll); // NOI

        // Verify Row 2 Hospitality KPI Cards
        $this->assertStringContainsString('29.8%', $bodyAll);
        $this->assertStringContainsString('17 Occupied / 57 Available Nights (5 Maint/Owner deducted)', $bodyAll);
        $this->assertStringContainsString('Across 13 priced Occupied Nights (excl. retention)', $bodyAll);
        $this->assertStringContainsString('Gross Revenue &divide; 57 Available Nights', $bodyAll);
        $this->assertStringContainsString('4 Active Stays', $bodyAll);
        $this->assertStringContainsString('1 Settled Cancellation ($ 750.000 retained)', $bodyAll);

        // Verify Unpriced ($0 COP) Airbnb Warning Banner & Shortcut
        $this->assertStringContainsString('id="unpriced-airbnb-banner"', $bodyAll);
        $this->assertStringContainsString('1 External Reservation (Airbnb) in this period has a $0 COP host payout', $bodyAll);
        $this->assertStringContainsString('Set Host Payout (res-abnb-zero)', $bodyAll);
        $this->assertStringContainsString('hx-get="/reservations/res-abnb-zero/edit"', $bodyAll);

        // 2. Single Property Filter (property_id = 1606):
        // Direct 1606 Expenses = 720,000; Allocated Shared (50%) = 320,000 (50% of 640,000) => Total = 1,040,000 COP
        // 1606 Gross Revenue = 900,000 + 2,880,000 = 3,780,000 COP => 1606 NOI = 2,740,000 COP
        $resp1606 = $this->app->handle(
            new Request('GET', '/financial-report', query: ['property_id' => '1606'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $resp1606->getStatusCode());
        $body1606 = $resp1606->getBody();

        $this->assertStringContainsString('$ 3.780.000 COP', $body1606);
        $this->assertStringContainsString('$ 1.040.000 COP', $body1606);
        $this->assertStringContainsString('Allocated Shared Expenses (50%)', $body1606);
        $this->assertStringContainsString('$ 320.000', $body1606);
        $this->assertStringContainsString('50% of $ 640.000', $body1606);
        $this->assertStringContainsString('$ 2.740.000 COP', $body1606);

        $resp1606ExpTab = $this->app->handle(
            new Request('GET', '/financial-report', query: ['property_id' => '1606', 'tab' => 'expenses'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $resp1606ExpTab->getStatusCode());
        $body1606ExpTab = $resp1606ExpTab->getBody();
        $this->assertStringContainsString('50% of $ 640.000 COP', $body1606ExpTab);
        $this->assertStringContainsString('Shared (50% Alloc)', $body1606ExpTab);

        // 3. Compare Against YoY (compare = yoy):
        // Oct 2026 Gross Revenue (6,780,000) vs Oct 2025 Gross Revenue (3,390,000) => +100.0% vs YoY (+$ 3.390.000 COP)
        $respYoy = $this->app->handle(
            new Request('GET', '/financial-report', query: ['compare' => 'yoy'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $respYoy->getStatusCode());
        $bodyYoy = $respYoy->getBody();
        $this->assertStringContainsString('+100.0% vs YoY (+$ 3.390.000 COP)', $bodyYoy);

        // 4. Single Booking Source Filter (source = direct_manual):
        // Scopes revenue to Lucia Fernandez (2,250,000 COP, 5 nights) and displays Channel Contribution Notice
        $respManualSource = $this->app->handle(
            new Request('GET', '/financial-report', query: ['source' => 'direct_manual'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $respManualSource->getStatusCode());
        $bodyManualSource = $respManualSource->getBody();
        $this->assertStringContainsString('id="channel-contribution-notice"', $bodyManualSource);
        $this->assertStringContainsString('Channel Contribution View (Direct Manual):', $bodyManualSource);
        $this->assertStringContainsString('Operational Expenses and Net Operating Income are evaluated at the Property/Portfolio (All Sources) level.', $bodyManualSource);
        $this->assertStringContainsString('$ 2.250.000 COP', $bodyManualSource);

        // 5. Tabbed Switching to Attributed Reservations (tab = reservations):
        $respResTab = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'reservations'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $respResTab->getStatusCode());
        $bodyResTab = $respResTab->getBody();
        $this->assertStringContainsString('id="attributed-reservations-ledger-panel"', $bodyResTab);
        $this->assertStringContainsString('ovf_cross_sep_oct', $bodyResTab);
        $this->assertStringContainsString('Camila Restrepo', $bodyResTab);
        $this->assertStringContainsString('2 / 5 nights (40%)', $bodyResTab);
        $this->assertStringContainsString('$ 900.000 COP', $bodyResTab);
        $this->assertStringContainsString('ovf_cancelled_ret', $bodyResTab);
        $this->assertStringContainsString('Cancelled &middot; Policy Retention', $bodyResTab);
        $this->assertStringContainsString('$0 COP &middot; Set Payout', $bodyResTab);
        // Unpaid cancelled hold must not appear in Attributed Reservations
        $this->assertStringNotContainsString('ovf_unpaid_void', $bodyResTab);

        // 6. Verify HTMX Expense Mutation refreshes KPI Scorecards via hx-swap-oob
        $mutateResp = $this->app->handle(new Request(
            method: 'POST',
            uri: '/financial-report/expenses',
            post: [
                'csrf_token' => 'valid-csrf-token',
                'property_id' => '1606',
                'category' => 'maintenance',
                'title' => 'Lock Battery Replacement',
                'amount' => '160000',
                'expense_date' => '2026-10-16',
                'current_property_id' => 'all',
                'current_period' => 'this_month',
            ],
            server: ['HTTP_HX_REQUEST' => 'true']
        ), $this->adminSession);
        $this->assertSame(200, $mutateResp->getStatusCode());
        $mutateBody = $mutateResp->getBody();
        // Total Expenses increased from 1,840,000 to 2,000,000 COP; NOI updated from 4,940,000 to 4,780,000 COP
        $this->assertStringContainsString('id="financial-report-content" class="space-y-6" hx-swap-oob="outerHTML"', $mutateBody);
        $this->assertStringContainsString('$ 2.000.000 COP', $mutateBody);
        $this->assertStringContainsString('$ 4.780.000 COP', $mutateBody);
    }

    public function testMultiPropertyComparisonMatrixDimensionalBreakdownsAndMonthlyPnlTrendTableRendering(): void
    {
        $this->pdo->exec('DELETE FROM reservations');
        $this->pdo->exec('DELETE FROM calendar_blocks');
        $this->pdo->exec('DELETE FROM operational_expenses');

        // Seed reservations across Oct and Nov 2026:
        // - 1606 Direct Online (web): Oct 05 -> Oct 11 (6 nights, 3,000,000 COP)
        // - 1707 Direct Manual (bank_transfer): Oct 10 -> Oct 15 (5 nights, 2,000,000 COP)
        // - 1606 External OTA (airbnb): Oct 20 -> Oct 24 (4 nights, 1,600,000 COP)
        // - 1707 Settled Cancelled Policy Retention (web): Oct 16 -> Oct 19 (3 nights, 1,200,000 total, 800,000 refunded => 400,000 retained)
        // - 1707 Nov Direct Online (web): Nov 05 -> Nov 10 (5 nights, 2,500,000 COP)
        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, refunded_amount, status, payment_status, source
            ) VALUES
                ('ovf_oct_web_1606', '1606', 'Markus Vance', 'markus@example.com', '+573001112233', '2026-10-05', '2026-10-11', 3000000, 0, 'confirmed', 'approved', 'web'),
                ('res-man-oct-1707', '1707', 'Lucia Fernandez', 'lucia@example.com', '+573004445566', '2026-10-10', '2026-10-15', 2000000, 0, 'confirmed', 'approved', 'bank_transfer'),
                ('res-abnb-oct-1606', '1606', 'David Miller', 'david@guest.oceanviewflats.com', '+13055550199', '2026-10-20', '2026-10-24', 1600000, 0, 'confirmed', 'approved', 'airbnb'),
                ('ovf_oct_ret_1707', '1707', 'Carlos Mendoza', 'carlos@example.com', '+573007778899', '2026-10-16', '2026-10-19', 1200000, 800000, 'cancelled', 'partially_refunded', 'web'),
                ('ovf_nov_web_1707', '1707', 'Elena Rostova', 'elena@example.com', '+573009990011', '2026-11-05', '2026-11-10', 2500000, 0, 'confirmed', 'approved', 'web');
        ");

        // Maintenance block on 1606: Oct 29 -> Oct 31 (2 nights deducted)
        $this->pdo->exec("
            INSERT INTO calendar_blocks (property_id, start_date, end_date, reason, created_by)
            VALUES ('1606', '2026-10-29', '2026-10-31', 'AC Maintenance', 1);
        ");

        // Operational Expenses in Oct 2026 with distinct category amounts to verify descending sort:
        // - hoa_admin (1606 direct): 800,000 COP (40.0%)
        // - supplies (shared): 600,000 COP (30.0%) -> allocated 300,000 to 1606 and 300,000 to 1707
        // - utilities (1707 direct): 400,000 COP (20.0%)
        // - cleaning (1606 direct): 200,000 COP (10.0%)
        // Total Oct Expenses = 2,000,000 COP (Direct = 1,400,000, Shared = 600,000)
        // Plus Nov 2026 expense on 1707: 500,000 COP
        $this->pdo->exec("
            INSERT INTO operational_expenses (expense_uid, property_id, category, title, amount, expense_date, vendor_name, reference_code, created_by)
            VALUES
                ('exp_oct_hoa', '1606', 'hoa_admin', 'HOA 1606 Oct', 800000, '2026-10-02', 'Salguero Sunset', 'HOA-10', 1),
                ('exp_oct_sup', 'shared', 'supplies', 'Shared Hotel Linens', 600000, '2026-10-05', 'Makro', 'SUP-10', 1),
                ('exp_oct_utl', '1707', 'utilities', 'Utilities 1707 Oct', 400000, '2026-10-08', 'Air-e', 'UTL-10', 1),
                ('exp_oct_cln', '1606', 'cleaning', 'Turnover Cleaning 1606', 200000, '2026-10-11', 'Marta Ospina', 'CLN-10', 1),
                ('exp_nov_mnt', '1707', 'maintenance', 'Nov Balcony Repair', 500000, '2026-11-12', 'Tecnicos Caribe', 'MNT-11', 1);
        ");

        // 1. Request All Properties (this_month = Oct 2026):
        // Portfolio Total:
        // - Available Nights: 60 / 62 nights (1606: 29 / 31 nights, 1707: 31 / 31 nights)
        // - Occupied Nights: 15n (25.0%) (1606: 10n (34.5%), 1707: 5n (16.1%))
        // - Direct Online (active): $ 3.000.000 COP (1606: $ 3.000.000 COP, 1707: $ 0 COP)
        // - Direct Manual (active): $ 2.000.000 COP (1606: $ 0 COP, 1707: $ 2.000.000 COP)
        // - External OTA — Airbnb (active): $ 1.600.000 COP (1606: $ 1.600.000 COP, 1707: $ 0 COP)
        // - Policy Retention: $ 400.000 COP (1606: $ 0 COP, 1707: $ 400.000 COP)
        // - Gross Revenue: $ 7.000.000 COP (1606: $ 4.600.000 COP, 1707: $ 2.400.000 COP)
        // - Direct Property Operational Expenses (100%): $ 1.400.000 COP (1606: $ 1.000.000 COP, 1707: $ 400.000 COP)
        // - Shared Portfolio Expenses (50/50): $ 600.000 COP (100%) (1606: $ 300.000 COP (50%), 1707: $ 300.000 COP (50%))
        // - Total Operational Expenses: - $ 2.000.000 COP (1606: - $ 1.300.000 COP, 1707: - $ 700.000 COP)
        // - Net Operating Income: $ 5.000.000 COP (71.4%) (1606: $ 3.300.000 COP (71.7%), 1707: $ 1.700.000 COP (70.8%))
        $respAll = $this->app->handle(new Request('GET', '/financial-report'), $this->adminSession);
        $this->assertSame(200, $respAll->getStatusCode());
        $bodyAll = $respAll->getBody();

        // Multi-Property Comparison Matrix is rendered when property_id=all
        $this->assertStringContainsString('id="multi-property-comparison-matrix"', $bodyAll);
        $this->assertStringContainsString('Shared Portfolio Expenses (Allocated 50/50 per Property)', $bodyAll);
        $this->assertStringContainsString('Portfolio Total (All)', $bodyAll);
        $this->assertStringContainsString('60 / 62 nights', $bodyAll);
        $this->assertStringContainsString('29 / 31 nights', $bodyAll);
        $this->assertStringContainsString('31 / 31 nights', $bodyAll);
        $this->assertStringContainsString('15n (25.0%)', $bodyAll);
        $this->assertStringContainsString('10n (34.5%)', $bodyAll);
        $this->assertStringContainsString('5n (16.1%)', $bodyAll);
        $this->assertStringContainsString('$ 600.000 COP (100%)', $bodyAll);
        $this->assertStringContainsString('$ 300.000 COP (50%)', $bodyAll);
        $this->assertStringContainsString('- $ 2.000.000 COP', $bodyAll);
        $this->assertStringContainsString('- $ 1.300.000 COP', $bodyAll);
        $this->assertStringContainsString('- $ 700.000 COP', $bodyAll);
        $this->assertStringContainsString('$ 5.000.000 COP (71.4%)', $bodyAll);
        $this->assertStringContainsString('$ 3.300.000 COP (71.7%)', $bodyAll);
        $this->assertStringContainsString('$ 1.700.000 COP (70.8%)', $bodyAll);

        // Single-month window does NOT render Monthly P&L Trend Table
        $this->assertStringNotContainsString('id="monthly-pnl-trend-table"', $bodyAll);

        // Verify Booking Source breakdown panel (Direct Online = 3,400,000 incl. 400k retention = 48.6%, Direct Manual = 2,000,000 = 28.6%, Airbnb = 1,600,000 = 22.9%)
        $this->assertStringContainsString('id="booking-source-breakdown-panel"', $bodyAll);
        $this->assertStringContainsString('data-booking-source-row="direct_online"', $bodyAll);
        $this->assertStringContainsString('$ 3.400.000 COP (48.6%)', $bodyAll);
        $this->assertStringContainsString('data-booking-source-row="direct_manual"', $bodyAll);
        $this->assertStringContainsString('$ 2.000.000 COP (28.6%)', $bodyAll);
        $this->assertStringContainsString('data-booking-source-row="airbnb"', $bodyAll);
        $this->assertStringContainsString('$ 1.600.000 COP (22.9%)', $bodyAll);

        // Verify Expense Category breakdown panel is sorted descending across the 8 canonical categories:
        // hoa_admin ($800k, 40.0%) -> supplies ($600k, 30.0%) -> utilities ($400k, 20.0%) -> cleaning ($200k, 10.0%) -> remaining 0% categories
        $this->assertStringContainsString('id="expense-category-breakdown-panel"', $bodyAll);
        $this->assertStringContainsString('$ 800.000 COP (40.0%)', $bodyAll);
        $this->assertStringContainsString('$ 600.000 COP (30.0%)', $bodyAll);
        $this->assertStringContainsString('$ 400.000 COP (20.0%)', $bodyAll);
        $this->assertStringContainsString('$ 200.000 COP (10.0%)', $bodyAll);

        $posHoa = strpos($bodyAll, 'data-expense-category-row="hoa_admin"');
        $posSup = strpos($bodyAll, 'data-expense-category-row="supplies"');
        $posUtl = strpos($bodyAll, 'data-expense-category-row="utilities"');
        $posCln = strpos($bodyAll, 'data-expense-category-row="cleaning"');
        $posMnt = strpos($bodyAll, 'data-expense-category-row="maintenance"');
        $this->assertNotFalse($posHoa);
        $this->assertNotFalse($posSup);
        $this->assertNotFalse($posUtl);
        $this->assertNotFalse($posCln);
        $this->assertNotFalse($posMnt);
        $this->assertLessThan($posSup, $posHoa);
        $this->assertLessThan($posUtl, $posSup);
        $this->assertLessThan($posCln, $posUtl);
        $this->assertLessThan($posMnt, $posCln);

        // 2. When Property Filter is 1606 or 1707, Multi-Property Comparison Matrix is NOT rendered
        $resp1606 = $this->app->handle(
            new Request('GET', '/financial-report', query: ['property_id' => '1606'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $resp1606->getStatusCode());
        $this->assertStringNotContainsString('id="multi-property-comparison-matrix"', $resp1606->getBody());

        $resp1707 = $this->app->handle(
            new Request('GET', '/financial-report', query: ['property_id' => '1707'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $resp1707->getStatusCode());
        $this->assertStringNotContainsString('id="multi-property-comparison-matrix"', $resp1707->getBody());

        // 3. Multi-Month Period (this_quarter = Q4 2026) renders the Monthly P&L Trend Table with YYYY-MM rows and inline bars
        $respQuarter = $this->app->handle(
            new Request('GET', '/financial-report', query: ['period' => 'this_quarter'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $respQuarter->getStatusCode());
        $bodyQuarter = $respQuarter->getBody();
        $this->assertStringContainsString('id="monthly-pnl-trend-table"', $bodyQuarter);
        $this->assertStringContainsString('data-trend-month="2026-10"', $bodyQuarter);
        $this->assertStringContainsString('data-trend-month="2026-11"', $bodyQuarter);
        $this->assertStringContainsString('data-trend-month="2026-12"', $bodyQuarter);
        $this->assertStringContainsString('trend-revenue-bar', $bodyQuarter);
        $this->assertStringContainsString('trend-expense-bar', $bodyQuarter);
    }

    public function testFilterAwareUtf8BomCsvExportsAndDynamicHeaderActionsLinks(): void
    {
        $this->pdo->exec('DELETE FROM reservations');
        $this->pdo->exec('DELETE FROM operational_expenses');

        // Seed reservations across properties and sources in Oct 2026
        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, refunded_amount, status, payment_status, source
            ) VALUES
                ('ovf_csv_web_1606', '1606', 'Markus Vance', 'markus@example.com', '+573001112233', '2026-10-05', '2026-10-10', 2500000, 0, 'confirmed', 'approved', 'web'),
                ('res-abnb-csv-1707', '1707', 'Sophie Laurent', 'sophie@guest.oceanviewflats.com', '+33612345678', '2026-10-12', '2026-10-16', 1800000, 0, 'confirmed', 'approved', 'airbnb'),
                ('ovf_csv_sep_1606', '1606', 'September Guest', 'sep@example.com', '+573009998877', '2026-09-10', '2026-09-15', 2000000, 0, 'confirmed', 'approved', 'web');
        ");

        // Seed expenses across 1606, 1707, and shared
        $this->pdo->exec("
            INSERT INTO operational_expenses (expense_uid, property_id, category, title, amount, expense_date, vendor_name, reference_code, reservation_uid, notes, created_by)
            VALUES
                ('exp_csv_1606_cln', '1606', 'cleaning', 'Turnover Cleaning 1606', 180000, '2026-10-10', 'Marta Ospina', 'CLN-1606', 'ovf_csv_web_1606', 'Deep clean', 1),
                ('exp_csv_1707_utl', '1707', 'utilities', 'Energia Air-e 1707', 450000, '2026-10-14', 'Air-e', 'UTL-1707', NULL, 'Monthly bill', 1),
                ('exp_csv_shared_sup', 'shared', 'supplies', 'Shared Coffee & Linens', 600000, '2026-10-15', 'Makro', 'SUP-SHARED', NULL, '50/50 split', 1);
        ");

        // 1. Verify header actions carry dynamic filter query parameters and update via hx-swap-oob on HTMX filter change
        $htmxFilterResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/financial-report',
                query: [
                    'property_id' => '1606',
                    'period' => 'custom',
                    'date_from' => '2026-10-01',
                    'date_to' => '2026-11-01',
                    'source' => 'direct_online',
                    'category' => 'cleaning',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $htmxFilterResp->getStatusCode());
        $htmxBody = $htmxFilterResp->getBody();
        $this->assertStringContainsString('id="financial-report-header-actions" class="flex flex-wrap items-center gap-2.5" hx-swap-oob="outerHTML"', $htmxBody);
        $this->assertStringContainsString('/financial-report/export/reservations.csv?property_id=1606&amp;period=custom&amp;date_from=2026-10-01&amp;date_to=2026-11-01&amp;source=direct_online"', $htmxBody);
        $this->assertStringContainsString('/financial-report/export/expenses.csv?property_id=1606&amp;period=custom&amp;date_from=2026-10-01&amp;date_to=2026-11-01"', $htmxBody);

        // 2. Export Expenses CSV for Property 1606 (includes 100% of 1606 direct + 50% of shared, excludes 1707 direct)
        $expCsvResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/financial-report/export/expenses.csv',
                query: ['property_id' => '1606', 'period' => 'this_month']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $expCsvResp->getStatusCode());
        $this->assertSame('text/csv; charset=UTF-8', $expCsvResp->getHeader('Content-Type'));
        $this->assertStringContainsString('attachment; filename="operational-expenses-1606-2026-10-01-to-2026-11-01.csv"', (string) $expCsvResp->getHeader('Content-Disposition'));

        $expCsvBody = $expCsvResp->getBody();
        // Starts with UTF-8 BOM (\xEF\xBB\xBF)
        $this->assertTrue(str_starts_with($expCsvBody, "\xEF\xBB\xBF"));

        $expCsvLines = array_values(array_filter(explode("\n", trim(substr($expCsvBody, 3)))));
        $this->assertCount(3, $expCsvLines); // Header + 2 rows (exp_csv_shared_sup + exp_csv_1606_cln)
        $headerRow = str_getcsv($expCsvLines[0], ',', '"', '');
        $this->assertSame([
            'expense_uid',
            'expense_date',
            'property_id',
            'category',
            'category_label',
            'title',
            'vendor_name',
            'reference_code',
            'reservation_uid',
            'raw_amount_cop',
            'allocation_factor',
            'allocated_amount_cop',
            'notes',
        ], $headerRow);

        $this->assertStringContainsString('exp_csv_1606_cln', $expCsvBody);
        $this->assertStringContainsString('180000.00,1.00,180000.00', $expCsvBody);
        $this->assertStringContainsString('exp_csv_shared_sup', $expCsvBody);
        $this->assertStringContainsString('600000.00,0.50,300000.00', $expCsvBody);
        $this->assertStringNotContainsString('exp_csv_1707_utl', $expCsvBody);

        // Filter Expenses CSV by category = cleaning -> only exp_csv_1606_cln
        $expCatCsvResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/financial-report/export/expenses.csv',
                query: ['property_id' => 'all', 'period' => 'this_month', 'category' => 'cleaning']
            ),
            $this->superadminSession
        );
        $this->assertSame(200, $expCatCsvResp->getStatusCode());
        $expCatCsvBody = $expCatCsvResp->getBody();
        $this->assertStringContainsString('exp_csv_1606_cln', $expCatCsvBody);
        $this->assertStringNotContainsString('exp_csv_shared_sup', $expCatCsvBody);
        $this->assertStringNotContainsString('exp_csv_1707_utl', $expCatCsvBody);

        // 3. Export Reservations CSV filtered by source = airbnb and period = this_month
        $resCsvResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/financial-report/export/reservations.csv',
                query: ['property_id' => 'all', 'period' => 'this_month', 'source' => 'airbnb']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $resCsvResp->getStatusCode());
        $this->assertSame('text/csv; charset=UTF-8', $resCsvResp->getHeader('Content-Type'));
        $this->assertStringContainsString('attachment; filename="attributed-reservations-all-2026-10-01-to-2026-11-01.csv"', (string) $resCsvResp->getHeader('Content-Disposition'));

        $resCsvBody = $resCsvResp->getBody();
        $this->assertTrue(str_starts_with($resCsvBody, "\xEF\xBB\xBF"));
        $this->assertStringContainsString('res-abnb-csv-1707', $resCsvBody);
        $this->assertStringContainsString('Sophie Laurent', $resCsvBody);
        $this->assertStringContainsString('1800000.00', $resCsvBody);
        $this->assertStringNotContainsString('ovf_csv_web_1606', $resCsvBody);
        $this->assertStringNotContainsString('ovf_csv_sep_1606', $resCsvBody);

        // 4. Switching from custom range back to a non-custom preset clears stale date_from/date_to
        $presetAfterCustomResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/financial-report',
                query: [
                    'property_id' => 'all',
                    'period' => 'this_month',
                    'date_from' => '2026-10-05',
                    'date_to' => '2026-10-10',
                ]
            ),
            $this->adminSession
        );
        $this->assertSame(200, $presetAfterCustomResp->getStatusCode());
        $presetAfterCustomBody = $presetAfterCustomResp->getBody();
        $this->assertMatchesRegularExpression('/name="date_from"\s+value=""/', $presetAfterCustomBody);
        $this->assertMatchesRegularExpression('/name="date_to"\s+value=""/', $presetAfterCustomBody);
        $this->assertStringContainsString('reservationUpdated from:body', $presetAfterCustomBody);

        // 5. Concluded unpriced ($0 COP) Airbnb reservation can be edited via Set Host Payout shortcut
        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, refunded_amount, status, payment_status, source, external_confirmation_code
            ) VALUES (
                'res-abnb-past-unpriced', '1606', 'Past Airbnb Guest', 'airbnb-past@guest.oceanviewflats.com', 'N/A',
                '2025-05-01', '2025-05-05', 0, 0, 'confirmed', 'approved', 'airbnb', 'HMPAST999'
            );
        ");

        $editPastAbnbResp = $this->app->handle(
            new Request('GET', '/reservations/res-abnb-past-unpriced/edit', server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $editPastAbnbResp->getStatusCode());

        $updatePastAbnbResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-abnb-past-unpriced/edit',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'property_id' => '1606',
                    'check_in' => '2025-05-01',
                    'check_out' => '2025-05-05',
                    'total_price' => '1950000',
                    'max_guests' => '4',
                    'guest_name' => 'Past Airbnb Guest',
                    'external_confirmation_code' => 'HMPAST999',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $updatePastAbnbResp->getStatusCode());
        $this->assertSame('reservationUpdated', $updatePastAbnbResp->getHeader('HX-Trigger'));
    }

    public function testFonturParafiscalActivePeriodBreakdownCardsRespectPropertyFilterAndItemizeDeductions(): void
    {
        $this->pdo->exec('DELETE FROM reservations');
        $this->pdo->exec('DELETE FROM calendar_blocks');
        $this->pdo->exec('DELETE FROM operational_expenses');

        // Seed multi-source, straddling, refunded, owner_stay, and cancelled Policy Retention stays in Oct 2026:
        // Property 1606 (RNT #270413, flat surcharge = 80,000 COP):
        // - Direct Online (web): Oct 05 -> Oct 10 (5 nights), 2,580,000 COP -> Deducted: 80,000, Taxable Base: 2,500,000
        // - External OTA (airbnb): Oct 12 -> Oct 15 (3 nights), 1,500,000 COP -> Deducted: 0, Taxable Base: 1,500,000
        // - Owner stay (owner_stay): Oct 20 -> Oct 22 (2 nights), 0 COP -> Excluded
        // => 1606 Commercial Stay Revenue = 4,080,000, Deducted = 80,000, Taxable Base = 4,000,000, Contribution = 10,000 COP
        //
        // Property 1707 (RNT #268781, flat surcharge = 100,000 COP):
        // - Cross-period Direct Manual (bank_transfer): Sep 29 -> Oct 03 (4 nights: 2 in Sep, 2 in Oct = 50% proration)
        //   Total: 2,100,000 COP -> Deduct 100,000 before proration = 2,000,000 eligible contract
        //   In Oct (50%): Commercial Stay Revenue = 1,050,000, Deducted = 50,000, Taxable Base = 1,000,000
        // - Heavily refunded Direct Online (web): Oct 08 -> Oct 10 (2 nights), Total: 800,000, Refunded: 750,000 => Net: 50,000
        //   Deduct 100,000 floored at 0 => Commercial Stay Revenue = 50,000, Deducted = 50,000, Taxable Base = 0
        // - Settled Cancelled Policy Retention (web): Oct 16 -> Oct 19 (3 nights), Total: 1,200,000, Refunded: 700,000 => Retained: 500,000 (Excluded)
        // => 1707 Commercial Stay Revenue = 1,100,000, Deducted = 100,000, Excluded Retention = 500,000, Taxable Base = 1,000,000, Contribution = 2,500 COP
        //
        // Portfolio Total (1606 + 1707):
        // => Commercial Stay Revenue = 5,180,000, Deducted = 180,000, Excluded Retention = 500,000, Taxable Base = 5,000,000, Contribution = 12,500 COP
        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, refunded_amount, status, payment_status, source
            ) VALUES
                ('ovf_pf_1606_web', '1606', 'Markus Vance', 'markus@example.com', '+573001112233', '2026-10-05', '2026-10-10', 2580000, 0, 'confirmed', 'approved', 'web'),
                ('res-abnb-pf-1606', '1606', 'Sophie Laurent', 'sophie@guest.oceanviewflats.com', '+33612345678', '2026-10-12', '2026-10-15', 1500000, 0, 'confirmed', 'approved', 'airbnb'),
                ('res-owner-pf-1606', '1606', 'Owner Personal', 'owner@oceanviewflats.com', '+573000000000', '2026-10-20', '2026-10-22', 0, 0, 'confirmed', 'approved', 'owner_stay'),
                ('res-man-pf-1707-cross', '1707', 'Lucia Fernandez', 'lucia@example.com', '+573004445566', '2026-09-29', '2026-10-03', 2100000, 0, 'confirmed', 'approved', 'bank_transfer'),
                ('ovf_pf_1707_refunded', '1707', 'Refunded Guest', 'refund@example.com', '+573007778899', '2026-10-08', '2026-10-10', 800000, 750000, 'confirmed', 'partially_refunded', 'web'),
                ('ovf_pf_1707_retention', '1707', 'Carlos Mendoza', 'carlos@example.com', '+573009990011', '2026-10-16', '2026-10-19', 1200000, 700000, 'cancelled', 'partially_refunded', 'web');
        ");

        // 1. Portfolio View (property_id = all, tab = legal) renders all 3 cards (1606, 1707, Portfolio Total)
        $respAll = $this->app->handle(new Request('GET', '/financial-report', query: ['property_id' => 'all', 'tab' => 'legal']), $this->adminSession);
        $this->assertSame(200, $respAll->getStatusCode());
        $bodyAll = $respAll->getBody();

        $this->assertStringContainsString('id="fontur-parafiscal-section"', $bodyAll);
        $this->assertStringContainsString('Colombian Legal Contributions &mdash; FONTUR Parafiscal (0.25%)', $bodyAll);
        $this->assertStringContainsString('id="parafiscal-card-1606"', $bodyAll);
        $this->assertStringContainsString('Property 1606 (RNT #270413)', $bodyAll);
        $this->assertStringContainsString('id="parafiscal-card-1707"', $bodyAll);
        $this->assertStringContainsString('Property 1707 (RNT #268781)', $bodyAll);
        $this->assertStringContainsString('id="parafiscal-card-portfolio"', $bodyAll);
        $this->assertStringContainsString('Portfolio Total (1606 + 1707)', $bodyAll);

        // Verify itemized amounts on 1606, 1707, and Portfolio cards
        $this->assertStringContainsString('$ 4.080.000 COP', $bodyAll); // 1606 Commercial Stay Revenue
        $this->assertStringContainsString('- $ 80.000 COP', $bodyAll);  // 1606 Deducted Fees
        $this->assertStringContainsString('$ 4.000.000 COP', $bodyAll); // 1606 Taxable Base
        $this->assertStringContainsString('$ 10.000 COP', $bodyAll);    // 1606 Contribution (0.25%)

        $this->assertStringContainsString('$ 1.100.000 COP', $bodyAll); // 1707 Commercial Stay Revenue
        $this->assertStringContainsString('- $ 100.000 COP', $bodyAll); // 1707 Deducted Fees (50k + 50k)
        $this->assertStringContainsString('$ 500.000 COP (Excluded)', $bodyAll); // 1707 Policy Retention Excluded
        $this->assertStringContainsString('$ 1.000.000 COP', $bodyAll); // 1707 Taxable Base
        $this->assertStringContainsString('$ 2.500 COP', $bodyAll);     // 1707 Contribution (0.25%)

        $this->assertStringContainsString('$ 5.180.000 COP', $bodyAll); // Portfolio Commercial Stay Revenue
        $this->assertStringContainsString('- $ 180.000 COP', $bodyAll); // Portfolio Deducted Fees
        $this->assertStringContainsString('$ 5.000.000 COP', $bodyAll); // Portfolio Taxable Base
        $this->assertStringContainsString('$ 12.500 COP', $bodyAll);    // Portfolio Contribution (0.25%)

        // 2. Single Property Filter: Property 1606 renders ONLY Property 1606 card
        $resp1606 = $this->app->handle(
            new Request('GET', '/financial-report', query: ['property_id' => '1606', 'tab' => 'legal'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $resp1606->getStatusCode());
        $body1606 = $resp1606->getBody();
        $this->assertStringContainsString('id="fontur-parafiscal-section"', $body1606);
        $this->assertStringContainsString('id="parafiscal-card-1606"', $body1606);
        $this->assertStringContainsString('Property 1606 (RNT #270413)', $body1606);
        $this->assertStringNotContainsString('id="parafiscal-card-1707"', $body1606);
        $this->assertStringNotContainsString('id="parafiscal-card-portfolio"', $body1606);

        // 3. Single Property Filter: Property 1707 renders ONLY Property 1707 card
        $resp1707 = $this->app->handle(
            new Request('GET', '/financial-report', query: ['property_id' => '1707', 'tab' => 'legal'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $resp1707->getStatusCode());
        $body1707 = $resp1707->getBody();
        $this->assertStringContainsString('id="fontur-parafiscal-section"', $body1707);
        $this->assertStringContainsString('id="parafiscal-card-1707"', $body1707);
        $this->assertStringContainsString('Property 1707 (RNT #268781)', $body1707);
        $this->assertStringNotContainsString('id="parafiscal-card-1606"', $body1707);
        $this->assertStringNotContainsString('id="parafiscal-card-portfolio"', $body1707);
    }

    public function testFinancialReportRendersNextPaymentBannerAndHistoricalQuarterlyParafiscalSettlementsTableScopedByProperty(): void
    {
        $this->pdo->exec('DELETE FROM reservations');
        $this->pdo->exec('DELETE FROM calendar_blocks');
        $this->pdo->exec('DELETE FROM operational_expenses');
        $this->pdo->exec('DELETE FROM parafiscal_settlements');

        // Reference clock in setUp is 2026-10-17 12:00:00 COT (inside 2026-Q4).
        // Seed reservations across 2026-Q1, 2026-Q3, and 2026-Q4:
        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, refunded_amount, status, payment_status, source
            ) VALUES
                ('ovf_q1_1606', '1606', 'Q1 Guest 1606', 'q1_1606@example.com', '+573001110001', '2026-02-10', '2026-02-15', 4100000, 0, 'confirmed', 'approved', 'web'),
                ('ovf_q3_1707', '1707', 'Q3 Guest 1707', 'q3_1707@example.com', '+573001110002', '2026-08-12', '2026-08-16', 2120000, 0, 'confirmed', 'approved', 'web'),
                ('ovf_q4_1606', '1606', 'Q4 Guest 1606', 'q4_1606@example.com', '+573001110003', '2026-10-05', '2026-10-10', 2600000, 0, 'confirmed', 'approved', 'web');
        ");

        // Seed a linked operational expense and settled parafiscal_settlements row for 2026-Q1 on Property 1606,
        // plus a $0 COP zero declaration (declaración en cero) for 2026-Q1 on Property 1707:
        $this->pdo->exec("
            INSERT INTO operational_expenses (
                id, expense_uid, property_id, category, title, amount, expense_date, vendor_name, reference_code, created_by
            ) VALUES (
                77, 'exp_fontur_q1_1606', '1606', 'taxes_insurance', 'Contribución Parafiscal FONTUR 2026-Q1 (RNT #270413)', 10000.00, '2026-04-20', 'FONTUR', 'FNT-Q1-1606', 1
            );

            INSERT INTO parafiscal_settlements (
                settlement_uid, property_id, rnt_number, period_key, period_start, period_end, due_date,
                status, settled_taxable_base, settled_calculated_amount, settled_amount, payment_date,
                reference_code, operational_expense_id, settled_by, settled_at
            ) VALUES
                ('pfs_q1_1606', '1606', '270413', '2026-Q1', '2026-01-01', '2026-04-01', '2026-04-30',
                 'settled', 4000000.00, 10000.00, 10000.00, '2026-04-20', 'FNT-Q1-1606', 77, 1, '2026-04-20 15:00:00'),
                ('pfs_q1_1707', '1707', '268781', '2026-Q1', '2026-01-01', '2026-04-01', '2026-04-30',
                 'settled', 0.00, 0.00, 0.00, '2026-04-20', 'FNT-Q1-1707-ZERO', NULL, 1, '2026-04-20 15:05:00');
        ");

        // 1. Portfolio view (property_id = all, tab = legal)
        $respAll = $this->app->handle(new Request('GET', '/financial-report', query: ['property_id' => 'all', 'tab' => 'legal']), $this->adminSession);
        $this->assertSame(200, $respAll->getStatusCode());
        $bodyAll = $respAll->getBody();

        // Next Payment & Pending Declarations Banner
        $this->assertStringContainsString('id="parafiscal-next-payment-banner"', $bodyAll);
        $this->assertStringContainsString('Current In-Progress Quarter (2026-Q4):', $bodyAll);
        $this->assertStringContainsString('2027-02-01', $bodyAll); // 20th Colombian business day of Jan/Feb 2027 for 2026-Q4
        $this->assertStringContainsString('id="parafiscal-pending-declarations-callouts"', $bodyAll);
        $this->assertStringContainsString('data-pending-parafiscal-callout="2026-Q3_1707"', $bodyAll);
        $this->assertStringContainsString('data-pending-parafiscal-callout="2026-Q2_1606"', $bodyAll);

        // Historical Quarterly Parafiscal Settlements Table
        $this->assertStringContainsString('id="parafiscal-settlements-table"', $bodyAll);
        $this->assertStringContainsString('Historical Quarterly Parafiscal Settlements', $bodyAll);
        $this->assertStringContainsString('data-parafiscal-row="2026-Q4_1606"', $bodyAll);
        $this->assertStringContainsString('data-parafiscal-row="2026-Q4_1707"', $bodyAll);
        $this->assertStringContainsString('data-parafiscal-row="2026-Q3_1606"', $bodyAll);
        $this->assertStringContainsString('data-parafiscal-row="2026-Q3_1707"', $bodyAll);
        $this->assertStringContainsString('data-parafiscal-row="2026-Q2_1606"', $bodyAll);
        $this->assertStringContainsString('data-parafiscal-row="2026-Q1_1606"', $bodyAll);
        $this->assertStringContainsString('data-parafiscal-row="2026-Q1_1707"', $bodyAll);

        // Status badges & settled details
        $this->assertStringContainsString('In Progress', $bodyAll);
        $this->assertStringContainsString('Pending', $bodyAll);
        $this->assertStringContainsString('Overdue', $bodyAll);
        $this->assertStringContainsString('Settled', $bodyAll);
        $this->assertStringContainsString('FNT-Q1-1606', $bodyAll);
        $this->assertStringContainsString('Synced (exp_fontur_q1_1606)', $bodyAll);
        $this->assertStringContainsString('Declaraci&oacute;n en Cero', $bodyAll);
        $this->assertStringContainsString('$0 Declaration (No Expense)', $bodyAll);

        // 2. Scoped to Property 1606: only 1606 rows rendered
        $resp1606 = $this->app->handle(
            new Request('GET', '/financial-report', query: ['property_id' => '1606', 'tab' => 'legal'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $resp1606->getStatusCode());
        $body1606 = $resp1606->getBody();
        $this->assertStringContainsString('data-parafiscal-row="2026-Q4_1606"', $body1606);
        $this->assertStringContainsString('data-parafiscal-row="2026-Q1_1606"', $body1606);
        $this->assertStringNotContainsString('data-parafiscal-row="2026-Q4_1707"', $body1606);
        $this->assertStringNotContainsString('data-parafiscal-row="2026-Q1_1707"', $body1606);
    }

    public function testParafiscalSettlementModalConfirmEditZeroDeclarationRevertBidirectionalExpenseSyncVarianceAndAlertClearing(): void
    {
        $this->pdo->exec('DELETE FROM reservations');
        $this->pdo->exec('DELETE FROM calendar_blocks');
        $this->pdo->exec('DELETE FROM operational_expenses');
        $this->pdo->exec('DELETE FROM parafiscal_settlements');
        $this->pdo->exec('DELETE FROM admin_audit_logs');

        // Seed commercial reservations:
        // - 2026-Q3 on Property 1606 (RNT #270413, flat surcharge 80,000 COP):
        //   2026-08-10 -> 2026-08-15 (5 nights), total 4,080,000 COP => Taxable Base = 4,000,000 COP, Calculated = 10,000 COP
        // - 2026-Q3 on Property 1707 (RNT #268781): 0 reservations => Taxable Base = 0 COP, Calculated = 0 COP (declaración en cero)
        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, refunded_amount, status, payment_status, source
            ) VALUES (
                'ovf_q3_1606_settle', '1606', 'Q3 Guest 1606', 'q3_1606@example.com', '+573001110001',
                '2026-08-10', '2026-08-15', 4080000, 0, 'confirmed', 'approved', 'web'
            );
        ");

        $pfsRepo = new \OceanViewFlats\Domain\Finance\PdoParafiscalSettlementRepository($this->pdo);

        // 0. Verify Financial Report Legal Contributions tab renders "Mark as Paid" triggers with explicit hx-swap="innerHTML" targeting #modal-container (Lesson #8)
        $reportInitResp = $this->app->handle(new Request('GET', '/financial-report', query: ['tab' => 'legal']), $this->adminSession);
        $this->assertSame(200, $reportInitResp->getStatusCode());
        $reportInitBody = $reportInitResp->getBody();
        $this->assertStringContainsString('hx-get="/financial-report/parafiscal/2026-Q3/1606/modal', $reportInitBody);
        $this->assertStringContainsString('hx-target="#modal-container"', $reportInitBody);
        $this->assertStringContainsString('hx-swap="innerHTML"', $reportInitBody);

        // Also verify Dashboard Hub currently surfaces pending Parafiscal alerts for 2026-Q3_1606 and 2026-Q3_1707
        $dashBeforeResp = $this->app->handle(new Request('GET', '/'), $this->adminSession);
        $this->assertSame(200, $dashBeforeResp->getStatusCode());
        $this->assertStringContainsString('parafiscal_2026-Q3_1606', $dashBeforeResp->getBody());
        $this->assertStringContainsString('parafiscal_2026-Q3_1707', $dashBeforeResp->getBody());

        // 1. Open HTMX Settlement Modal for 2026-Q3 on Property 1606:
        //    Pre-filled with calculated 0.25% contribution (10000), today's date (2026-10-17), and safe min="0" step="any" (Lesson #14)
        $modalResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/financial-report/parafiscal/2026-Q3/1606/modal',
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $modalResp->getStatusCode());
        $modalBody = $modalResp->getBody();
        $this->assertStringContainsString('id="parafiscal-modal"', $modalBody);
        $this->assertStringContainsString('Settle FONTUR Parafiscal Contribution — 2026-Q3 (Property 1606 · RNT #270413)', $modalBody);
        $this->assertStringContainsString('$ 4.000.000 COP', $modalBody);
        $this->assertStringContainsString('$ 10.000 COP', $modalBody);
        $this->assertStringContainsString('name="settled_amount"', $modalBody);
        $this->assertStringContainsString('min="0"', $modalBody);
        $this->assertStringContainsString('step="any"', $modalBody);
        $this->assertStringContainsString('value="10000"', $modalBody);
        $this->assertStringContainsString('value="2026-10-17"', $modalBody);

        // 2. Test CSRF rejection on POST settle & revert
        $csrfFailResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/parafiscal/2026-Q3/1606/settle',
                post: ['csrf_token' => 'wrong-token', 'settled_amount' => '10000', 'payment_date' => '2026-10-17'],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(403, $csrfFailResp->getStatusCode());

        // 3. Test Validation Failure (HTTP 422 with HX-Retarget: #modal-container and HX-Reswap: innerHTML per Lesson #5)
        $invalidResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/parafiscal/2026-Q3/1606/settle',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'settled_amount' => '-500',
                    'payment_date' => 'invalid-date',
                    'reference_code' => 'FNT-ERR-1606',
                    'notes' => 'Keep these notes on error',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(422, $invalidResp->getStatusCode());
        $this->assertSame('#modal-container', $invalidResp->getHeader('HX-Retarget'));
        $this->assertSame('innerHTML', $invalidResp->getHeader('HX-Reswap'));
        $invalidBody = $invalidResp->getBody();
        $this->assertStringContainsString('Settled amount must be a number greater than or equal to 0 COP.', $invalidBody);
        $this->assertStringContainsString('Payment / filing date must be a valid date in YYYY-MM-DD format.', $invalidBody);
        $this->assertStringContainsString('value="FNT-ERR-1606"', $invalidBody);
        $this->assertStringContainsString('Keep these notes on error', $invalidBody);

        // 4. Confirm Settlement for 2026-Q3 on Property 1606 with settled_amount >= 1 COP (10,000 COP):
        //    Creates a 1-to-1 taxes_insurance OperationalExpense with vendor_name='FONTUR', expense_date='2026-10-17',
        //    and title='Contribución Parafiscal FONTUR 2026-Q3 (RNT #270413)'
        $settle1606Resp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/parafiscal/2026-Q3/1606/settle',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'settled_amount' => '10000',
                    'payment_date' => '2026-10-17',
                    'reference_code' => 'FNT-2026Q3-1606',
                    'notes' => 'Paid online PSE',
                    'current_tab' => 'legal',
                ],
                server: ['HTTP_HX_REQUEST' => 'true', 'REMOTE_ADDR' => '190.10.20.40']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $settle1606Resp->getStatusCode());
        $this->assertSame('parafiscalSettled', $settle1606Resp->getHeader('HX-Trigger'));
        $settle1606Body = $settle1606Resp->getBody();
        $this->assertStringContainsString('<div id="modal-container" hx-swap-oob="innerHTML"></div>', $settle1606Body);
        $this->assertStringContainsString('FNT-2026Q3-1606', $settle1606Body);

        $savedPfs1606 = $pfsRepo->findByPropertyAndPeriod('1606', '2026-Q3');
        $this->assertNotNull($savedPfs1606);
        $this->assertSame('settled', $savedPfs1606->status);
        $this->assertSame(4000000.0, $savedPfs1606->settledTaxableBase);
        $this->assertSame(10000.0, $savedPfs1606->settledCalculatedAmount);
        $this->assertSame(10000.0, $savedPfs1606->settledAmount);
        $this->assertSame('2026-10-17', $savedPfs1606->paymentDate);
        $this->assertSame('FNT-2026Q3-1606', $savedPfs1606->referenceCode);
        $this->assertSame('Paid online PSE', $savedPfs1606->notes);
        $this->assertNotNull($savedPfs1606->operationalExpenseId);

        $linkedExp1606 = $this->expenseRepo->findById($savedPfs1606->operationalExpenseId);
        $this->assertNotNull($linkedExp1606);
        $this->assertSame('1606', $linkedExp1606->propertyId);
        $this->assertSame(ExpenseCategory::TAXES_INSURANCE, $linkedExp1606->category);
        $this->assertSame('Contribución Parafiscal FONTUR 2026-Q3 (RNT #270413)', $linkedExp1606->title);
        $this->assertSame(10000.0, $linkedExp1606->amount);
        $this->assertSame('2026-10-17', $linkedExp1606->expenseDate);
        $this->assertSame('FONTUR', $linkedExp1606->vendorName);
        $this->assertSame('FNT-2026Q3-1606', $linkedExp1606->referenceCode);
        $this->assertSame('Paid online PSE', $linkedExp1606->notes);

        // Verify Dashboard Hub alert for parafiscal_2026-Q3_1606 is automatically cleared upon settlement!
        $dashAfter1606Resp = $this->app->handle(new Request('GET', '/'), $this->adminSession);
        $this->assertStringNotContainsString('parafiscal_2026-Q3_1606', $dashAfter1606Resp->getBody());
        $this->assertStringContainsString('parafiscal_2026-Q3_1707', $dashAfter1606Resp->getBody());

        // 5. Confirm $0 COP Zero Declaration (declaración en cero) for 2026-Q3 on Property 1707:
        //    Marks settlement as settled WITHOUT inserting a $0 row into operational_expenses
        $settle1707ZeroResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/parafiscal/2026-Q3/1707/settle',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'settled_amount' => '0',
                    'payment_date' => '2026-10-17',
                    'reference_code' => 'FNT-2026Q3-1707-ZERO',
                    'notes' => 'Declaración en cero Q3',
                    'current_tab' => 'legal',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->superadminSession
        );
        $this->assertSame(200, $settle1707ZeroResp->getStatusCode());
        $this->assertStringContainsString('Declaraci&oacute;n en Cero', $settle1707ZeroResp->getBody());
        $this->assertStringContainsString('$0 Declaration (No Expense)', $settle1707ZeroResp->getBody());

        $savedPfs1707 = $pfsRepo->findByPropertyAndPeriod('1707', '2026-Q3');
        $this->assertNotNull($savedPfs1707);
        $this->assertSame('settled', $savedPfs1707->status);
        $this->assertSame(0.0, $savedPfs1707->settledAmount);
        $this->assertNull($savedPfs1707->operationalExpenseId);
        // Only 1 operational expense exists (the 10,000 COP one for 1606)
        $this->assertCount(1, $this->expenseRepo->listForPeriod('2026-01-01', '2027-01-01', 'all'));

        // Verify Dashboard Hub alert for parafiscal_2026-Q3_1707 is also cleared
        $dashAfter1707Resp = $this->app->handle(new Request('GET', '/'), $this->adminSession);
        $this->assertStringNotContainsString('parafiscal_2026-Q3_1707', $dashAfter1707Resp->getBody());

        // 6. Edit settled ParafiscalSettlement on 1606 (adjusting settled_amount to 10,500 COP for late interest):
        //    Updates linked OperationalExpense in place without creating duplicates
        $editModal1606Resp = $this->app->handle(
            new Request('GET', '/financial-report/parafiscal/2026-Q3/1606/modal', server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $editModal1606Resp->getStatusCode());
        $this->assertStringContainsString('Edit FONTUR Parafiscal Settlement — 2026-Q3 (Property 1606 · RNT #270413)', $editModal1606Resp->getBody());
        $this->assertStringContainsString('Revert to Pending', $editModal1606Resp->getBody());

        $update1606Resp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/parafiscal/2026-Q3/1606/settle',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'settled_amount' => '10500',
                    'payment_date' => '2026-10-18',
                    'reference_code' => 'FNT-2026Q3-1606-REV',
                    'notes' => 'Adjusted +500 COP rounding',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $update1606Resp->getStatusCode());

        $allExpensesAfterEdit = $this->expenseRepo->listForPeriod('2026-01-01', '2027-01-01', 'all');
        $this->assertCount(1, $allExpensesAfterEdit);
        $this->assertSame($linkedExp1606->id, $allExpensesAfterEdit[0]->id);
        $this->assertSame(10500.0, $allExpensesAfterEdit[0]->amount);
        $this->assertSame('2026-10-18', $allExpensesAfterEdit[0]->expenseDate);
        $this->assertSame('FNT-2026Q3-1606-REV', $allExpensesAfterEdit[0]->referenceCode);
        $this->assertSame('Adjusted +500 COP rounding', $allExpensesAfterEdit[0]->notes);

        // 7. Edit 1606 settlement down to 0 COP (crossing from >= 1 COP to 0 COP deletes the linked expense)
        $zeroOut1606Resp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/parafiscal/2026-Q3/1606/settle',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'settled_amount' => '0',
                    'payment_date' => '2026-10-18',
                    'reference_code' => 'FNT-2026Q3-1606-ZERO',
                    'notes' => 'Zeroed for test',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $zeroOut1606Resp->getStatusCode());
        $this->assertCount(0, $this->expenseRepo->listForPeriod('2026-01-01', '2027-01-01', 'all'));
        $zeroedPfs1606 = $pfsRepo->findByPropertyAndPeriod('1606', '2026-Q3');
        $this->assertNotNull($zeroedPfs1606);
        $this->assertNull($zeroedPfs1606->operationalExpenseId);
        $this->assertSame(0.0, $zeroedPfs1606->settledAmount);

        // Edit 1606 settlement back from 0 COP to 10,000 COP (crossing from 0 COP to >= 1 COP creates a new linked expense)
        $restore1606Resp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/parafiscal/2026-Q3/1606/settle',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'settled_amount' => '10000',
                    'payment_date' => '2026-10-18',
                    'reference_code' => 'FNT-2026Q3-1606-RESTORED',
                    'notes' => 'Restored to 10000 COP',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $restore1606Resp->getStatusCode());
        $restoredPfs1606 = $pfsRepo->findByPropertyAndPeriod('1606', '2026-Q3');
        $this->assertNotNull($restoredPfs1606);
        $this->assertNotNull($restoredPfs1606->operationalExpenseId);
        $restoredExpenseId = $restoredPfs1606->operationalExpenseId;

        // 8. Two-Way Sync from Operational Expenses Ledger:
        // 8a. Editing the FONTUR-linked OperationalExpense via POST /financial-report/expenses/{id}
        //     updates the linked ParafiscalSettlement's settled_amount, payment_date, reference_code, and notes in lockstep
        $editFromExpenseLedgerResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: "/financial-report/expenses/{$restoredExpenseId}",
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'property_id' => '1606',
                    'category' => 'taxes_insurance',
                    'title' => 'Contribución Parafiscal FONTUR 2026-Q3 (RNT #270413)',
                    'amount' => '11200',
                    'expense_date' => '2026-10-19',
                    'vendor_name' => 'FONTUR',
                    'reference_code' => 'FNT-SYNC-FROM-EXP',
                    'reservation_uid' => '',
                    'notes' => 'Edited from Expense Ledger',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $editFromExpenseLedgerResp->getStatusCode());

        $syncedPfs1606 = $pfsRepo->findByPropertyAndPeriod('1606', '2026-Q3');
        $this->assertNotNull($syncedPfs1606);
        $this->assertSame('settled', $syncedPfs1606->status);
        $this->assertSame(11200.0, $syncedPfs1606->settledAmount);
        $this->assertSame('2026-10-19', $syncedPfs1606->paymentDate);
        $this->assertSame('FNT-SYNC-FROM-EXP', $syncedPfs1606->referenceCode);
        $this->assertSame('Edited from Expense Ledger', $syncedPfs1606->notes);

        // 8a-ii. Attempting to mutate property_id or category on a FONTUR-linked OperationalExpense
        //        is rejected with HTTP 422 validation errors and preserves the linked settlement's propertyId & taxes_insurance category
        $invalidLinkedEditResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: "/financial-report/expenses/{$restoredExpenseId}",
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'property_id' => 'shared',
                    'category' => 'cleaning',
                    'title' => 'Contribución Parafiscal FONTUR 2026-Q3 (RNT #270413)',
                    'amount' => '11200',
                    'expense_date' => '2026-10-19',
                    'vendor_name' => 'FONTUR',
                    'reference_code' => 'FNT-SYNC-FROM-EXP',
                    'reservation_uid' => '',
                    'notes' => 'Attempted invalid property/category change',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(422, $invalidLinkedEditResp->getStatusCode());
        $this->assertSame('#modal-container', $invalidLinkedEditResp->getHeader('HX-Retarget'));
        $this->assertSame('innerHTML', $invalidLinkedEditResp->getHeader('HX-Reswap'));
        $invalidLinkedEditBody = $invalidLinkedEditResp->getBody();
        $this->assertStringContainsString('FONTUR-linked operational expense must remain assigned to Property 1606 (2026-Q3).', $invalidLinkedEditBody);
        $this->assertStringContainsString('FONTUR-linked operational expense must retain the &quot;Taxes, Insurance &amp; Statutory&quot; (taxes_insurance) category.', $invalidLinkedEditBody);

        $stillIntactExp = $this->expenseRepo->findById($restoredExpenseId);
        $this->assertNotNull($stillIntactExp);
        $this->assertSame('1606', $stillIntactExp->propertyId);
        $this->assertSame(ExpenseCategory::TAXES_INSURANCE, $stillIntactExp->category);

        // 8b. Retroactive change to Reservations in an already-settled quarter (2026-Q3 on 1606):
        //     Add a new commercial reservation in 2026-Q3 on 1606:
        //     Settled snapshot (settledCalculatedAmount = 10,000, settledAmount = 11,200) and linked expense remain untouched,
        //     while the ledger row displays "Recalculated Variance (Snapshot: $ 10.000)"
        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, refunded_amount, status, payment_status, source
            ) VALUES (
                'ovf_q3_1606_retro', '1606', 'Retroactive Q3 Guest', 'retro@example.com', '+573001119999',
                '2026-09-05', '2026-09-10', 2100000, 0, 'confirmed', 'approved', 'web'
            );
        ");

        $varianceReportResp = $this->app->handle(new Request('GET', '/financial-report', query: ['tab' => 'legal']), $this->adminSession);
        $this->assertSame(200, $varianceReportResp->getStatusCode());
        $varianceBody = $varianceReportResp->getBody();
        // Live calculated contribution is now (4,000,000 + 2,000,000) * 0.0025 = 15,000 COP vs snapshot 10,000 COP
        $this->assertStringContainsString('data-parafiscal-variance="true"', $varianceBody);
        $this->assertStringContainsString('Recalculated Variance (Snapshot: $ 10.000)', $varianceBody);
        // Settled amount and linked expense remain untouched at 11,200 COP
        $unchangedExp = $this->expenseRepo->findById($restoredExpenseId);
        $this->assertNotNull($unchangedExp);
        $this->assertSame(11200.0, $unchangedExp->amount);

        // 8c. Deleting the FONTUR-linked OperationalExpense from the Operational Expenses Ledger
        //     automatically reverts the ParafiscalSettlement back to pending (operational_expense_id = null)
        $deleteFromExpenseLedgerResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: "/financial-report/expenses/{$restoredExpenseId}/delete",
                post: ['csrf_token' => 'valid-csrf-token'],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $deleteFromExpenseLedgerResp->getStatusCode());
        $this->assertNull($this->expenseRepo->findById($restoredExpenseId));

        $revertedViaExpDelete = $pfsRepo->findByPropertyAndPeriod('1606', '2026-Q3');
        $this->assertNotNull($revertedViaExpDelete);
        $this->assertSame('pending', $revertedViaExpDelete->status);
        $this->assertNull($revertedViaExpDelete->operationalExpenseId);
        $this->assertNull($revertedViaExpDelete->settledAmount);
        $this->assertNull($revertedViaExpDelete->paymentDate);

        // 9. Settle 2026-Q3 on 1606 again (15,000 COP), then click "Revert" via POST /financial-report/parafiscal/2026-Q3/1606/revert:
        //    Deletes linked OperationalExpense and restores ParafiscalSettlement to pending
        $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/parafiscal/2026-Q3/1606/settle',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'settled_amount' => '15000',
                    'payment_date' => '2026-10-17',
                    'reference_code' => 'FNT-BEFORE-REVERT',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $beforeRevertPfs = $pfsRepo->findByPropertyAndPeriod('1606', '2026-Q3');
        $this->assertNotNull($beforeRevertPfs);
        $this->assertSame('settled', $beforeRevertPfs->status);
        $expIdToRevert = $beforeRevertPfs->operationalExpenseId;
        $this->assertNotNull($expIdToRevert);
        $this->assertNotNull($this->expenseRepo->findById($expIdToRevert));

        $revertEndpointResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/parafiscal/2026-Q3/1606/revert',
                post: ['csrf_token' => 'valid-csrf-token'],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $revertEndpointResp->getStatusCode());
        $this->assertSame('parafiscalReverted', $revertEndpointResp->getHeader('HX-Trigger'));
        $this->assertNull($this->expenseRepo->findById($expIdToRevert));

        $afterRevertPfs = $pfsRepo->findByPropertyAndPeriod('1606', '2026-Q3');
        $this->assertNotNull($afterRevertPfs);
        $this->assertSame('pending', $afterRevertPfs->status);
        $this->assertNull($afterRevertPfs->operationalExpenseId);

        // 10. Verify Audit Log entries (parafiscal_settled, parafiscal_updated, parafiscal_reverted) in admin_audit_logs
        $stmt = $this->pdo->prepare("
            SELECT id, action, entity_type, entity_id, payload_before, payload_after, admin_user_id
            FROM admin_audit_logs
            WHERE entity_type = 'parafiscal_settlement'
            ORDER BY id ASC
        ");
        $stmt->execute();
        $pfsAuditLogs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $recordedActions = array_column($pfsAuditLogs, 'action');
        $this->assertContains('parafiscal_settled', $recordedActions);
        $this->assertContains('parafiscal_updated', $recordedActions);
        $this->assertContains('parafiscal_reverted', $recordedActions);

        // Verify Audit Logs view deep-links parafiscal_settlement entities to /financial-report?tab=legal#fontur-parafiscal-section
        $auditResp = $this->app->handle(
            new Request('GET', '/audit-logs', query: ['action' => 'cat:expenses']),
            $this->adminSession
        );
        $this->assertSame(200, $auditResp->getStatusCode());
        $this->assertStringContainsString('/financial-report?tab=legal#fontur-parafiscal-section', $auditResp->getBody());
    }

    public function testAtomicTransactionRollbackPreventsDriftWhenParafiscalSaveFails(): void
    {
        $this->pdo->exec('DELETE FROM operational_expenses');
        $this->pdo->exec('DELETE FROM parafiscal_settlements');

        $failingPfsRepo = $this->createMock(\OceanViewFlats\Domain\Finance\ParafiscalSettlementRepositoryInterface::class);
        $failingPfsRepo->method('findByPropertyAndPeriod')->willReturn(null);
        $failingPfsRepo->method('save')->willThrowException(new \RuntimeException('Simulated DB failure on parafiscal_settlements'));

        $appWithFailingPfs = AdminApp::createDefault($this->pdo, [
            'financial_report_now' => new DateTimeImmutable('2026-10-17 12:00:00', new \DateTimeZone('America/Bogota')),
            'parafiscal_settlement_repository' => $failingPfsRepo,
        ]);

        $captured = ErrorHandlingTestHelper::withCapturedErrorLog(
            fn (): Response => $appWithFailingPfs->handle(
                new Request(
                    method: 'POST',
                    uri: '/financial-report/parafiscal/2026-Q3/1606/settle',
                    post: [
                        'csrf_token' => 'valid-csrf-token',
                        'settled_amount' => '10000',
                        'payment_date' => '2026-10-17',
                        'reference_code' => 'FNT-ROLLBACK-TEST',
                    ],
                    server: ['HTTP_HX_REQUEST' => 'true']
                ),
                $this->adminSession
            )
        );

        $response = $captured['result'];
        $this->assertSame(500, $response->getStatusCode());
        $errorRef = $response->getHeader('X-Error-Ref');
        $this->assertNotNull($errorRef);
        $this->assertMatchesRegularExpression('/^ERR-[0-9A-F]{8}$/', $errorRef);

        $this->assertStringContainsString($errorRef, $captured['log']);
        $this->assertStringContainsString('Simulated DB failure on parafiscal_settlements', $captured['log']);

        // Because the transaction rolled back, the operational_expenses insert must NOT have persisted
        $this->assertFalse($this->pdo->inTransaction());
        $this->assertCount(0, $this->expenseRepo->listForPeriod('2026-01-01', '2027-01-01', 'all'));
    }

    public function testCreateAndUpdateExpenseSurfacePersistenceErrorsInsideModalWith422AndPreserveInputs(): void
    {
        // 1. Verify modal scroll containment and z-40 stacking below global alerts
        $newModalResp = $this->app->handle(
            new Request('GET', '/financial-report/expenses/new', server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $newModalResp->getStatusCode());
        $this->assertStringContainsString('z-40', $newModalResp->getBody());
        $this->assertStringContainsString('overflow-y-auto', $newModalResp->getBody());

        // 2. When operational_expenses table is missing, POST /financial-report/expenses does NOT run DDL at runtime;
        //    instead it catches the PDOException and surfaces an actionable migration hint inside #modal-error (HTTP 422)
        $this->pdo->exec('DROP TABLE operational_expenses');

        $indexResp = $this->app->handle(new Request('GET', '/financial-report'), $this->adminSession);
        $this->assertSame(200, $indexResp->getStatusCode());

        $createReq = new Request(
            method: 'POST',
            uri: '/financial-report/expenses',
            post: [
                'csrf_token' => 'valid-csrf-token',
                'property_id' => '1606',
                'category' => 'hoa_admin',
                'title' => 'Monthly HOA Administration Oct 2026',
                'amount' => '680000',
                'expense_date' => '2026-10-18',
                'vendor_name' => 'Edificio Salguero Sunset',
                'reference_code' => 'FAC-2026-1094',
                'reservation_uid' => '',
                'notes' => 'Preserve this note on DB failure',
            ],
            server: ['HTTP_HX_REQUEST' => 'true']
        );

        $missingTableResp = $this->app->handle($createReq, $this->adminSession);
        $this->assertSame(422, $missingTableResp->getStatusCode());
        $this->assertSame('#modal-container', $missingTableResp->getHeader('HX-Retarget'));
        $this->assertSame('innerHTML', $missingTableResp->getHeader('HX-Reswap'));
        $missingBody = $missingTableResp->getBody();
        $this->assertStringContainsString('id="modal-error"', $missingBody);
        $this->assertStringContainsString('php scripts/migrate.php', $missingBody);
        $this->assertStringContainsString('value="Monthly HOA Administration Oct 2026"', $missingBody);
        $this->assertStringContainsString('Preserve this note on DB failure', $missingBody);

        // 3. When persistence throws a generic database error on create or update, FinancialReportController
        //    catches Throwable, rolls back any open transaction, and returns HTTP 422 targeting #modal-container
        $existingExpense = new \OceanViewFlats\Domain\Finance\OperationalExpense(
            propertyId: '1606',
            category: 'hoa_admin',
            title: 'Original HOA Fee',
            amount: 650000.0,
            expenseDate: '2026-10-01',
            expenseUid: 'exp_existing_422',
            id: 42
        );

        $failingRepo = new class ($existingExpense) implements \OceanViewFlats\Domain\Finance\OperationalExpenseRepositoryInterface {
            public function __construct(
                private readonly \OceanViewFlats\Domain\Finance\OperationalExpense $existing
            ) {
            }

            public function findById(int $id): ?\OceanViewFlats\Domain\Finance\OperationalExpense
            {
                return $id === 42 ? $this->existing : null;
            }

            public function findByUid(string $expenseUid): ?\OceanViewFlats\Domain\Finance\OperationalExpense
            {
                return $expenseUid === $this->existing->expenseUid ? $this->existing : null;
            }

            public function listForPeriod(
                string $startDate,
                string $endDate,
                string $propertyId = 'all',
                string $category = 'all',
                string $search = ''
            ): array {
                return [];
            }

            public function save(\OceanViewFlats\Domain\Finance\OperationalExpense $expense): \OceanViewFlats\Domain\Finance\OperationalExpense
            {
                throw new \PDOException('SQLSTATE[HY000]: Disk I/O error');
            }

            public function delete(int $id): bool
            {
                return false;
            }
        };

        $failingApp = AdminApp::createDefault($this->pdo, [
            'operational_expense_repository' => $failingRepo,
            'financial_report_now' => new DateTimeImmutable('2026-10-17 14:30:00', new \DateTimeZone('America/Bogota')),
        ]);

        $errorResp = $failingApp->handle($createReq, $this->adminSession);
        $this->assertSame(422, $errorResp->getStatusCode());
        $this->assertSame('#modal-container', $errorResp->getHeader('HX-Retarget'));
        $this->assertSame('innerHTML', $errorResp->getHeader('HX-Reswap'));

        $body = $errorResp->getBody();
        $this->assertStringContainsString('id="modal-error"', $body);
        $this->assertStringContainsString('Unable to save operational expense due to a database error.', $body);
        $this->assertStringContainsString('value="Monthly HOA Administration Oct 2026"', $body);
        $this->assertStringContainsString('value="680000"', $body);
        $this->assertStringContainsString('value="Edificio Salguero Sunset"', $body);
        $this->assertStringContainsString('value="FAC-2026-1094"', $body);
        $this->assertStringContainsString('Preserve this note on DB failure', $body);

        // Update failure must also roll back cleanly and return HTTP 422 with preserved inputs
        $updateReq = new Request(
            method: 'POST',
            uri: '/financial-report/expenses/42',
            post: [
                'csrf_token' => 'valid-csrf-token',
                'property_id' => '1606',
                'category' => 'hoa_admin',
                'title' => 'Updated HOA Fee Draft',
                'amount' => '710000',
                'expense_date' => '2026-10-19',
                'vendor_name' => 'Edificio Salguero Sunset',
                'reference_code' => 'FAC-2026-1095',
                'reservation_uid' => '',
                'notes' => 'Preserve update note on failure',
            ],
            server: ['HTTP_HX_REQUEST' => 'true']
        );

        $updateErrorResp = $failingApp->handle($updateReq, $this->adminSession);
        $this->assertSame(422, $updateErrorResp->getStatusCode());
        $this->assertSame('#modal-container', $updateErrorResp->getHeader('HX-Retarget'));
        $this->assertSame('innerHTML', $updateErrorResp->getHeader('HX-Reswap'));
        $this->assertFalse($this->pdo->inTransaction());
        $updateBody = $updateErrorResp->getBody();
        $this->assertStringContainsString('id="modal-error"', $updateBody);
        $this->assertStringContainsString('Unable to save operational expense due to a database error.', $updateBody);
        $this->assertStringContainsString('value="Updated HOA Fee Draft"', $updateBody);
        $this->assertStringContainsString('value="710000"', $updateBody);
        $this->assertStringContainsString('Preserve update note on failure', $updateBody);
    }

    public function testFourTopLevelTabsRenderDirectlyUnderHeaderAndIsolateEachWorkspace(): void
    {
        $this->pdo->exec('DELETE FROM operational_expenses');
        $this->pdo->exec("
            INSERT INTO operational_expenses (expense_uid, property_id, category, title, amount, expense_date, vendor_name, reference_code, created_by)
            VALUES
                ('exp_tab_1606', '1606', 'cleaning', 'Turnover Cleaning 1606', 180000, '2026-10-10', 'Marta Ospina', 'CLN-1606', 1),
                ('exp_tab_1707', '1707', 'utilities', 'Utilities 1707', 240000, '2026-10-12', 'Air-e', 'UTL-1707', 1);
        ");

        // 1. Default GET /financial-report (no ?tab=) renders Overview tab only and places 4-tab nav directly beneath header (above filter form)
        $defaultResp = $this->app->handle(new Request('GET', '/financial-report'), $this->adminSession);
        $this->assertSame(200, $defaultResp->getStatusCode());
        $defaultBody = $defaultResp->getBody();

        $this->assertStringContainsString('id="financial-report-tab-nav"', $defaultBody);
        $posHeader = strpos($defaultBody, 'id="financial-report-header-actions"');
        $posTabNav = strpos($defaultBody, 'id="financial-report-tab-nav"');
        $posFilterForm = strpos($defaultBody, 'id="financial-report-filter-form"');
        $this->assertNotFalse($posHeader);
        $this->assertNotFalse($posTabNav);
        $this->assertNotFalse($posFilterForm);
        $this->assertLessThan($posTabNav, $posHeader);
        $this->assertLessThan($posFilterForm, $posTabNav);

        // All 4 top-level tabs appear with active period counts on Operational Expenses (2) and Attributed Reservations (2),
        // semantic aria-current="page" on active Overview link, hx-push-url="true", and NO pre-click hidden-input mutation
        $this->assertStringContainsString('data-financial-tab="overview"', $defaultBody);
        $this->assertStringContainsString('data-financial-tab="expenses"', $defaultBody);
        $this->assertStringContainsString('data-financial-tab="reservations"', $defaultBody);
        $this->assertStringContainsString('data-financial-tab="legal"', $defaultBody);
        $this->assertStringContainsString('aria-current="page"', $defaultBody);
        $this->assertStringContainsString('hx-get="/financial-report?property_id=all&amp;period=this_month&amp;tab=expenses"', $defaultBody);
        $this->assertStringNotContainsString('data-target-id="financial-report-tab-input"', $defaultBody);
        $this->assertStringContainsString('Operational Expenses (2)', $defaultBody);
        $this->assertStringContainsString('Attributed Reservations (2)', $defaultBody);
        $this->assertStringContainsString('Legal Contributions', $defaultBody);
        $this->assertStringContainsString('id="financial-report-tab-input" value="overview"', $defaultBody);

        // Overview renders P&L/KPIs/Matrix/Breakdowns ONLY — excludes Legal Contributions and bottom ledger tables
        $this->assertStringContainsString('id="pnl-hero-cards"', $defaultBody);
        $this->assertStringContainsString('id="hospitality-kpi-cards"', $defaultBody);
        $this->assertStringContainsString('id="multi-property-comparison-matrix"', $defaultBody);
        $this->assertStringContainsString('id="dimensional-breakdowns"', $defaultBody);
        $this->assertStringNotContainsString('id="fontur-parafiscal-section"', $defaultBody);
        $this->assertStringNotContainsString('id="operational-expenses-ledger-panel"', $defaultBody);
        $this->assertStringNotContainsString('id="attributed-reservations-ledger-panel"', $defaultBody);

        // 2. Unrecognized ?tab= falls back to Overview
        $unknownTabResp = $this->app->handle(new Request('GET', '/financial-report', query: ['tab' => 'nonexistent']), $this->adminSession);
        $this->assertSame(200, $unknownTabResp->getStatusCode());
        $this->assertStringContainsString('id="pnl-hero-cards"', $unknownTabResp->getBody());
        $this->assertStringNotContainsString('id="fontur-parafiscal-section"', $unknownTabResp->getBody());

        // 3. HTMX tab switch to Operational Expenses (?tab=expenses) updates tab nav & hidden tab input OOB + renders only Expenses Ledger
        $expResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'expenses'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $expResp->getStatusCode());
        $expBody = $expResp->getBody();
        $this->assertStringContainsString('id="financial-report-tab-nav"', $expBody);
        $this->assertStringContainsString('hx-push-url="true"', $expBody);
        $this->assertStringContainsString('hx-swap-oob="outerHTML"', $expBody);
        $this->assertStringContainsString('id="financial-report-filter-bar"', $expBody);
        $this->assertStringContainsString('<input type="hidden" name="tab" id="financial-report-tab-input" value="expenses">', $expBody);
        $this->assertStringContainsString('id="operational-expenses-ledger-panel"', $expBody);
        $this->assertStringContainsString('Turnover Cleaning 1606', $expBody);
        $this->assertStringNotContainsString('id="pnl-hero-cards"', $expBody);
        $this->assertStringNotContainsString('id="fontur-parafiscal-section"', $expBody);
        $this->assertStringNotContainsString('id="attributed-reservations-ledger-panel"', $expBody);

        // 4. HTMX tab switch to Attributed Reservations (?tab=reservations) renders only Attributed Reservations Ledger
        $resResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'reservations'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $resResp->getStatusCode());
        $resBody = $resResp->getBody();
        $this->assertStringContainsString('id="attributed-reservations-ledger-panel"', $resBody);
        $this->assertStringContainsString('ovf_1606_stay', $resBody);
        $this->assertStringNotContainsString('id="pnl-hero-cards"', $resBody);
        $this->assertStringNotContainsString('id="operational-expenses-ledger-panel"', $resBody);
        $this->assertStringNotContainsString('id="fontur-parafiscal-section"', $resBody);

        // 5. Full-page and HTMX navigation to Legal Contributions (?tab=legal and alias ?tab=parafiscal) renders only FONTUR section
        foreach (['legal', 'parafiscal'] as $legalTabQuery) {
            $legalResp = $this->app->handle(
                new Request('GET', '/financial-report', query: ['tab' => $legalTabQuery]),
                $this->adminSession
            );
            $this->assertSame(200, $legalResp->getStatusCode());
            $legalBody = $legalResp->getBody();
            $this->assertStringContainsString('id="fontur-parafiscal-section"', $legalBody);
            $this->assertStringContainsString('id="parafiscal-settlements-table"', $legalBody);
            $this->assertStringContainsString('id="financial-report-tab-input" value="legal"', $legalBody);
            $this->assertStringNotContainsString('id="pnl-hero-cards"', $legalBody);
            $this->assertStringNotContainsString('id="operational-expenses-ledger-panel"', $legalBody);
            $this->assertStringNotContainsString('id="attributed-reservations-ledger-panel"', $legalBody);
        }

        // 6. RBAC remains enforced on every tab for both full-page and HTMX requests for manager & viewer
        foreach (['overview', 'expenses', 'reservations', 'legal'] as $tabName) {
            $mgrResp = $this->app->handle(new Request('GET', '/financial-report', query: ['tab' => $tabName]), $this->managerSession);
            $this->assertSame(403, $mgrResp->getStatusCode());
            $mgrHtmxResp = $this->app->handle(
                new Request('GET', '/financial-report', query: ['tab' => $tabName], server: ['HTTP_HX_REQUEST' => 'true']),
                $this->managerSession
            );
            $this->assertSame(403, $mgrHtmxResp->getStatusCode());
            $vwrResp = $this->app->handle(new Request('GET', '/financial-report', query: ['tab' => $tabName]), $this->viewerSession);
            $this->assertSame(403, $vwrResp->getStatusCode());
            $vwrHtmxResp = $this->app->handle(
                new Request('GET', '/financial-report', query: ['tab' => $tabName], server: ['HTTP_HX_REQUEST' => 'true']),
                $this->viewerSession
            );
            $this->assertSame(403, $vwrHtmxResp->getStatusCode());
        }
    }

    public function testUnpricedAirbnbBannerRendersOnOverviewReservationsAndLegalOnly(): void
    {
        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, refunded_amount, status, payment_status, source
            ) VALUES (
                'res-abnb-tab-zero', '1707', 'Unpriced Guest', 'unpriced@guest.oceanviewflats.com', '+336000001',
                '2026-10-14', '2026-10-18', 0, 0, 'confirmed', 'approved', 'airbnb'
            );
        ");

        foreach (['overview', 'reservations', 'legal'] as $tabWithBanner) {
            $resp = $this->app->handle(
                new Request('GET', '/financial-report', query: ['tab' => $tabWithBanner], server: ['HTTP_HX_REQUEST' => 'true']),
                $this->adminSession
            );
            $this->assertSame(200, $resp->getStatusCode());
            $this->assertStringContainsString('id="unpriced-airbnb-banner"', $resp->getBody(), "Banner missing on tab={$tabWithBanner}");
            $this->assertStringContainsString('Set Host Payout (res-abnb-tab-zero)', $resp->getBody());
        }

        $expResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'expenses'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $expResp->getStatusCode());
        $this->assertStringNotContainsString('id="unpriced-airbnb-banner"', $expResp->getBody());
    }

    public function testExpenseAndParafiscalMutationsPreserveActiveTabAndRefreshTabCountsAcrossHtmxAndRedirects(): void
    {
        $this->pdo->exec('DELETE FROM operational_expenses');
        $this->pdo->exec('DELETE FROM parafiscal_settlements');
        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, refunded_amount, status, payment_status, source
            ) VALUES (
                'ovf_q3_tab_sync', '1606', 'Q3 Guest', 'q3@example.com', '+573001119900',
                '2026-08-10', '2026-08-15', 4080000, 0, 'confirmed', 'approved', 'web'
            );
        ");

        // 1. Opening New Expense modal from Overview preserves current_tab=overview
        $newFromOverview = $this->app->handle(
            new Request('GET', '/financial-report/expenses/new', query: ['tab' => 'overview'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $newFromOverview->getStatusCode());
        $this->assertStringContainsString('name="current_tab" value="overview"', $newFromOverview->getBody());

        // 2. Creating an expense via HTMX while on Overview preserves Overview view AND updates tab nav count to (1) via OOB
        $createOnOverview = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/expenses',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'property_id' => '1606',
                    'category' => 'cleaning',
                    'title' => 'Overview Tab Expense',
                    'amount' => '200000',
                    'expense_date' => '2026-10-12',
                    'current_tab' => 'overview',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $createOnOverview->getStatusCode());
        $createBody = $createOnOverview->getBody();
        $this->assertStringContainsString('id="pnl-hero-cards"', $createBody);
        $this->assertStringNotContainsString('id="operational-expenses-ledger-panel"', $createBody);
        $this->assertStringContainsString('id="financial-report-tab-nav"', $createBody);
        $this->assertStringContainsString('Operational Expenses (1)', $createBody);

        $createdExp = $this->expenseRepo->listForPeriod('2026-10-01', '2026-11-01', 'all')[0];
        $expId = (int) $createdExp->id;

        // 3. Duplicating and editing an expense via HTMX while on Expenses tab stays on Expenses tab
        $duplicateModalResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/financial-report/expenses/new',
                query: ['duplicate_from' => (string) $expId, 'tab' => 'expenses'],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $duplicateModalResp->getStatusCode());
        $this->assertStringContainsString('name="current_tab" value="expenses"', $duplicateModalResp->getBody());

        $editOnExpenses = $this->app->handle(
            new Request(
                method: 'POST',
                uri: "/financial-report/expenses/{$expId}",
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'property_id' => '1606',
                    'category' => 'cleaning',
                    'title' => 'Updated Tab Expense',
                    'amount' => '250000',
                    'expense_date' => '2026-10-12',
                    'current_tab' => 'expenses',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $editOnExpenses->getStatusCode());
        $this->assertStringContainsString('id="operational-expenses-ledger-panel"', $editOnExpenses->getBody());
        $this->assertStringContainsString('Updated Tab Expense', $editOnExpenses->getBody());
        $this->assertStringNotContainsString('id="pnl-hero-cards"', $editOnExpenses->getBody());

        // 4. Settling and reverting FONTUR Parafiscal via HTMX on Legal tab stays on Legal tab AND syncs Operational Expenses count (1 -> 2 -> 1)
        $settleOnLegal = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/parafiscal/2026-Q3/1606/settle',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'settled_amount' => '10000',
                    'payment_date' => '2026-10-17',
                    'reference_code' => 'FNT-TAB-TEST',
                    'current_tab' => 'legal',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $settleOnLegal->getStatusCode());
        $this->assertStringContainsString('id="fontur-parafiscal-section"', $settleOnLegal->getBody());
        $this->assertStringContainsString('Operational Expenses (2)', $settleOnLegal->getBody());

        $revertOnLegal = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/parafiscal/2026-Q3/1606/revert',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'current_tab' => 'legal',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $revertOnLegal->getStatusCode());
        $this->assertStringContainsString('id="fontur-parafiscal-section"', $revertOnLegal->getBody());
        $this->assertStringContainsString('Operational Expenses (1)', $revertOnLegal->getBody());

        // 4b. Deleting an expense via HTMX on Expenses tab stays on Expenses tab and decrements OOB tab count (1 -> 0)
        $htmxDeleteResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: "/financial-report/expenses/{$expId}/delete",
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'current_tab' => 'expenses',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $htmxDeleteResp->getStatusCode());
        $this->assertStringContainsString('Operational Expenses (0)', $htmxDeleteResp->getBody());
        $this->assertStringContainsString('<input type="hidden" name="tab" id="financial-report-tab-input" value="expenses" hx-swap-oob="outerHTML">', $htmxDeleteResp->getBody());
        $this->assertStringContainsString('No Operational Expenses match the current filter criteria.', $htmxDeleteResp->getBody());
        $this->assertStringNotContainsString('id="pnl-hero-cards"', $htmxDeleteResp->getBody());

        // 5. Non-HTMX create, delete, and parafiscal settle/edit/revert redirects preserve the active tab and filters
        $nonHtmxCreate = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/expenses',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'property_id' => '1707',
                    'category' => 'supplies',
                    'title' => 'Non-HTMX Redirect Expense',
                    'amount' => '120000',
                    'expense_date' => '2026-10-15',
                    'current_property_id' => '1707',
                    'current_period' => 'this_quarter',
                    'current_tab' => 'reservations',
                ]
            ),
            $this->adminSession
        );
        $this->assertSame(302, $nonHtmxCreate->getStatusCode());
        $createLocation = (string) $nonHtmxCreate->getHeader('Location');
        $this->assertStringContainsString('tab=reservations', $createLocation);
        $this->assertStringContainsString('property_id=1707', $createLocation);
        $this->assertStringContainsString('period=this_quarter', $createLocation);

        $redirectCreatedExp = $this->expenseRepo->listForPeriod('2026-10-01', '2026-11-01', 'all')[0];
        $redirectExpId = (int) $redirectCreatedExp->id;

        $nonHtmxDelete = $this->app->handle(
            new Request(
                method: 'POST',
                uri: "/financial-report/expenses/{$redirectExpId}/delete",
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'current_property_id' => '1606',
                    'current_period' => 'ytd',
                    'current_tab' => 'overview',
                ]
            ),
            $this->adminSession
        );
        $this->assertSame(302, $nonHtmxDelete->getStatusCode());
        $deleteLocation = (string) $nonHtmxDelete->getHeader('Location');
        $this->assertStringContainsString('tab=overview', $deleteLocation);
        $this->assertStringContainsString('property_id=1606', $deleteLocation);
        $this->assertStringContainsString('period=ytd', $deleteLocation);

        $nonHtmxParafiscalSettle = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/parafiscal/2026-Q3/1606/settle',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'settled_amount' => '10000',
                    'payment_date' => '2026-10-17',
                    'current_property_id' => '1606',
                    'current_tab' => 'legal',
                ]
            ),
            $this->adminSession
        );
        $this->assertSame(302, $nonHtmxParafiscalSettle->getStatusCode());
        $this->assertStringContainsString('tab=legal', (string) $nonHtmxParafiscalSettle->getHeader('Location'));
        $this->assertStringContainsString('property_id=1606', (string) $nonHtmxParafiscalSettle->getHeader('Location'));

        $nonHtmxParafiscalRevert = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/parafiscal/2026-Q3/1606/revert',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'current_property_id' => '1606',
                    'current_tab' => 'legal',
                ]
            ),
            $this->adminSession
        );
        $this->assertSame(302, $nonHtmxParafiscalRevert->getStatusCode());
        $this->assertStringContainsString('tab=legal', (string) $nonHtmxParafiscalRevert->getHeader('Location'));
        $this->assertStringContainsString('property_id=1606', (string) $nonHtmxParafiscalRevert->getHeader('Location'));
    }

    public function testTabAwareFilterToolbarCustomDatesResetCarryOverOverviewIsolationAndContextualHeaderActions(): void
    {
        $this->pdo->exec('DELETE FROM operational_expenses');
        $this->pdo->exec("
            INSERT INTO operational_expenses (expense_uid, property_id, category, title, amount, expense_date, vendor_name, reference_code, created_by)
            VALUES
                ('exp_iso_cln', '1606', 'cleaning', 'Turnover Cleaning 1606', 200000, '2026-10-10', 'Marta Ospina', 'CLN-1606', 1),
                ('exp_iso_utl', '1606', 'utilities', 'Utilities Air-e 1606', 500000, '2026-10-12', 'Air-e', 'UTL-1606', 1);
        ");

        // 1. Overview tab: Property + Time Period + Compare Against + Booking Source (NO Category/Search), custom dates hidden, Reset stays on overview, BOTH CSVs contextual
        $overviewResp = $this->app->handle(
            new Request('GET', '/financial-report', query: [
                'tab' => 'overview',
                'property_id' => '1606',
                'period' => 'this_month',
                'compare' => 'yoy',
                'source' => 'direct_online',
                'category' => 'cleaning',
                'search' => 'Marta',
            ]),
            $this->adminSession
        );
        $this->assertSame(200, $overviewResp->getStatusCode());
        $ovBody = $overviewResp->getBody();

        $this->assertStringContainsString('id="financial-report-filter-bar"', $ovBody);
        $this->assertStringContainsString('id="property-filter-select"', $ovBody);
        $this->assertStringContainsString('id="period-select"', $ovBody);
        $this->assertStringContainsString('id="compare-select"', $ovBody);
        $this->assertStringContainsString('id="source-select"', $ovBody);
        $this->assertStringNotContainsString('id="category-select"', $ovBody);
        $this->assertStringNotContainsString('id="expense-search-input"', $ovBody);
        $this->assertStringNotContainsString('id="reservation-search-input"', $ovBody);
        $this->assertStringContainsString('id="custom-date-range-fields" class="hidden ', $ovBody);
        $this->assertStringContainsString('href="/financial-report?tab=overview"', $ovBody); // Reset stays on overview

        // Overview P&L ignores category=cleaning & search=Marta -> shows full 700,000 COP Operational Expenses (200k + 500k)
        $this->assertStringContainsString('$ 700.000 COP', $ovBody);

        // Overview tab links carry shared scope & source->reservations, drop category/search/compare
        $this->assertStringContainsString('href="/financial-report?property_id=1606&amp;period=this_month&amp;source=direct_online&amp;tab=reservations"', $ovBody);
        $this->assertStringContainsString('href="/financial-report?property_id=1606&amp;period=this_month&amp;tab=expenses"', $ovBody);
        $this->assertStringContainsString('href="/financial-report?property_id=1606&amp;period=this_month&amp;tab=legal"', $ovBody);

        // Overview header actions: BOTH Export Reservations CSV (with source, no category/search) & Export Expenses CSV (unfiltered) + Record Expense
        $this->assertStringContainsString('id="export-reservations-csv-btn"', $ovBody);
        $this->assertStringContainsString('id="export-expenses-csv-btn"', $ovBody);
        $this->assertStringContainsString('/financial-report/export/reservations.csv?property_id=1606&amp;period=this_month&amp;source=direct_online"', $ovBody);
        $this->assertStringContainsString('/financial-report/export/expenses.csv?property_id=1606&amp;period=this_month"', $ovBody);
        $this->assertStringContainsString('+ Record Operational Expense', $ovBody);

        // 2. Operational Expenses tab (HTMX switch with custom date range): Property + Time Period + Category + Search Ledger, custom dates visible, Reset stays on expenses, ONLY Expenses CSV
        $expSwitchResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/financial-report',
                query: [
                    'tab' => 'expenses',
                    'property_id' => '1606',
                    'period' => 'custom',
                    'date_from' => '2026-10-01',
                    'date_to' => '2026-11-01',
                    'category' => 'cleaning',
                    'search' => 'Marta',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $expSwitchResp->getStatusCode());
        $expBody = $expSwitchResp->getBody();

        $this->assertStringContainsString('id="financial-report-filter-bar"', $expBody);
        $this->assertStringContainsString('hx-swap-oob="outerHTML"', $expBody);
        $this->assertStringContainsString('id="category-select"', $expBody);
        $this->assertStringContainsString('id="expense-search-input"', $expBody);
        $this->assertStringNotContainsString('id="compare-select"', $expBody);
        $this->assertStringNotContainsString('id="source-select"', $expBody);
        $this->assertStringContainsString('id="custom-date-range-fields" class="grid ', $expBody);
        $this->assertStringContainsString('href="/financial-report?tab=expenses"', $expBody);
        $this->assertStringContainsString('id="export-expenses-csv-btn"', $expBody);
        $this->assertStringContainsString('/financial-report/export/expenses.csv?property_id=1606&amp;period=custom&amp;date_from=2026-10-01&amp;date_to=2026-11-01&amp;category=cleaning&amp;search=Marta"', $expBody);
        $this->assertStringNotContainsString('id="export-reservations-csv-btn"', $expBody);
        $this->assertStringContainsString('+ Record Operational Expense', $expBody);
        $this->assertStringContainsString('Turnover Cleaning 1606', $expBody);
        $this->assertStringNotContainsString('Utilities Air-e 1606', $expBody);

        // 2b. HTMX request triggered by the filter form itself preserves focus by NOT OOB-swapping #financial-report-filter-bar
        $expTypingResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/financial-report',
                query: ['tab' => 'expenses', 'search' => 'Marta'],
                server: [
                    'HTTP_HX_REQUEST' => 'true',
                    'HTTP_HX_TRIGGER' => 'financial-report-filter-form',
                ]
            ),
            $this->adminSession
        );
        $this->assertSame(200, $expTypingResp->getStatusCode());
        $this->assertStringNotContainsString('id="financial-report-filter-bar"', $expTypingResp->getBody());
        $this->assertStringContainsString('id="financial-report-tab-nav"', $expTypingResp->getBody());
        $this->assertStringContainsString('id="financial-report-header-actions"', $expTypingResp->getBody());

        // 3. Attributed Reservations tab: Property + Time Period + Booking Source + Search Reservations, Reset stays on reservations, ONLY Reservations CSV
        $resTabResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/financial-report',
                query: [
                    'tab' => 'reservations',
                    'property_id' => 'all',
                    'period' => 'this_month',
                    'source' => 'direct_online',
                    'search' => 'Markus',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $resTabResp->getStatusCode());
        $resBody = $resTabResp->getBody();

        $this->assertStringContainsString('id="source-select"', $resBody);
        $this->assertStringContainsString('id="reservation-search-input"', $resBody);
        $this->assertStringNotContainsString('id="compare-select"', $resBody);
        $this->assertStringNotContainsString('id="category-select"', $resBody);
        $this->assertStringContainsString('href="/financial-report?tab=reservations"', $resBody);
        $this->assertStringContainsString('id="export-reservations-csv-btn"', $resBody);
        $this->assertStringContainsString('/financial-report/export/reservations.csv?property_id=all&amp;period=this_month&amp;source=direct_online&amp;search=Markus"', $resBody);
        $this->assertStringNotContainsString('id="export-expenses-csv-btn"', $resBody);
        $this->assertStringContainsString('+ Record Operational Expense', $resBody);

        // 4. Legal Contributions tab: shared Property + Time Period ONLY, Reset stays on legal, NO CSV buttons, + Record Expense stays visible
        $legalTabResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/financial-report',
                query: ['tab' => 'legal', 'property_id' => '1606', 'period' => 'this_quarter'],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $legalTabResp->getStatusCode());
        $legalBody = $legalTabResp->getBody();

        $this->assertStringContainsString('id="property-filter-select"', $legalBody);
        $this->assertStringContainsString('id="period-select"', $legalBody);
        $this->assertStringNotContainsString('id="compare-select"', $legalBody);
        $this->assertStringNotContainsString('id="source-select"', $legalBody);
        $this->assertStringNotContainsString('id="category-select"', $legalBody);
        $this->assertStringNotContainsString('id="expense-search-input"', $legalBody);
        $this->assertStringNotContainsString('id="reservation-search-input"', $legalBody);
        $this->assertStringContainsString('href="/financial-report?tab=legal"', $legalBody);
        $this->assertStringNotContainsString('id="export-reservations-csv-btn"', $legalBody);
        $this->assertStringNotContainsString('id="export-expenses-csv-btn"', $legalBody);
        $this->assertStringContainsString('+ Record Operational Expense', $legalBody);
    }

    public function testLegalContributionsAllSourcesCardsCrossTabAlertsClickableLinkedExpenseAndDeepLinks(): void
    {
        $this->pdo->exec('DELETE FROM reservations');
        $this->pdo->exec('DELETE FROM operational_expenses');
        $this->pdo->exec('DELETE FROM parafiscal_settlements');
        $this->pdo->exec('DELETE FROM admin_audit_logs');

        // Clock is 2026-10-17 COT:
        // - 2026-Q3 due date = 2026-10-29 (12 days remaining -> WARNING)
        // - 2026-Q2 due date = 2026-07-29 (overdue -> CRITICAL)
        // Seed reservations:
        // - 2026-Q2 on 1606 (overdue -> CRITICAL)
        // - 2026-Q3 on 1707 (pending 12d -> WARNING)
        // - 2026-Q4 (Oct 2026) on 1606: Direct Online (2,080,000 COP) + Airbnb (1,500,000 COP) + Cancelled Retention (500,000 COP)
        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, refunded_amount, status, payment_status, source
            ) VALUES
                ('ovf_q2_1606_ovd', '1606', 'Q2 Overdue Guest', 'q2@example.com', '+573001110001', '2026-05-10', '2026-05-15', 4080000, 0, 'confirmed', 'approved', 'web'),
                ('ovf_q3_1707_wrn', '1707', 'Q3 Warning Guest', 'q3@example.com', '+573001110002', '2026-08-10', '2026-08-15', 2100000, 0, 'confirmed', 'approved', 'web'),
                ('ovf_q4_1606_web', '1606', 'Oct Direct Guest', 'web@example.com', '+573001110003', '2026-10-05', '2026-10-10', 2080000, 0, 'confirmed', 'approved', 'web'),
                ('res-abnb-q4-1606', '1606', 'Oct Airbnb Guest', 'abnb@guest.oceanviewflats.com', '+336000000', '2026-10-12', '2026-10-15', 1500000, 0, 'confirmed', 'approved', 'airbnb'),
                ('ovf_q4_1606_ret', '1606', 'Oct Retention Guest', 'ret@example.com', '+573001110004', '2026-10-18', '2026-10-21', 1200000, 700000, 'cancelled', 'partially_refunded', 'web');
        ");

        // Settle 2026-Q2 on 1707 with a linked expense paid in July 2026 (outside Oct 2026 default window!)
        $this->pdo->exec("
            INSERT INTO operational_expenses (
                id, expense_uid, property_id, category, title, amount, expense_date, vendor_name, reference_code, created_by
            ) VALUES (
                88, 'exp_fontur_q2_1707', '1707', 'taxes_insurance', 'Contribución Parafiscal FONTUR 2026-Q2 (RNT #268781)', 5000.00, '2026-07-20', 'FONTUR', 'FNT-Q2-1707', 1
            );
            INSERT INTO parafiscal_settlements (
                settlement_uid, property_id, rnt_number, period_key, period_start, period_end, due_date,
                status, settled_taxable_base, settled_calculated_amount, settled_amount, payment_date,
                reference_code, operational_expense_id, settled_by, settled_at
            ) VALUES (
                'pfs_q2_1707', '1707', '268781', '2026-Q2', '2026-04-01', '2026-07-01', '2026-07-29',
                'settled', 2000000.00, 5000.00, 5000.00, '2026-07-20', 'FNT-Q2-1707', 88, 1, '2026-07-20 12:00:00'
            );
        ");

        // 1. Live FONTUR cards on Legal tab evaluate across ALL commercial sources even when ?source=airbnb is passed
        $legalAirbnbResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'legal', 'property_id' => '1606', 'source' => 'airbnb']),
            $this->adminSession
        );
        $this->assertSame(200, $legalAirbnbResp->getStatusCode());
        $legalAirbnbBody = $legalAirbnbResp->getBody();
        $this->assertStringContainsString('$ 3.580.000 COP', $legalAirbnbBody); // 2,080,000 + 1,500,000
        $this->assertStringContainsString('- $ 80.000 COP', $legalAirbnbBody);  // Direct cleaning fee deducted
        $this->assertStringContainsString('$ 500.000 COP (Excluded)', $legalAirbnbBody);
        $this->assertStringContainsString('$ 3.500.000 COP', $legalAirbnbBody); // Taxable base
        $this->assertStringContainsString('$ 8.750 COP', $legalAirbnbBody);     // 0.25% contribution
        $this->assertStringContainsString('2 commercial stays &middot; 8 occupied nights', $legalAirbnbBody);

        // 2. Quarterly helper note explains all statutory quarters are shown regardless of Time Period
        $this->assertStringContainsString('regardless of Time Period', $legalAirbnbBody);

        // 3. Portfolio view (has overdue Q2 on 1606 -> CRITICAL): badge appears across all 4 tabs & Overview shows CRITICAL strip with CTA to Legal tab
        foreach (['overview', 'expenses', 'reservations', 'legal'] as $tabName) {
            $resp = $this->app->handle(
                new Request('GET', '/financial-report', query: ['tab' => $tabName, 'property_id' => 'all']),
                $this->adminSession
            );
            $this->assertSame(200, $resp->getStatusCode());
            $this->assertStringContainsString('data-parafiscal-alert-badge="critical"', $resp->getBody(), "Missing CRITICAL badge on tab={$tabName}");
        }

        $overviewCritResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'overview', 'property_id' => 'all']),
            $this->adminSession
        );
        $ovCritBody = $overviewCritResp->getBody();
        $this->assertStringContainsString('id="overview-parafiscal-alert-banner"', $ovCritBody);
        $this->assertStringContainsString('data-alert-severity="critical"', $ovCritBody);
        $this->assertStringContainsString('tab=legal', $ovCritBody);

        // 4. Scoped to Property 1707 (only Q3 pending, 12 days out -> WARNING): amber badge & WARNING strip on Overview
        $overviewWarnResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'overview', 'property_id' => '1707']),
            $this->adminSession
        );
        $ovWarnBody = $overviewWarnResp->getBody();
        $this->assertStringContainsString('data-parafiscal-alert-badge="warning"', $ovWarnBody);
        $this->assertStringContainsString('id="overview-parafiscal-alert-banner"', $ovWarnBody);
        $this->assertStringContainsString('data-alert-severity="warning"', $ovWarnBody);

        // 5. Clickable Synced (exp_fontur_q2_1707) pill jumps straight to Operational Expenses scoped to 2026-07-20 + UID
        $legal1707Resp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'legal', 'property_id' => '1707']),
            $this->adminSession
        );
        $legal1707Body = $legal1707Resp->getBody();
        $expectedExpJump = '/financial-report?property_id=1707&amp;period=custom&amp;date_from=2026-07-20&amp;date_to=2026-07-20&amp;tab=expenses&amp;search=exp_fontur_q2_1707';
        $this->assertStringContainsString('href="' . $expectedExpJump . '"', $legal1707Body);
        $this->assertStringContainsString('Synced (exp_fontur_q2_1707)', $legal1707Body);

        // Following that exact jump URL renders the linked July 2026 expense immediately on Operational Expenses tab
        $jumpResp = $this->app->handle(
            new Request('GET', '/financial-report', query: [
                'property_id' => '1707',
                'period' => 'custom',
                'date_from' => '2026-07-20',
                'date_to' => '2026-07-20',
                'tab' => 'expenses',
                'search' => 'exp_fontur_q2_1707',
            ]),
            $this->adminSession
        );
        $this->assertSame(200, $jumpResp->getStatusCode());
        $this->assertStringContainsString('exp_fontur_q2_1707', $jumpResp->getBody());
        $this->assertStringContainsString('Contribución Parafiscal FONTUR 2026-Q2 (RNT #268781)', $jumpResp->getBody());

        // 6. Settling 2026-Q3 on 1707 via HTMX clears the badge in the same response, and Overview banner disappears; reverting restores it
        $settle1707Resp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/parafiscal/2026-Q3/1707/settle',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'settled_amount' => '5000',
                    'payment_date' => '2026-10-17',
                    'current_property_id' => '1707',
                    'current_tab' => 'legal',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $settle1707Resp->getStatusCode());
        $this->assertStringNotContainsString('data-parafiscal-alert-badge=', $settle1707Resp->getBody());

        $overviewClearResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'overview', 'property_id' => '1707']),
            $this->adminSession
        );
        $this->assertStringNotContainsString('data-parafiscal-alert-badge=', $overviewClearResp->getBody());
        $this->assertStringNotContainsString('id="overview-parafiscal-alert-banner"', $overviewClearResp->getBody());

        // 7. Dashboard Hub and Audit Log + Inspector Drawer deep-link parafiscal_settlement to /financial-report?tab=legal#fontur-parafiscal-section
        $dashResp = $this->app->handle(new Request('GET', '/'), $this->adminSession);
        $this->assertSame(200, $dashResp->getStatusCode());
        $this->assertStringContainsString('href="/financial-report?tab=legal#fontur-parafiscal-section"', $dashResp->getBody());

        $auditListResp = $this->app->handle(new Request('GET', '/audit-logs', query: ['action' => 'parafiscal_settled']), $this->adminSession);
        $this->assertSame(200, $auditListResp->getStatusCode());
        $this->assertStringContainsString('href="/financial-report?tab=legal#fontur-parafiscal-section"', $auditListResp->getBody());

        $pfsAuditStmt = $this->pdo->query("SELECT id FROM admin_audit_logs WHERE entity_type = 'parafiscal_settlement' ORDER BY id DESC LIMIT 1");
        $this->assertNotFalse($pfsAuditStmt);
        $pfsAuditId = (int) $pfsAuditStmt->fetchColumn();
        $this->assertGreaterThan(0, $pfsAuditId);
        $drawerResp = $this->app->handle(
            new Request('GET', "/audit-logs/{$pfsAuditId}", server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'drawer-container']),
            $this->adminSession
        );
        $this->assertSame(200, $drawerResp->getStatusCode());
        $this->assertStringContainsString('href="/financial-report?tab=legal#fontur-parafiscal-section"', $drawerResp->getBody());

        // Reverting restores the WARNING badge immediately on Property 1707
        $revert1707Resp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/financial-report/parafiscal/2026-Q3/1707/revert',
                post: [
                    'csrf_token' => 'valid-csrf-token',
                    'current_property_id' => '1707',
                    'current_tab' => 'legal',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $revert1707Resp->getStatusCode());
        $this->assertStringContainsString('data-parafiscal-alert-badge="warning"', $revert1707Resp->getBody());
    }

    public function testLedgerSummaryStripsLiveReservationTableSearchAndEmptyStates(): void
    {
        $this->pdo->exec('DELETE FROM reservations');
        $this->pdo->exec('DELETE FROM operational_expenses');

        // Seed reservations:
        // - 1606 web: Markus Vance (6n, 2,880,000 COP)
        // - 1707 airbnb: Sophie Laurent (4n, 1,600,000 COP)
        // - 1707 cancelled retention: Carlos Mendoza (3n, 1,500,000 total, 750,000 refunded -> 750,000 retention)
        $this->pdo->exec("
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, refunded_amount, status, payment_status, source
            ) VALUES
                ('ovf_strip_1606', '1606', 'Markus Vance', 'markus@example.com', '+573001112233', '2026-10-05', '2026-10-11', 2880000, 0, 'confirmed', 'approved', 'web'),
                ('res-abnb-strip-1707', '1707', 'Sophie Laurent', 'sophie@guest.oceanviewflats.com', '+336000000', '2026-10-12', '2026-10-16', 1600000, 0, 'confirmed', 'approved', 'airbnb'),
                ('ovf_strip_ret_1707', '1707', 'Carlos Mendoza', 'carlos@example.com', '+573004445566', '2026-10-18', '2026-10-21', 1500000, 750000, 'cancelled', 'partially_refunded', 'web');
        ");

        // Seed expenses:
        // - 1606 cleaning: 200,000 COP (Marta Ospina)
        // - 1707 utilities: 480,000 COP (Air-e)
        // - shared supplies: 600,000 COP (Makro -> 300,000 allocated to 1606 on single-property view)
        $this->pdo->exec("
            INSERT INTO operational_expenses (expense_uid, property_id, category, title, amount, expense_date, vendor_name, reference_code, created_by)
            VALUES
                ('exp_strip_1606', '1606', 'cleaning', 'Turnover Cleaning 1606', 200000, '2026-10-06', 'Marta Ospina', 'CLN-01', 1),
                ('exp_strip_1707', '1707', 'utilities', 'Utilities Air-e 1707', 480000, '2026-10-09', 'Air-e', 'UTL-01', 1),
                ('exp_strip_shared', 'shared', 'supplies', 'Bulk Hotel Linens', 600000, '2026-10-11', 'Makro', 'SUP-01', 1);
        ");

        // 1. Operational Expenses Portfolio Summary Strip (Total 1,280,000 | Direct 680,000 | Shared Pool 100% 600,000 | 3 matching entries)
        $expAllResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'expenses', 'property_id' => 'all']),
            $this->adminSession
        );
        $this->assertSame(200, $expAllResp->getStatusCode());
        $expAllBody = $expAllResp->getBody();
        $this->assertStringContainsString('id="expenses-summary-strip"', $expAllBody);
        $this->assertStringContainsString('$ 1.280.000 COP', $expAllBody);
        $this->assertStringContainsString('$ 680.000 COP', $expAllBody);
        $this->assertStringContainsString('Shared Portfolio Pool (100%)', $expAllBody);
        $this->assertStringContainsString('$ 600.000 COP', $expAllBody);
        $this->assertStringContainsString('3 matching entries', $expAllBody);
        // Full 8-category breakdown chart stays on Overview only
        $this->assertStringNotContainsString('id="expense-category-breakdown-panel"', $expAllBody);

        // 2. Operational Expenses Single Property (1606): Total 500,000 | Direct 200,000 | Allocated Shared (50%) 300,000 (50% of 600,000)
        $exp1606Resp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'expenses', 'property_id' => '1606'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $exp1606Resp->getStatusCode());
        $exp1606Body = $exp1606Resp->getBody();
        $this->assertStringContainsString('id="expenses-summary-strip"', $exp1606Body);
        $this->assertStringContainsString('$ 500.000 COP', $exp1606Body);
        $this->assertStringContainsString('$ 200.000 COP', $exp1606Body);
        $this->assertStringContainsString('Allocated Shared Expenses (50%)', $exp1606Body);
        $this->assertStringContainsString('$ 300.000 COP', $exp1606Body);
        $this->assertStringContainsString('2 matching entries', $exp1606Body);

        // 3. Filtering Operational Expenses by category alone, search alone, and combined updates both summary strip AND ledger rows, while Overview keeps full 1,280,000
        $expCategoryOnlyResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'expenses', 'category' => 'utilities'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $expCatBody = $expCategoryOnlyResp->getBody();
        $this->assertStringContainsString('$ 480.000 COP', $expCatBody);
        $this->assertStringContainsString('1 matching entry', $expCatBody);
        $this->assertStringContainsString('exp_strip_1707', $expCatBody);
        $this->assertStringNotContainsString('exp_strip_1606', $expCatBody);

        $expSearchOnlyResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'expenses', 'search' => 'Makro'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $expSrchBody = $expSearchOnlyResp->getBody();
        $this->assertStringContainsString('$ 600.000 COP', $expSrchBody);
        $this->assertStringContainsString('1 matching entry', $expSrchBody);
        $this->assertStringContainsString('exp_strip_shared', $expSrchBody);
        $this->assertStringNotContainsString('exp_strip_1606', $expSrchBody);

        $expFilteredResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'expenses', 'category' => 'cleaning', 'search' => 'Marta'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $expFilteredBody = $expFilteredResp->getBody();
        $this->assertStringContainsString('$ 200.000 COP', $expFilteredBody);
        $this->assertStringContainsString('1 matching entry', $expFilteredBody);
        $this->assertStringContainsString('Operational Expenses (1)', $expFilteredBody);
        $this->assertStringContainsString('exp_strip_1606', $expFilteredBody);
        $this->assertStringNotContainsString('exp_strip_1707', $expFilteredBody);
        $this->assertStringNotContainsString('exp_strip_shared', $expFilteredBody);

        $overviewUnfilteredResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'overview', 'category' => 'cleaning', 'search' => 'Marta']),
            $this->adminSession
        );
        $this->assertStringContainsString('$ 1.280.000 COP', $overviewUnfilteredResp->getBody());

        // 4. Operational Expenses empty state when search matches zero entries
        $expEmptyResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'expenses', 'search' => 'no-such-vendor-xyz'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertStringContainsString('id="expenses-summary-strip"', $expEmptyResp->getBody());
        $this->assertStringContainsString('0 matching entries', $expEmptyResp->getBody());
        $this->assertStringContainsString('No Operational Expenses match the current filter criteria.', $expEmptyResp->getBody());

        // 5. Attributed Reservations Summary Strip (All: Revenue 5,230,000 | 2 Active Stays · 10 Occupied Nights | Policy Retention 750,000)
        $resAllResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'reservations', 'property_id' => 'all']),
            $this->adminSession
        );
        $this->assertSame(200, $resAllResp->getStatusCode());
        $resAllBody = $resAllResp->getBody();
        $this->assertStringContainsString('id="reservations-summary-strip"', $resAllBody);
        $this->assertStringContainsString('$ 5.230.000 COP', $resAllBody);
        $this->assertStringContainsString('2 Active Stays', $resAllBody);
        $this->assertStringContainsString('10 Occupied Nights', $resAllBody);
        $this->assertStringContainsString('$ 750.000 COP', $resAllBody);
        $this->assertStringContainsString('1 Settled Cancellation', $resAllBody);
        $this->assertStringContainsString('Attributed Reservations (3)', $resAllBody);

        // 6. Channel Contribution notice appears when filtered to single Booking Source on Attributed Reservations
        $resAirbnbResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'reservations', 'source' => 'airbnb'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertStringContainsString('id="channel-contribution-notice"', $resAirbnbResp->getBody());
        $this->assertStringContainsString('$ 1.600.000 COP', $resAirbnbResp->getBody());
        $this->assertStringContainsString('Attributed Reservations (1)', $resAirbnbResp->getBody());

        // 7. Live Search Reservations filters displayed rows, updates summary strip & tab count, and matches CSV export identically
        $resSearchResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/financial-report',
                query: ['tab' => 'reservations', 'search' => 'Markus'],
                server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TRIGGER' => 'financial-report-filter-form']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $resSearchResp->getStatusCode());
        $resSearchBody = $resSearchResp->getBody();
        $this->assertStringContainsString('ovf_strip_1606', $resSearchBody);
        $this->assertStringNotContainsString('res-abnb-strip-1707', $resSearchBody);
        $this->assertStringNotContainsString('ovf_strip_ret_1707', $resSearchBody);
        $this->assertStringContainsString('$ 2.880.000 COP', $resSearchBody);
        $this->assertStringContainsString('1 Active Stay', $resSearchBody);
        $this->assertStringContainsString('6 Occupied Nights', $resSearchBody);
        $this->assertStringContainsString('Attributed Reservations (1)', $resSearchBody);

        $resSearchCsvResp = $this->app->handle(
            new Request('GET', '/financial-report/export/reservations.csv', query: ['search' => 'Markus']),
            $this->adminSession
        );
        $this->assertSame(200, $resSearchCsvResp->getStatusCode());
        $this->assertStringContainsString('ovf_strip_1606', $resSearchCsvResp->getBody());
        $this->assertStringNotContainsString('res-abnb-strip-1707', $resSearchCsvResp->getBody());

        // 8. Attributed Reservations empty state when search matches zero rows
        $resEmptyResp = $this->app->handle(
            new Request('GET', '/financial-report', query: ['tab' => 'reservations', 'search' => 'nonexistent_guest_xyz'], server: ['HTTP_HX_REQUEST' => 'true']),
            $this->adminSession
        );
        $this->assertSame(200, $resEmptyResp->getStatusCode());
        $resEmptyBody = $resEmptyResp->getBody();
        $this->assertStringContainsString('id="reservations-summary-strip"', $resEmptyBody);
        $this->assertStringContainsString('Attributed Reservations (0)', $resEmptyBody);
        $this->assertStringContainsString('0 Active Stays', $resEmptyBody);
        $this->assertStringContainsString('No Attributed Reservations match the current filter criteria.', $resEmptyBody);
    }
}
