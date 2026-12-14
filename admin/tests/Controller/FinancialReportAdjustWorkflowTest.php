<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Controller;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Admin\Views\ViewRenderer;
use OceanViewFlats\Domain\Finance\AttributedReservationRow;
use OceanViewFlats\Domain\Finance\BookingSourceGroup;
use OceanViewFlats\Domain\Finance\FinancialReportSlice;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Reservation\ReservationStatus;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Full-stack HTTP/HTMX tests for Ticket #392:
 * One-click "Adjust" workflow from Financial Report Attributed Reservations with live P&L refresh.
 */
final class FinancialReportAdjustWorkflowTest extends TestCase
{
    private PDO $pdo;
    private AdminApp $app;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pdo = AdminDatabaseTestHelper::createDatabase();
        $this->seedAdminUsers();
        $this->app = AdminApp::createDefault($this->pdo, [
            'financial_report_now' => new DateTimeImmutable('2026-06-15', new DateTimeZone('America/Bogota')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function makeSession(string $role, int $userId = 1): array
    {
        return [
            'admin_user_id' => $userId,
            'admin_user_name' => ucfirst($role) . ' User',
            'admin_user_email' => $role . '@oceanviewflats.com',
            'admin_user_role' => $role,
            'csrf_token' => 'csrf-token-fr-adj-' . $role,
        ];
    }

    private function seedAdminUsers(): void
    {
        $hash = password_hash('Secret123!', PASSWORD_BCRYPT);
        $stmt = $this->pdo->prepare('
            INSERT INTO admin_users (id, name, email, password_hash, role, is_active)
            VALUES (:id, :name, :email, :hash, :role, 1)
        ');
        foreach ([
            [1, 'Admin Operator', 'admin@oceanviewflats.com', 'admin'],
            [2, 'Superadmin Operator', 'superadmin@oceanviewflats.com', 'superadmin'],
            [3, 'Manager Operator', 'manager@oceanviewflats.com', 'manager'],
            [4, 'Viewer Operator', 'viewer@oceanviewflats.com', 'viewer'],
        ] as [$id, $name, $email, $role]) {
            $stmt->execute([
                ':id' => $id,
                ':name' => $name,
                ':email' => $email,
                ':hash' => $hash,
                ':role' => $role,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function insertReservation(array $overrides): void
    {
        $defaults = [
            'reservation_uid' => 'res-default-1',
            'property_id' => '1606',
            'guest_name' => 'Default Guest',
            'guest_email' => 'guest@example.com',
            'guest_phone' => '+573001112233',
            'check_in' => '2026-06-10',
            'check_out' => '2026-06-14',
            'total_price' => 2400000.00,
            'status' => 'confirmed',
            'payment_method_id' => 'bank_transfer',
            'mercadopago_payment_id' => null,
            'payment_status' => 'approved',
            'source' => 'bank_transfer',
            'door_code' => '054321#',
            'refunded_amount' => 0.00,
            'notes' => null,
        ];
        $row = array_merge($defaults, $overrides);

        $stmt = $this->pdo->prepare('
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, status, payment_method_id,
                mercadopago_payment_id, payment_status, source, door_code,
                refunded_amount, notes
            ) VALUES (
                :reservation_uid, :property_id, :guest_name, :guest_email, :guest_phone,
                :check_in, :check_out, :total_price, :status, :payment_method_id,
                :mercadopago_payment_id, :payment_status, :source, :door_code,
                :refunded_amount, :notes
            )
        ');
        $stmt->execute([
            ':reservation_uid' => $row['reservation_uid'],
            ':property_id' => $row['property_id'],
            ':guest_name' => $row['guest_name'],
            ':guest_email' => $row['guest_email'],
            ':guest_phone' => $row['guest_phone'],
            ':check_in' => $row['check_in'],
            ':check_out' => $row['check_out'],
            ':total_price' => $row['total_price'],
            ':status' => $row['status'],
            ':payment_method_id' => $row['payment_method_id'],
            ':mercadopago_payment_id' => $row['mercadopago_payment_id'],
            ':payment_status' => $row['payment_status'],
            ':source' => $row['source'],
            ':door_code' => $row['door_code'],
            ':refunded_amount' => $row['refunded_amount'],
            ':notes' => $row['notes'],
        ]);
    }

    private function insertExpense(string $uid, string $propertyId, float $amount, string $date): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO operational_expenses (
                expense_uid, property_id, category, title, amount, expense_date, created_by
            ) VALUES (
                :uid, :prop, :cat, :title, :amount, :date, 1
            )
        ');
        $stmt->execute([
            ':uid' => $uid,
            ':prop' => $propertyId,
            ':cat' => 'cleaning',
            ':title' => 'June Turnover Cleaning',
            ':amount' => $amount,
            ':date' => $date,
        ]);
    }

    /**
     * Extracts the HTML markup of a single <tr> row identified by data-reservation-uid.
     */
    private function extractReservationRowHtml(string $html, string $uid): string
    {
        $pattern = '/<tr[^>]*data-reservation-uid="' . preg_quote($uid, '/') . '"[^>]*>.*?<\/tr>/s';
        $this->assertSame(1, preg_match($pattern, $html, $matches), sprintf('Expected row for %s to exist in HTML.', $uid));

        return $matches[0];
    }

    /**
     * Extracts a single element block by its HTML id attribute using DOMDocument.
     */
    private function extractElementTextById(string $html, string $elementId): string
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $el = $dom->getElementById($elementId);
        $this->assertNotNull($el, sprintf('Expected element #%s to exist in rendered HTML.', $elementId));

        return preg_replace('/\s+/', ' ', trim($el->textContent)) ?? '';
    }

    public function testAttributedReservationsRendersAdjustButtonOnlyOnRetentionRowsWithCspCompliance(): void
    {
        // Active confirmed stay
        $this->insertReservation([
            'reservation_uid' => 'res-active-june-1',
            'property_id' => '1606',
            'guest_name' => 'Carlos Active',
            'check_in' => '2026-06-10',
            'check_out' => '2026-06-14',
            'total_price' => 2400000.00,
            'status' => 'confirmed',
            'payment_status' => 'approved',
            'source' => 'bank_transfer',
        ]);
        // Active unpriced Airbnb stay
        $this->insertReservation([
            'reservation_uid' => 'res-abnb-unpriced-1',
            'property_id' => '1606',
            'guest_name' => 'Sofia Unpriced',
            'check_in' => '2026-06-16',
            'check_out' => '2026-06-18',
            'total_price' => 0.00,
            'status' => 'confirmed',
            'payment_method_id' => 'airbnb',
            'payment_status' => 'approved',
            'source' => 'airbnb',
        ]);
        // Cancelled Policy Retention stay #1 (full retention)
        $this->insertReservation([
            'reservation_uid' => 'res-abnb-ret-1',
            'property_id' => '1606',
            'guest_name' => 'Elena Retention',
            'guest_email' => 'airbnb-elena@guest.oceanviewflats.com',
            'check_in' => '2026-06-05',
            'check_out' => '2026-06-09',
            'total_price' => 1800000.00,
            'status' => 'cancelled',
            'payment_method_id' => 'airbnb',
            'payment_status' => 'approved',
            'source' => 'airbnb',
            'refunded_amount' => 0.00,
        ]);
        // Cancelled Policy Retention stay #2 (partial retention)
        $this->insertReservation([
            'reservation_uid' => 'res-man-ret-2',
            'property_id' => '1606',
            'guest_name' => 'Mateo Partial',
            'check_in' => '2026-06-01',
            'check_out' => '2026-06-04',
            'total_price' => 1200000.00,
            'status' => 'cancelled',
            'payment_method_id' => 'cash',
            'payment_status' => 'partially_refunded',
            'source' => 'cash',
            'refunded_amount' => 400000.00,
        ]);

        foreach ([['admin', 1], ['superadmin', 2]] as [$role, $userId]) {
            $session = $this->makeSession($role, $userId);
            $resp = $this->app->handle(
                new Request('GET', '/financial-report', query: [
                    'property_id' => '1606',
                    'period' => 'custom',
                    'date_from' => '2026-06-01',
                    'date_to' => '2026-07-01',
                    'tab' => 'reservations',
                ]),
                $session
            );

            $this->assertSame(200, $resp->getStatusCode());
            $body = $resp->getBody();

            // Retention rows render one-click "Adjust" HTMX button targeting #modal-container with return_context=financial_report
            foreach (['res-abnb-ret-1', 'res-man-ret-2'] as $retentionUid) {
                $rowHtml = $this->extractReservationRowHtml($body, $retentionUid);
                $this->assertStringContainsString('Cancelled &middot; Policy Retention', $rowHtml);
                $this->assertStringContainsString('/reservations/' . $retentionUid . '/adjust-settlement?return_context=financial_report', $rowHtml);
                $this->assertStringContainsString('hx-target="#modal-container"', $rowHtml);
                $this->assertStringContainsString('hx-swap="innerHTML"', $rowHtml);
                $this->assertMatchesRegularExpression('/>\s*Adjust\s*<\/button>/', $rowHtml);
            }

            // Active stay row MUST NOT render Adjust button
            $activeRowHtml = $this->extractReservationRowHtml($body, 'res-active-june-1');
            $this->assertStringNotContainsString('/adjust-settlement', $activeRowHtml);
            $this->assertStringNotContainsString('Adjust', $activeRowHtml);

            // Unpriced Airbnb active stay retains Set Payout quick action and MUST NOT render Adjust button
            $unpricedRowHtml = $this->extractReservationRowHtml($body, 'res-abnb-unpriced-1');
            $this->assertStringContainsString('$0 COP &middot; Set Payout', $unpricedRowHtml);
            $this->assertStringNotContainsString('/adjust-settlement', $unpricedRowHtml);

            // Filter form listens for reservationUpdated from:body for live refresh
            $this->assertStringContainsString('reservationUpdated from:body', $body);

            // Zero inline event handlers (CSP compliance)
            $this->assertDoesNotMatchRegularExpression('/\bon(?:click|change|input|submit)\s*=/i', $body);
        }
    }

    public function testNonPrivilegedRolesDoNotSeeAdjustButtonAndAreBlocked(): void
    {
        $this->insertReservation([
            'reservation_uid' => 'res-abnb-ret-1',
            'property_id' => '1606',
            'guest_name' => 'Elena Retention',
            'check_in' => '2026-06-05',
            'check_out' => '2026-06-09',
            'total_price' => 1800000.00,
            'status' => 'cancelled',
            'payment_method_id' => 'airbnb',
            'payment_status' => 'approved',
            'source' => 'airbnb',
            'refunded_amount' => 0.00,
        ]);

        foreach ([['viewer', 4], ['manager', 3]] as [$role, $userId]) {
            $session = $this->makeSession($role, $userId);

            // 1. Financial Report itself rejects viewer/manager with 403 and renders no Adjust button
            $reportResp = $this->app->handle(
                new Request('GET', '/financial-report', query: ['tab' => 'reservations']),
                $session
            );
            $this->assertSame(403, $reportResp->getStatusCode());
            $this->assertStringNotContainsString('/adjust-settlement', $reportResp->getBody());

            // 2. GET adjustment modal with return_context=financial_report returns 403
            $modalResp = $this->app->handle(
                new Request(
                    method: 'GET',
                    uri: '/reservations/res-abnb-ret-1/adjust-settlement',
                    query: ['return_context' => 'financial_report'],
                    server: ['HTTP_HX_REQUEST' => 'true']
                ),
                $session
            );
            $this->assertSame(403, $modalResp->getStatusCode());

            // 3. POST adjustment with return_context=financial_report returns 403
            $postResp = $this->app->handle(
                new Request(
                    method: 'POST',
                    uri: '/reservations/res-abnb-ret-1/adjust-settlement',
                    post: [
                        'csrf_token' => $session['csrf_token'],
                        'return_context' => 'financial_report',
                        'settlement_mode' => 'void',
                        'reason' => 'Unauthorized',
                    ],
                    server: ['HTTP_HX_REQUEST' => 'true']
                ),
                $session
            );
            $this->assertSame(403, $postResp->getStatusCode());
        }

        // Defense in depth: even direct partial rendering with viewer/manager role hides the Adjust button
        $viewRenderer = new ViewRenderer(dirname(__DIR__, 2) . '/src/Views');
        $retentionReservation = Reservation::fromArray([
            'reservation_uid' => 'res-abnb-ret-1',
            'property_id' => '1606',
            'guest_name' => 'Elena Retention',
            'guest_email' => 'airbnb-elena@guest.oceanviewflats.com',
            'guest_phone' => '+573001112233',
            'check_in' => '2026-06-05',
            'check_out' => '2026-06-09',
            'total_price' => 1800000.00,
            'status' => ReservationStatus::CANCELLED->value,
            'payment_status' => 'approved',
            'source' => 'airbnb',
            'refunded_amount' => 0.00,
        ]);
        $row = AttributedReservationRow::fromReservation(
            reservation: $retentionReservation,
            channelGroup: BookingSourceGroup::AIRBNB,
            totalNights: 4,
            inPeriodNights: 4,
            prorationFactor: 1.0,
            contractNet: 1800000.0,
            proratedCharged: 1800000.0,
            proratedRefunded: 0.0,
            attributedRevenue: 1800000.0,
            isRetention: true,
            isUnpricedAirbnb: false
        );
        $slice = new FinancialReportSlice(
            propertyId: '1606',
            periodStart: '2026-06-01',
            periodEnd: '2026-07-01',
            periodLabel: 'Jun 2026',
            daysInPeriod: 30,
            totalCalendarNights: 30,
            deductedNights: 0,
            availableNights: 30,
            occupiedNights: 0,
            pricedOccupiedNights: 0,
            unpricedAirbnbCount: 0,
            unpricedAirbnbUids: [],
            activeStaysCount: 0,
            averageStayLengthNights: 0.0,
            cancelledWithRetentionCount: 1,
            grossCharged: 1800000.0,
            refundedAmount: 0.0,
            activeStayRevenue: 0.0,
            policyRetention: 1800000.0,
            grossRevenue: 1800000.0,
            occupancyPct: 0.0,
            adr: 0.0,
            revpar: 60000.0,
            directExpenses: 0.0,
            allocatedSharedExpenses: 0.0,
            rawSharedExpenses: 0.0,
            totalExpenses: 0.0,
            noi: 1800000.0,
            noiMarginPct: 100.0,
            expenseRatioPct: 0.0,
            allSourcesGrossRevenue: 1800000.0,
            allSourcesNoi: 1800000.0,
            allSourcesNoiMarginPct: 100.0,
            allSourcesExpenseRatioPct: 0.0,
            bySource: [],
            byCategory: [],
            attributedReservations: [$row],
            allocatedExpenses: [],
            expenses: []
        );

        foreach (['viewer', 'manager'] as $nonPrivilegedRole) {
            $partialHtml = $viewRenderer->renderPartial('financial_report/_tab_reservations.php', [
                'slice' => $slice,
                'filters' => ['tab' => 'reservations'],
                'activeQueryParams' => ['tab' => 'reservations'],
                'canAdjustSettlement' => \OceanViewFlats\Admin\Auth\AdminRole::from($nonPrivilegedRole)->isPrivileged(),
                'unpricedAirbnbBannerHtml' => '',
                'channelNoticeBannerHtml' => '',
            ]);
            $this->assertStringContainsString('Cancelled &middot; Policy Retention', $partialHtml);
            $this->assertStringNotContainsString('/adjust-settlement', $partialHtml);
        }
    }

    public function testEndToEndFullRefundFromFinancialReportRecalculatesAllKpisAndKeepsParafiscalUnchanged(): void
    {
        // Baseline June 2026 on Property 1606 (30 Available Nights):
        // - Active stay: $2,400,000 COP (Direct Manual bank_transfer -> $80,000 flat cleaning fee deducted for FONTUR)
        //   => Parafiscal Taxable Base = $2,320,000 COP, Parafiscal Contribution (0.25%) = $5,800 COP
        // - Cancelled Policy Retention stay: $1,800,000 COP (Airbnb, approved, $0 refunded)
        // - Operational Expense: $600,000 COP
        // BEFORE:
        //   Gross Revenue = $4,200,000 | Policy Retention = $1,800,000 | Refunded = $0
        //   NOI = $3,600,000 | RevPAR = $4,200,000 / 30 = $140,000
        // AFTER Full Refund ($1,800,000 refunded, $0 retained):
        //   Gross Revenue = $2,400,000 | Policy Retention = $0 | Refunded = $1,800,000
        //   NOI = $1,800,000 | RevPAR = $2,400,000 / 30 = $80,000
        //   Parafiscal Taxable Base STILL = $2,320,000 | Contribution STILL = $5,800
        $this->insertReservation([
            'reservation_uid' => 'res-active-june-1',
            'property_id' => '1606',
            'guest_name' => 'Carlos Active',
            'check_in' => '2026-06-10',
            'check_out' => '2026-06-14',
            'total_price' => 2400000.00,
            'status' => 'confirmed',
            'payment_status' => 'approved',
            'source' => 'bank_transfer',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-abnb-ret-1',
            'property_id' => '1606',
            'guest_name' => 'Elena Retention',
            'guest_email' => 'airbnb-elena@guest.oceanviewflats.com',
            'check_in' => '2026-06-05',
            'check_out' => '2026-06-09',
            'total_price' => 1800000.00,
            'status' => 'cancelled',
            'payment_method_id' => 'airbnb',
            'payment_status' => 'approved',
            'source' => 'airbnb',
            'refunded_amount' => 0.00,
        ]);
        $this->insertExpense('exp-june-clean-1', '1606', 600000.00, '2026-06-14');

        $session = $this->makeSession('admin', 1);
        $baseQuery = [
            'property_id' => '1606',
            'period' => 'custom',
            'date_from' => '2026-06-01',
            'date_to' => '2026-07-01',
            'source' => 'all',
        ];

        // 1. Verify BEFORE state on Overview, Reservations, and Legal tabs
        $overviewBefore = $this->app->handle(
            new Request('GET', '/financial-report', query: array_merge($baseQuery, ['tab' => 'overview'])),
            $session
        );
        $this->assertSame(200, $overviewBefore->getStatusCode());
        $grossBefore = $this->extractElementTextById($overviewBefore->getBody(), 'card-gross-revenue');
        $this->assertStringContainsString('$ 4.200.000 COP', $grossBefore);
        $this->assertStringContainsString('Policy Retention $ 1.800.000', $grossBefore);
        $this->assertStringContainsString('Refunded $ 0', $grossBefore);
        $this->assertStringContainsString('$ 3.600.000 COP', $this->extractElementTextById($overviewBefore->getBody(), 'card-noi'));
        $this->assertStringContainsString('$ 140.000 COP', $this->extractElementTextById($overviewBefore->getBody(), 'card-revpar'));

        $legalBefore = $this->app->handle(
            new Request('GET', '/financial-report', query: array_merge($baseQuery, ['tab' => 'legal'])),
            $session
        );
        $this->assertSame(200, $legalBefore->getStatusCode());
        $parafiscalBefore = $this->extractElementTextById($legalBefore->getBody(), 'parafiscal-card-1606');
        $this->assertStringContainsString('Parafiscal Taxable Base $ 2.320.000 COP', $parafiscalBefore);
        $this->assertStringContainsString('$ 5.800 COP', $parafiscalBefore);

        // 2. Open Attributed Reservations tab and extract exact hx-get URL from the Adjust button
        $resTabBefore = $this->app->handle(
            new Request('GET', '/financial-report', query: array_merge($baseQuery, ['tab' => 'reservations'])),
            $session
        );
        $this->assertSame(200, $resTabBefore->getStatusCode());
        $retRowHtml = $this->extractReservationRowHtml($resTabBefore->getBody(), 'res-abnb-ret-1');
        if (preg_match('/hx-get="([^"]+)"/', $retRowHtml, $hxGetMatches) !== 1) {
            self::fail('Expected hx-get attribute on Adjust button for res-abnb-ret-1.');
        }
        $hxGetUrl = html_entity_decode($hxGetMatches[1], ENT_QUOTES, 'UTF-8');
        $parsedUrl = parse_url($hxGetUrl);
        $this->assertIsArray($parsedUrl);
        $this->assertSame('/reservations/res-abnb-ret-1/adjust-settlement', $parsedUrl['path'] ?? null);
        $rawModalQuery = [];
        parse_str((string) ($parsedUrl['query'] ?? ''), $rawModalQuery);
        /** @var array<string, mixed> $modalQuery */
        $modalQuery = [];
        foreach ($rawModalQuery as $k => $v) {
            $modalQuery[(string) $k] = $v;
        }
        $this->assertSame('financial_report', $modalQuery['return_context'] ?? null);
        $this->assertSame('reservations', $modalQuery['tab'] ?? null);
        $this->assertSame('1606', $modalQuery['property_id'] ?? null);

        // 3. Open the settlement adjustment modal via HTMX GET
        $modalResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/reservations/res-abnb-ret-1/adjust-settlement',
                query: $modalQuery,
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );
        $this->assertSame(200, $modalResp->getStatusCode());
        $this->assertStringContainsString('name="return_context" value="financial_report"', $modalResp->getBody());
        $this->assertStringContainsString('name="return_query"', $modalResp->getBody());

        // 4. Submit Full Refund adjustment via HTMX POST with return_context=financial_report
        $postResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-abnb-ret-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'return_context' => 'financial_report',
                    'settlement_mode' => 'full_refund',
                    'reason' => 'Airbnb processed full refund to guest',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );
        $this->assertSame(200, $postResp->getStatusCode());
        $this->assertSame('reservationUpdated', $postResp->getHeaders()['HX-Trigger'] ?? null);
        $this->assertSame('<div id="modal-container" hx-swap-oob="innerHTML"></div>', $postResp->getBody());
        $this->assertStringNotContainsString('drawer-container', $postResp->getBody());

        // 5. Simulate live reload fired by #financial-report-filter-form on reservationUpdated preserving filters
        $reloadedResTab = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/financial-report',
                query: array_merge($baseQuery, ['tab' => 'reservations']),
                server: [
                    'HTTP_HX_REQUEST' => 'true',
                    'HTTP_HX_TARGET' => 'financial-report-content',
                    'HTTP_HX_TRIGGER' => 'financial-report-filter-form',
                ]
            ),
            $session
        );
        $this->assertSame(200, $reloadedResTab->getStatusCode());
        $reloadedBody = $reloadedResTab->getBody();
        // Adjusted row disappeared from Attributed Reservations when retention reached $0
        $this->assertStringNotContainsString('res-abnb-ret-1', $reloadedBody);
        $this->assertStringContainsString('res-active-june-1', $reloadedBody);
        $this->assertStringContainsString('$ 2.400.000 COP', $this->extractElementTextById($reloadedBody, 'reservations-summary-revenue'));
        $this->assertStringContainsString('1 matching reservation', $this->extractElementTextById($reloadedBody, 'reservations-summary-revenue'));
        $this->assertStringContainsString('$ 0 COP', $this->extractElementTextById($reloadedBody, 'reservations-summary-retention'));
        // Active tab hidden input OOB preserved
        $this->assertStringContainsString('id="financial-report-tab-input" value="reservations"', $reloadedBody);

        // 6. Verify Overview P&L + RevPAR recalculated accurately after Full Refund
        $overviewAfter = $this->app->handle(
            new Request('GET', '/financial-report', query: array_merge($baseQuery, ['tab' => 'overview'])),
            $session
        );
        $this->assertSame(200, $overviewAfter->getStatusCode());
        $grossAfter = $this->extractElementTextById($overviewAfter->getBody(), 'card-gross-revenue');
        $this->assertStringContainsString('$ 2.400.000 COP', $grossAfter);
        $this->assertStringContainsString('Policy Retention $ 0', $grossAfter);
        $this->assertStringContainsString('Refunded $ 1.800.000', $grossAfter);
        $this->assertStringContainsString('$ 1.800.000 COP', $this->extractElementTextById($overviewAfter->getBody(), 'card-noi'));
        $this->assertStringContainsString('$ 80.000 COP', $this->extractElementTextById($overviewAfter->getBody(), 'card-revpar'));

        // 7. Verify FONTUR Parafiscal Taxable Base & Contribution remain completely unaffected
        $legalAfter = $this->app->handle(
            new Request('GET', '/financial-report', query: array_merge($baseQuery, ['tab' => 'legal'])),
            $session
        );
        $this->assertSame(200, $legalAfter->getStatusCode());
        $parafiscalAfter = $this->extractElementTextById($legalAfter->getBody(), 'parafiscal-card-1606');
        $this->assertStringContainsString('Parafiscal Taxable Base $ 2.320.000 COP', $parafiscalAfter);
        $this->assertStringContainsString('$ 5.800 COP', $parafiscalAfter);
    }

    public function testEndToEndVoidFromFinancialReportPreservesActiveFiltersZeroesRefundedAndKeepsParafiscalUnchanged(): void
    {
        $this->insertReservation([
            'reservation_uid' => 'res-active-june-1',
            'property_id' => '1606',
            'guest_name' => 'Carlos Active',
            'check_in' => '2026-06-10',
            'check_out' => '2026-06-14',
            'total_price' => 2400000.00,
            'status' => 'confirmed',
            'payment_status' => 'approved',
            'source' => 'bank_transfer',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-abnb-ret-void',
            'property_id' => '1606',
            'guest_name' => 'Elena Voidable',
            'guest_email' => 'airbnb-void@guest.oceanviewflats.com',
            'check_in' => '2026-06-05',
            'check_out' => '2026-06-09',
            'total_price' => 1800000.00,
            'status' => 'cancelled',
            'payment_method_id' => 'airbnb',
            'payment_status' => 'approved',
            'source' => 'airbnb',
            'refunded_amount' => 0.00,
        ]);
        $this->insertExpense('exp-june-clean-1', '1606', 600000.00, '2026-06-14');

        $session = $this->makeSession('superadmin', 2);
        $filteredQuery = [
            'property_id' => '1606',
            'period' => 'custom',
            'date_from' => '2026-06-01',
            'date_to' => '2026-07-01',
            'source' => 'airbnb',
            'search' => 'Elena',
            'tab' => 'reservations',
        ];

        // 1. Filtered Attributed Reservations shows Elena Voidable with Adjust button
        $beforeFiltered = $this->app->handle(
            new Request('GET', '/financial-report', query: $filteredQuery),
            $session
        );
        $this->assertSame(200, $beforeFiltered->getStatusCode());
        $this->assertStringContainsString('res-abnb-ret-void', $beforeFiltered->getBody());
        $this->assertStringContainsString('/reservations/res-abnb-ret-void/adjust-settlement?return_context=financial_report', $beforeFiltered->getBody());

        // 2. Submit Void adjustment via HTMX POST with return_context=financial_report
        $postResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-abnb-ret-void/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'return_context' => 'financial_report',
                    'settlement_mode' => 'void',
                    'reason' => 'Airbnb cancelled before payout; zero funds collected',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );
        $this->assertSame(200, $postResp->getStatusCode());
        $this->assertSame('reservationUpdated', $postResp->getHeaders()['HX-Trigger'] ?? null);
        $this->assertSame('<div id="modal-container" hx-swap-oob="innerHTML"></div>', $postResp->getBody());

        // 3. Reload filtered Financial Report view preserving property, date window, source, search, and tab
        $afterFiltered = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/financial-report',
                query: $filteredQuery,
                server: [
                    'HTTP_HX_REQUEST' => 'true',
                    'HTTP_HX_TARGET' => 'financial-report-content',
                    'HTTP_HX_TRIGGER' => 'financial-report-filter-form',
                ]
            ),
            $session
        );
        $this->assertSame(200, $afterFiltered->getStatusCode());
        $this->assertStringNotContainsString('res-abnb-ret-void', $afterFiltered->getBody());
        $this->assertStringContainsString('No Attributed Reservations match the current filter criteria.', $afterFiltered->getBody());
        // Header CSV export links & tab nav preserve all active filters
        $this->assertStringContainsString('property_id=1606', $afterFiltered->getBody());
        $this->assertStringContainsString('source=airbnb', $afterFiltered->getBody());
        $this->assertStringContainsString('search=Elena', $afterFiltered->getBody());

        // 4. Verify Overview P&L + RevPAR: Gross Revenue = $2,400,000, Policy Retention = $0, Refunded = $0, NOI = $1,800,000, RevPAR = $80,000
        $overviewAfter = $this->app->handle(
            new Request('GET', '/financial-report', query: [
                'property_id' => '1606',
                'period' => 'custom',
                'date_from' => '2026-06-01',
                'date_to' => '2026-07-01',
                'tab' => 'overview',
            ]),
            $session
        );
        $this->assertSame(200, $overviewAfter->getStatusCode());
        $grossAfter = $this->extractElementTextById($overviewAfter->getBody(), 'card-gross-revenue');
        $this->assertStringContainsString('$ 2.400.000 COP', $grossAfter);
        $this->assertStringContainsString('Policy Retention $ 0', $grossAfter);
        $this->assertStringContainsString('Refunded $ 0', $grossAfter);
        $this->assertStringContainsString('$ 1.800.000 COP', $this->extractElementTextById($overviewAfter->getBody(), 'card-noi'));
        $this->assertStringContainsString('$ 80.000 COP', $this->extractElementTextById($overviewAfter->getBody(), 'card-revpar'));

        // 5. Verify FONTUR Parafiscal Taxable Base & Contribution remain completely unaffected
        $legalAfter = $this->app->handle(
            new Request('GET', '/financial-report', query: [
                'property_id' => '1606',
                'period' => 'custom',
                'date_from' => '2026-06-01',
                'date_to' => '2026-07-01',
                'tab' => 'legal',
            ]),
            $session
        );
        $this->assertSame(200, $legalAfter->getStatusCode());
        $parafiscalAfter = $this->extractElementTextById($legalAfter->getBody(), 'parafiscal-card-1606');
        $this->assertStringContainsString('Parafiscal Taxable Base $ 2.320.000 COP', $parafiscalAfter);
        $this->assertStringContainsString('$ 5.800 COP', $parafiscalAfter);
    }

    public function testNonHtmxSubmissionWithFinancialReportContextRedirectsCleanlyAndSanitizesFilters(): void
    {
        $this->insertReservation([
            'reservation_uid' => 'res-nonhtmx-1',
            'property_id' => '1606',
            'guest_name' => 'Guest One',
            'check_in' => '2026-06-05',
            'check_out' => '2026-06-07',
            'total_price' => 900000.00,
            'status' => 'cancelled',
            'payment_method_id' => 'airbnb',
            'payment_status' => 'approved',
            'source' => 'airbnb',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-nonhtmx-2',
            'property_id' => '1606',
            'guest_name' => 'Guest Two',
            'check_in' => '2026-06-08',
            'check_out' => '2026-06-10',
            'total_price' => 1000000.00,
            'status' => 'cancelled',
            'payment_method_id' => 'cash',
            'payment_status' => 'approved',
            'source' => 'cash',
        ]);

        $session = $this->makeSession('admin', 1);

        // Case A: Non-HTMX POST without return_query redirects to /financial-report
        $respPlain = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-nonhtmx-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'return_context' => 'financial_report',
                    'settlement_mode' => 'void',
                    'reason' => 'Non-HTMX plain redirect test',
                ]
            ),
            $session
        );
        $this->assertSame(302, $respPlain->getStatusCode());
        $this->assertSame('/financial-report', $respPlain->getHeaders()['Location'] ?? null);

        // Case B: Non-HTMX POST with return_query preserves allowlisted filters and strips unallowlisted keys
        $respFiltered = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-nonhtmx-2/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'return_context' => 'financial_report',
                    'return_query' => 'property_id=1606&period=custom&date_from=2026-06-01&date_to=2026-07-01&source=direct_manual&tab=reservations&search=Guest&evil=https://attacker.test',
                    'settlement_mode' => 'full_refund',
                    'reason' => 'Non-HTMX filtered redirect test',
                ]
            ),
            $session
        );
        $this->assertSame(302, $respFiltered->getStatusCode());
        $location = (string) ($respFiltered->getHeaders()['Location'] ?? '');
        $this->assertStringStartsWith('/financial-report?', $location);
        $this->assertStringContainsString('property_id=1606', $location);
        $this->assertStringContainsString('period=custom', $location);
        $this->assertStringContainsString('date_from=2026-06-01', $location);
        $this->assertStringContainsString('date_to=2026-07-01', $location);
        $this->assertStringContainsString('source=direct_manual', $location);
        $this->assertStringContainsString('tab=reservations', $location);
        $this->assertStringContainsString('search=Guest', $location);
        $this->assertStringNotContainsString('evil', $location);
        $this->assertStringNotContainsString('attacker.test', $location);
    }

    public function testDefaultDrawerContextContinuesToRefreshDrawerAndReservationsTable(): void
    {
        $this->insertReservation([
            'reservation_uid' => 'res-drawer-htmx-1',
            'property_id' => '1606',
            'guest_name' => 'Drawer Guest HTMX',
            'check_in' => '2026-06-05',
            'check_out' => '2026-06-07',
            'total_price' => 900000.00,
            'status' => 'cancelled',
            'payment_method_id' => 'cash',
            'payment_status' => 'approved',
            'source' => 'cash',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-drawer-redirect-2',
            'property_id' => '1606',
            'guest_name' => 'Drawer Guest Redirect',
            'check_in' => '2026-06-08',
            'check_out' => '2026-06-10',
            'total_price' => 1100000.00,
            'status' => 'cancelled',
            'payment_method_id' => 'cash',
            'payment_status' => 'approved',
            'source' => 'cash',
        ]);

        $session = $this->makeSession('admin', 1);

        // HTMX POST with default return_context ('drawer') closes modal, refreshes drawer OOB, and emits reservationUpdated
        $htmxResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-drawer-htmx-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'settlement_mode' => 'void',
                    'reason' => 'Drawer context HTMX check',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );
        $this->assertSame(200, $htmxResp->getStatusCode());
        $this->assertSame('reservationUpdated', $htmxResp->getHeaders()['HX-Trigger'] ?? null);
        $this->assertStringContainsString('<div id="modal-container" hx-swap-oob="innerHTML"></div>', $htmxResp->getBody());
        $this->assertStringContainsString('<div id="drawer-container" hx-swap-oob="innerHTML">', $htmxResp->getBody());
        $this->assertStringContainsString('Voided &middot; No Payment Collected ($0 Retained)', $htmxResp->getBody());

        // Non-HTMX POST with default return_context redirects to /reservations/{uid}
        $nonHtmxResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-drawer-redirect-2/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'return_context' => 'drawer',
                    'settlement_mode' => 'full_refund',
                    'reason' => 'Drawer context non-HTMX check',
                ]
            ),
            $session
        );
        $this->assertSame(302, $nonHtmxResp->getStatusCode());
        $this->assertSame('/reservations/res-drawer-redirect-2', $nonHtmxResp->getHeaders()['Location'] ?? null);
    }
}
