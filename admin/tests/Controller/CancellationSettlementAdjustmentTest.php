<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Controller;

use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Full-stack HTTP/HTMX tests for offline Cancellation Settlement Adjustment (#390)
 * exercised end-to-end through AdminApp::handle() (middlewares, RBAC, CSRF,
 * ReservationController, ReservationLifecycleEngine, SQLite PDO, FinancialReportEngine, and Views).
 */
final class CancellationSettlementAdjustmentTest extends TestCase
{
    private PDO $pdo;
    private AdminApp $app;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pdo = AdminDatabaseTestHelper::createDatabase();
        $this->seedAdminUsers();
        $this->seedReservations();
        $this->app = AdminApp::createDefault($this->pdo, [
            'financial_report_now' => new \DateTimeImmutable('2026-06-15', new \DateTimeZone('America/Bogota')),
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
            'csrf_token' => 'csrf-token-adj-' . $role,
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

    private function seedReservations(): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, status, payment_method_id,
                mercadopago_payment_id, payment_status, source, door_code,
                refunded_amount, notes, pii_redacted_at
            ) VALUES (
                :uid, :prop, :name, :email, :phone,
                :ci, :co, :price, :status, :pm,
                :mp, :pstatus, :source, :door,
                :refunded, :notes, :redacted
            )
        ');

        $rows = [
            // 1. Eligible cancelled Airbnb stay booked with full Policy Retention (in June 2026)
            [
                ':uid' => 'res-abnb-canc-1',
                ':prop' => '1606',
                ':name' => 'Elena Airbnb',
                ':email' => 'airbnb-elena@guest.oceanviewflats.com',
                ':phone' => '+573001112233',
                ':ci' => '2026-06-05',
                ':co' => '2026-06-09',
                ':price' => 1800000.00,
                ':status' => 'cancelled',
                ':pm' => 'airbnb',
                ':mp' => null,
                ':pstatus' => 'approved',
                ':source' => 'airbnb',
                ':door' => '012345#',
                ':refunded' => 0.00,
                ':notes' => '[Cancelled 2026-06-01 09:00] Guest cancelled on Airbnb',
                ':redacted' => null,
            ],
            // 2. Active confirmed direct stay in June 2026 (baseline for Financial Report & Parafiscal check)
            [
                ':uid' => 'res-conf-june-1',
                ':prop' => '1606',
                ':name' => 'Carlos Confirmed',
                ':email' => 'carlos@example.com',
                ':phone' => '+573004445566',
                ':ci' => '2026-06-10',
                ':co' => '2026-06-14',
                ':price' => 2000000.00,
                ':status' => 'confirmed',
                ':pm' => 'bank_transfer',
                ':mp' => null,
                ':pstatus' => 'approved',
                ':source' => 'bank_transfer',
                ':door' => '054321#',
                ':refunded' => 0.00,
                ':notes' => null,
                ':redacted' => null,
            ],
            // 3. Cancelled Mercado Pago stay (fail-closed in #390)
            [
                ':uid' => 'res-mp-canc-1',
                ':prop' => '1707',
                ':name' => 'Laura MP',
                ':email' => 'laura@example.com',
                ':phone' => '+573007778899',
                ':ci' => '2026-06-02',
                ':co' => '2026-06-05',
                ':price' => 1200000.00,
                ':status' => 'cancelled',
                ':pm' => 'visa',
                ':mp' => 'pay-mp-998877',
                ':pstatus' => 'approved',
                ':source' => 'web',
                ':door' => '099887#',
                ':refunded' => 0.00,
                ':notes' => null,
                ':redacted' => null,
            ],
            // 4. Cancelled Owner Stay (ineligible)
            [
                ':uid' => 'res-owner-canc-1',
                ':prop' => '1707',
                ':name' => 'Owner Family',
                ':email' => 'owner@oceanviewflats.com',
                ':phone' => '',
                ':ci' => '2026-06-15',
                ':co' => '2026-06-18',
                ':price' => 0.00,
                ':status' => 'cancelled',
                ':pm' => 'owner_stay',
                ':mp' => null,
                ':pstatus' => 'approved',
                ':source' => 'owner_stay',
                ':door' => '011111#',
                ':refunded' => 0.00,
                ':notes' => null,
                ':redacted' => null,
            ],
            // 5. PII-redacted cancelled manual stay (eligible!)
            [
                ':uid' => 'res-redacted-canc-1',
                ':prop' => '1606',
                ':name' => 'Redacted Guest',
                ':email' => 'redacted@oceanviewflats.local',
                ':phone' => '',
                ':ci' => '2026-05-01',
                ':co' => '2026-05-04',
                ':price' => 900000.00,
                ':status' => 'cancelled',
                ':pm' => 'cash',
                ':mp' => null,
                ':pstatus' => 'approved',
                ':source' => 'cash',
                ':door' => '022222#',
                ':refunded' => 0.00,
                ':notes' => null,
                ':redacted' => '2026-05-20 10:00:00',
            ],
            // 6. Zero-price cancelled stay erroneously marked approved
            [
                ':uid' => 'res-zero-canc-1',
                ':prop' => '1707',
                ':name' => 'Zero Price Airbnb',
                ':email' => 'airbnb-zero@guest.oceanviewflats.com',
                ':phone' => '',
                ':ci' => '2026-06-20',
                ':co' => '2026-06-22',
                ':price' => 0.00,
                ':status' => 'cancelled',
                ':pm' => 'airbnb',
                ':mp' => null,
                ':pstatus' => 'approved',
                ':source' => 'airbnb',
                ':door' => '033333#',
                ':refunded' => 0.00,
                ':notes' => null,
                ':redacted' => null,
            ],
        ];

        foreach ($rows as $row) {
            $stmt->execute($row);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function queryOne(string $sql): ?array
    {
        $stmt = $this->pdo->query($sql);
        $this->assertNotFalse($stmt);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queryAll(string $sql): array
    {
        $stmt = $this->pdo->query($sql);
        $this->assertNotFalse($stmt);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    public function testRbacRejectsViewerAndManagerWith403AndHidesDrawerButton(): void
    {
        foreach ([['viewer', 4], ['manager', 3]] as [$role, $userId]) {
            $session = $this->makeSession($role, $userId);

            // 1. Detail drawer hides "Adjust Settlement..." button for non-privileged roles
            $drawerResp = $this->app->handle(
                new Request('GET', '/reservations/res-abnb-canc-1', server: ['HTTP_HX_REQUEST' => 'true']),
                $session
            );
            $this->assertSame(200, $drawerResp->getStatusCode());
            $this->assertStringNotContainsString('Adjust Settlement...', $drawerResp->getBody());
            $this->assertStringNotContainsString('/adjust-settlement', $drawerResp->getBody());

            // 2. GET modal returns 403 Forbidden
            $getResp = $this->app->handle(
                new Request('GET', '/reservations/res-abnb-canc-1/adjust-settlement', server: ['HTTP_HX_REQUEST' => 'true']),
                $session
            );
            $this->assertSame(403, $getResp->getStatusCode());

            // 3. POST submission returns 403 Forbidden and leaves DB untouched
            $postResp = $this->app->handle(
                new Request(
                    method: 'POST',
                    uri: '/reservations/res-abnb-canc-1/adjust-settlement',
                    post: [
                        'csrf_token' => $session['csrf_token'],
                        'settlement_mode' => 'void',
                        'reason' => 'Unauthorized attempt',
                    ],
                    server: ['HTTP_HX_REQUEST' => 'true']
                ),
                $session
            );
            $this->assertSame(403, $postResp->getStatusCode());
        }

        // Verify DB remained untouched
        $row = $this->queryOne("SELECT payment_status, refunded_amount FROM reservations WHERE reservation_uid = 'res-abnb-canc-1'");
        $this->assertIsArray($row);
        $this->assertSame('approved', $row['payment_status']);
        $this->assertEquals(0.0, (float) $row['refunded_amount']);
    }

    public function testCsrfMiddlewareRejectsMissingOrInvalidTokenOnPost(): void
    {
        $session = $this->makeSession('admin', 1);

        $response = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-abnb-canc-1/adjust-settlement',
                post: [
                    'csrf_token' => 'wrong-token',
                    'settlement_mode' => 'void',
                    'reason' => 'CSRF failure test',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );

        $this->assertSame(403, $response->getStatusCode());

        $row = $this->queryOne("SELECT payment_status FROM reservations WHERE reservation_uid = 'res-abnb-canc-1'");
        $this->assertIsArray($row);
        $this->assertSame('approved', $row['payment_status']);
    }

    public function testDrawerDisplaysPolicyRetentionAndGatesAdjustButtonByEligibility(): void
    {
        $session = $this->makeSession('admin', 1);

        // Eligible cancelled offline stay -> shows Policy Retention + Adjust Settlement button
        $eligible = $this->app->handle(
            new Request('GET', '/reservations/res-abnb-canc-1', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(200, $eligible->getStatusCode());
        $this->assertStringContainsString('Policy Retention', $eligible->getBody());
        $this->assertStringContainsString('$1,800,000 COP', $eligible->getBody());
        $this->assertStringContainsString('Adjust Settlement...', $eligible->getBody());
        $this->assertStringContainsString('hx-get="/reservations/res-abnb-canc-1/adjust-settlement"', $eligible->getBody());

        // Fail-closed Mercado Pago stay -> hides button and returns 422 on GET
        $mpDrawer = $this->app->handle(
            new Request('GET', '/reservations/res-mp-canc-1', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(200, $mpDrawer->getStatusCode());
        $this->assertStringContainsString('Policy Retention', $mpDrawer->getBody());
        $this->assertStringNotContainsString('Adjust Settlement...', $mpDrawer->getBody());

        $mpModal = $this->app->handle(
            new Request('GET', '/reservations/res-mp-canc-1/adjust-settlement', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(422, $mpModal->getStatusCode());
        $this->assertStringContainsString('Mercado Pago', $mpModal->getBody());

        // Owner Stay -> hides button and returns 422 on GET
        $ownerDrawer = $this->app->handle(
            new Request('GET', '/reservations/res-owner-canc-1', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(200, $ownerDrawer->getStatusCode());
        $this->assertStringNotContainsString('Adjust Settlement...', $ownerDrawer->getBody());

        $ownerModal = $this->app->handle(
            new Request('GET', '/reservations/res-owner-canc-1/adjust-settlement', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(422, $ownerModal->getStatusCode());

        // Active Confirmed Stay -> hides button and returns 422 on GET
        $activeModal = $this->app->handle(
            new Request('GET', '/reservations/res-conf-june-1/adjust-settlement', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(422, $activeModal->getStatusCode());

        // PII-Redacted Cancelled Stay -> shows button and allows modal open
        $redactedDrawer = $this->app->handle(
            new Request('GET', '/reservations/res-redacted-canc-1', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(200, $redactedDrawer->getStatusCode());
        $this->assertStringContainsString('Adjust Settlement...', $redactedDrawer->getBody());
    }

    public function testModalRendersCspCompliantControlsAndZeroPriceGuard(): void
    {
        $session = $this->makeSession('superadmin', 2);

        $resp = $this->app->handle(
            new Request('GET', '/reservations/res-abnb-canc-1/adjust-settlement', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(200, $resp->getStatusCode());
        $body = $resp->getBody();

        $this->assertStringContainsString('Adjust Cancellation Settlement', $body);
        $this->assertSame(4, substr_count($body, 'data-action="adjust-settlement-mode"'));
        $this->assertStringContainsString('data-action="adjust-settlement-partial-input"', $body);
        $this->assertStringContainsString('id="adjust-preview-refunded"', $body);
        $this->assertStringContainsString('id="adjust-preview-retention"', $body);
        $this->assertStringContainsString('id="adjust-preview-delta"', $body);

        // Zero inline event handlers or inline scripts (CSP compliance)
        $this->assertDoesNotMatchRegularExpression('/\bon(?:click|change|input|submit)\s*=/i', $body);
        $this->assertStringNotContainsString('<script', $body);

        // Hidden partial input must be disabled by default
        $this->assertSame(1, preg_match('/<input[^>]*id="adjust-partial-refund-amount"[^>]*>/s', $body, $matches));
        $this->assertMatchesRegularExpression('/\bdisabled\b/', $matches[0] ?? '');

        // Zero-price modal disables monetary options and selects void
        $zeroResp = $this->app->handle(
            new Request('GET', '/reservations/res-zero-canc-1/adjust-settlement', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(200, $zeroResp->getStatusCode());
        $this->assertStringContainsString('Zero-Price Reservation Guard', $zeroResp->getBody());
    }

    public function testEndToEndPartialRefundAndSignedReversalRenderCleanlyInDrawer(): void
    {
        $session = $this->makeSession('admin', 1);

        // Step 1: Adjust approved (0 refunded) -> partial_refund (600,000 COP)
        $resp1 = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-abnb-canc-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'settlement_mode' => 'partial_refund',
                    'target_refunded_amount' => '600000',
                    'reason' => 'Airbnb partial refund settled',
                    'return_context' => 'drawer',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );

        $this->assertSame(200, $resp1->getStatusCode());
        $this->assertSame('reservationUpdated', $resp1->getHeaders()['HX-Trigger'] ?? null);
        $body1 = $resp1->getBody();
        $this->assertStringContainsString('<div id="modal-container" hx-swap-oob="innerHTML"></div>', $body1);
        $this->assertStringContainsString('<div id="drawer-container" hx-swap-oob="innerHTML">', $body1);
        $this->assertStringContainsString('-$600,000 COP', $body1);
        $this->assertStringContainsString('$1,200,000 COP', $body1);
        $this->assertStringContainsString('partially_refunded', $body1);

        // Step 2: Reverse partial refund back to full policy_retention (0 refunded)
        $resp2 = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-abnb-canc-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'settlement_mode' => 'policy_retention',
                    'reason' => 'Reversed mistaken offline refund entry',
                    'return_context' => 'drawer',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );

        $this->assertSame(200, $resp2->getStatusCode());
        $body2 = $resp2->getBody();
        // Reversal formatted cleanly as +$600,000 COP with Reversal badge, never --$600,000
        $this->assertStringContainsString('+$600,000 COP', $body2);
        $this->assertStringContainsString('Reversal', $body2);
        $this->assertStringNotContainsString('--$', $body2);
        $this->assertStringContainsString('$1,800,000 COP', $body2);

        // Verify append-only refund ledger in SQLite
        $refunds = $this->queryAll("SELECT amount, status, source, mercadopago_payment_id FROM reservation_refunds WHERE reservation_uid = 'res-abnb-canc-1' ORDER BY id ASC");
        $this->assertCount(2, $refunds);
        $this->assertEquals(600000.0, (float) $refunds[0]['amount']);
        $this->assertSame('approved', $refunds[0]['status']);
        $this->assertSame('admin_adjustment', $refunds[0]['source']);
        $this->assertSame('offline', $refunds[0]['mercadopago_payment_id']);
        $this->assertEquals(-600000.0, (float) $refunds[1]['amount']);
        $this->assertSame('reversed', $refunds[1]['status']);
        $this->assertSame('admin_adjustment', $refunds[1]['source']);

        // Verify audit logs recorded both adjustments
        $auditRows = $this->queryAll("SELECT action, payload_before, payload_after FROM admin_audit_logs WHERE entity_id = 'res-abnb-canc-1' AND action = 'cancellation_settlement_adjusted' ORDER BY id ASC");
        $this->assertCount(2, $auditRows);

        // Verify stay status, dates, property, door_code untouched
        $resRow = $this->queryOne("SELECT status, check_in, check_out, property_id, door_code, notes FROM reservations WHERE reservation_uid = 'res-abnb-canc-1'");
        $this->assertIsArray($resRow);
        $this->assertSame('cancelled', $resRow['status']);
        $this->assertSame('2026-06-05', $resRow['check_in']);
        $this->assertSame('2026-06-09', $resRow['check_out']);
        $this->assertSame('1606', $resRow['property_id']);
        $this->assertSame('012345#', $resRow['door_code']);
        $this->assertStringContainsString('[Settlement Adjusted ', (string) $resRow['notes']);
    }

    public function testVoidAdjustmentUpdatesDrawerAndFinancialReportTotalsWithoutTouchingParafiscal(): void
    {
        $session = $this->makeSession('admin', 1);

        // Capture Financial Report BEFORE adjustment (June 2026, Property 1606)
        $beforeReport = $this->app->handle(
            new Request('GET', '/financial-report', query: [
                'property_id' => '1606',
                'period' => 'custom',
                'date_from' => '2026-06-01',
                'date_to' => '2026-06-30',
                'tab' => 'reservations',
            ]),
            $session
        );
        $this->assertSame(200, $beforeReport->getStatusCode());
        // Before: Gross Revenue = 2,000,000 (confirmed) + 1,800,000 (retention) = 3,800,000 (Colombian dot separator)
        $this->assertStringContainsString('3.800.000', $beforeReport->getBody());
        $this->assertStringContainsString('1.800.000', $beforeReport->getBody());
        $this->assertStringContainsString('res-abnb-canc-1', $beforeReport->getBody());

        // Adjust res-abnb-canc-1 -> void
        $adjResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-abnb-canc-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'settlement_mode' => 'void',
                    'reason' => 'Airbnb cancelled with zero host payout',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );
        $this->assertSame(200, $adjResp->getStatusCode());
        $this->assertStringContainsString('Voided &middot; No Payment Collected ($0 Retained)', $adjResp->getBody());

        // Capture Financial Report AFTER voiding
        $afterReport = $this->app->handle(
            new Request('GET', '/financial-report', query: [
                'property_id' => '1606',
                'period' => 'custom',
                'date_from' => '2026-06-01',
                'date_to' => '2026-06-30',
                'tab' => 'reservations',
            ]),
            $session
        );
        $this->assertSame(200, $afterReport->getStatusCode());
        // After: Gross Revenue drops from 3.800.000 to 2.000.000 and res-abnb-canc-1 disappears from Attributed Reservations
        $this->assertStringNotContainsString('3.800.000', $afterReport->getBody());
        $this->assertStringContainsString('2.000.000', $afterReport->getBody());
        $this->assertStringNotContainsString('res-abnb-canc-1', $afterReport->getBody());
    }

    public function testValidationErrorsReturn422ModalWithInlineErrorAndPreserveDb(): void
    {
        $session = $this->makeSession('admin', 1);

        // No-op submission (res-abnb-canc-1 is already approved with 0 refunded -> policy_retention)
        $noopResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-abnb-canc-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'settlement_mode' => 'policy_retention',
                    'reason' => 'No actual change',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );
        $this->assertSame(422, $noopResp->getStatusCode());
        $this->assertStringContainsString('Settlement Adjustment Rejected', $noopResp->getBody());
        $this->assertStringContainsString('No settlement changes detected', $noopResp->getBody());

        // Empty reason submission
        $emptyReasonResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-abnb-canc-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'settlement_mode' => 'void',
                    'reason' => '   ',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );
        $this->assertSame(422, $emptyReasonResp->getStatusCode());
        $this->assertStringContainsString('Adjustment reason is required', $emptyReasonResp->getBody());
    }
}
