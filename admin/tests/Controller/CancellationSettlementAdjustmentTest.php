<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Controller;

use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Domain\Fulfillment\InMemoryEmailSender;
use OceanViewFlats\Domain\Payment\InMemoryPaymentGateway;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Full-stack HTTP/HTMX tests for Cancellation Settlement Adjustment (#390 & #391)
 * exercised end-to-end through AdminApp::handle() (middlewares, RBAC, CSRF,
 * ReservationController, ReservationLifecycleEngine, SQLite PDO, Mercado Pago gateway,
 * localized Cancellation Notice emails, FinancialReportEngine, and Views).
 */
final class CancellationSettlementAdjustmentTest extends TestCase
{
    private PDO $pdo;
    private AdminApp $app;
    private InMemoryPaymentGateway $paymentGateway;
    private InMemoryEmailSender $emailSender;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pdo = AdminDatabaseTestHelper::createDatabase();
        $this->seedAdminUsers();
        $this->seedReservations();
        $this->paymentGateway = new InMemoryPaymentGateway();
        $this->emailSender = new InMemoryEmailSender();
        $this->app = AdminApp::createDefault($this->pdo, [
            'financial_report_now' => new \DateTimeImmutable('2026-06-15', new \DateTimeZone('America/Bogota')),
            'payment_gateway' => $this->paymentGateway,
            'email_sender' => $this->emailSender,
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

        // Eligible Mercado Pago stay (#391 unlocked) -> shows Adjust Settlement button and renders 200 modal with MP controls
        $mpDrawer = $this->app->handle(
            new Request('GET', '/reservations/res-mp-canc-1', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(200, $mpDrawer->getStatusCode());
        $this->assertStringContainsString('Policy Retention', $mpDrawer->getBody());
        $this->assertStringContainsString('Adjust Settlement...', $mpDrawer->getBody());
        $this->assertStringContainsString('hx-get="/reservations/res-mp-canc-1/adjust-settlement"', $mpDrawer->getBody());

        $mpModal = $this->app->handle(
            new Request('GET', '/reservations/res-mp-canc-1/adjust-settlement', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(200, $mpModal->getStatusCode());
        $mpModalBody = $mpModal->getBody();
        $this->assertStringContainsString('Verified Gateway Refund Floor', $mpModalBody);
        $this->assertStringContainsString('Ledger-Only / Out-of-Band Adjustment', $mpModalBody);
        $this->assertStringContainsString('No Mercado Pago API Call Will Be Made', $mpModalBody);
        $this->assertStringContainsString('Dispatch Live Gateway Refund via Mercado Pago', $mpModalBody);
        $this->assertStringContainsString('data-action="adjust-gateway-mode"', $mpModalBody);
        $this->assertStringContainsString('Send updated cancellation notice to guest', $mpModalBody);
        $this->assertDoesNotMatchRegularExpression('/\bon(?:click|change|input|submit)\s*=/i', $mpModalBody);
        $this->assertStringNotContainsString('<script', $mpModalBody);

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

    public function testMercadoPagoLiveIncrementalGatewayRefundFloorAndOptInCancellationNotice(): void
    {
        $session = $this->makeSession('admin', 1);

        // Seed existing partial refunds on res-mp-canc-1 (total_price = 1,200,000):
        // - 400,000 verified Mercado Pago gateway refund (mercadopago_refund_id = 'mp-verified-400')
        // - 100,000 ledger-only out-of-band adjustment (mercadopago_refund_id = NULL)
        // - 150,000 rejected row with MP refund ID (must NOT count toward floor)
        $this->pdo->exec("UPDATE reservations SET refunded_amount = 500000.00, payment_status = 'partially_refunded', lang = 'es' WHERE reservation_uid = 'res-mp-canc-1'");
        $this->pdo->exec("
            INSERT INTO reservation_refunds (reservation_uid, mercadopago_refund_id, mercadopago_payment_id, amount, status, reason, source, admin_user_id)
            VALUES
                ('res-mp-canc-1', 'mp-verified-400', 'pay-mp-998877', 400000.00, 'approved', 'Initial MP refund', 'admin_pms', 1),
                ('res-mp-canc-1', NULL, 'pay-mp-998877', 100000.00, 'approved', 'Manual wire credit', 'admin_adjustment', 1),
                ('res-mp-canc-1', 'mp-rejected-150', 'pay-mp-998877', 150000.00, 'rejected', 'Rejected retry', 'admin_pms', 1)
        ");

        // 1. GET modal shows exact Verified Gateway Refund Floor ($400,000 COP) and disables void/policy_retention
        $modalResp = $this->app->handle(
            new Request('GET', '/reservations/res-mp-canc-1/adjust-settlement', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(200, $modalResp->getStatusCode());
        $modalHtml = $modalResp->getBody();
        $this->assertStringContainsString('Verified Gateway Refund Floor', $modalHtml);
        $this->assertStringContainsString('$400,000 COP', $modalHtml);
        $this->assertStringContainsString('Unavailable: cannot mark as Void when verified Mercado Pago Gateway Refunds', $modalHtml);

        // 2. Reject void when verified gateway floor > 0
        $voidResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-mp-canc-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'settlement_mode' => 'void',
                    'reason' => 'Should be rejected by verified floor',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );
        $this->assertSame(422, $voidResp->getStatusCode());
        $this->assertStringContainsString('verified Mercado Pago Gateway Refunds', $voidResp->getBody());
        $this->assertEmpty($this->paymentGateway->getRefundCalls());

        // 3. Reject partial_refund strictly below verified floor (350,000 < 400,000)
        $belowFloorResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-mp-canc-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'settlement_mode' => 'partial_refund',
                    'target_refunded_amount' => '350000',
                    'reason' => 'Below verified floor',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );
        $this->assertSame(422, $belowFloorResp->getStatusCode());
        $this->assertStringContainsString('cannot be less than verified Mercado Pago Gateway Refunds', $belowFloorResp->getBody());
        $this->assertEmpty($this->paymentGateway->getRefundCalls());

        // 4. Execute live incremental Gateway Refund to Full Refund (500,000 -> 1,200,000 => delta +700,000) + opt-in guest email
        $liveResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-mp-canc-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'settlement_mode' => 'full_refund',
                    'dispatch_gateway_refund' => '1',
                    'send_cancellation_email' => '1',
                    'reason' => 'Customer service final refund via Mercado Pago',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );
        $this->assertSame(200, $liveResp->getStatusCode());
        $this->assertSame('reservationUpdated', $liveResp->getHeaders()['HX-Trigger'] ?? null);

        // Verify pre-transaction gateway call: incremental delta 700,000 + deterministic idempotency key
        $gatewayCalls = $this->paymentGateway->getRefundCalls();
        $this->assertCount(1, $gatewayCalls);
        $this->assertSame('pay-mp-998877', $gatewayCalls[0]['paymentId']);
        $this->assertSame(700000.0, $gatewayCalls[0]['amountCop']);
        $this->assertSame('ref_adj_res-mp-canc-1_1200000', $gatewayCalls[0]['idempotencyKey']);

        // Verify persisted reservation and append-only refund row with source = 'admin_pms' and external refund ID
        $resRow = $this->queryOne("SELECT payment_status, refunded_amount FROM reservations WHERE reservation_uid = 'res-mp-canc-1'");
        $this->assertIsArray($resRow);
        $this->assertSame('refunded', $resRow['payment_status']);
        $this->assertEquals(1200000.0, (float) $resRow['refunded_amount']);

        $refundRows = $this->queryAll("SELECT amount, status, source, mercadopago_refund_id FROM reservation_refunds WHERE reservation_uid = 'res-mp-canc-1' ORDER BY id ASC");
        $this->assertCount(4, $refundRows);
        $this->assertEquals(700000.0, (float) $refundRows[3]['amount']);
        $this->assertSame('approved', $refundRows[3]['status']);
        $this->assertSame('admin_pms', $refundRows[3]['source']);
        $this->assertNotEmpty($refundRows[3]['mercadopago_refund_id']);

        // Verify localized Spanish guest Cancellation Notice + individual host notices to eligible active Admin Users (excluding viewer)
        $sentEmails = $this->emailSender->getSentMessages();
        $this->assertCount(4, $sentEmails);
        $this->assertSame('laura@example.com', $sentEmails[0]['to']);
        $this->assertStringContainsString('1.200.000', $sentEmails[0]['htmlBody']);
        $this->assertStringContainsString('$ 0 COP', $sentEmails[0]['htmlBody']);

        $hostRecipients = array_map(static fn (array $m): string => $m['to'], array_slice($sentEmails, 1));
        $this->assertSame(
            ['admin@oceanviewflats.com', 'superadmin@oceanviewflats.com', 'manager@oceanviewflats.com'],
            $hostRecipients
        );
        foreach (array_slice($sentEmails, 1) as $hostEmail) {
            $this->assertStringContainsString('Cancellation Settlement Adjusted:', $hostEmail['subject']);
            $this->assertStringContainsString('l****@example.com', $hostEmail['htmlBody']);
            $this->assertStringNotContainsString('laura@example.com', $hostEmail['htmlBody']);
            $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/res-mp-canc-1', $hostEmail['htmlBody']);
            $this->assertStringNotContainsString('099887#', $hostEmail['htmlBody']);
        }

        // Verify audit logs contain both settlement adjustment and cancellation_email_sent with masked recipient & trigger
        $emailAudit = $this->queryOne("SELECT payload_after FROM admin_audit_logs WHERE entity_id = 'res-mp-canc-1' AND action = 'cancellation_email_sent'");
        $this->assertIsArray($emailAudit);
        $emailAuditJson = (string) $emailAudit['payload_after'];
        $this->assertStringContainsString('cancellation_settlement_adjustment', $emailAuditJson);
        $this->assertStringNotContainsString('laura@example.com', $emailAuditJson);
        $emailAuditPayload = json_decode($emailAuditJson, true);
        $this->assertIsArray($emailAuditPayload);
        $this->assertSame('l****@example.com', $emailAuditPayload['recipient'] ?? null);
    }

    public function testMercadoPagoLiveGatewayFailureReturns422ModalAndLeavesDatabaseUnmutated(): void
    {
        $session = $this->makeSession('admin', 1);
        $this->paymentGateway->simulateRefundFailure('Mercado Pago service unavailable');

        $resp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-mp-canc-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'settlement_mode' => 'full_refund',
                    'dispatch_gateway_refund' => '1',
                    'send_cancellation_email' => '1',
                    'reason' => 'Live refund during outage',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );

        $this->assertSame(422, $resp->getStatusCode());
        $this->assertStringContainsString('Settlement Adjustment Rejected', $resp->getBody());
        $this->assertStringContainsString('Mercado Pago', $resp->getBody());

        // Verify SQLite DB and email sender remain completely untouched
        $resRow = $this->queryOne("SELECT payment_status, refunded_amount, notes FROM reservations WHERE reservation_uid = 'res-mp-canc-1'");
        $this->assertIsArray($resRow);
        $this->assertSame('approved', $resRow['payment_status']);
        $this->assertEquals(0.0, (float) $resRow['refunded_amount']);
        $this->assertNull($resRow['notes']);
        $this->assertEmpty($this->queryAll("SELECT * FROM reservation_refunds WHERE reservation_uid = 'res-mp-canc-1'"));
        $this->assertEmpty($this->queryAll("SELECT * FROM admin_audit_logs WHERE entity_id = 'res-mp-canc-1'"));
        $this->assertSame(0, $this->emailSender->count());
    }

    public function testMercadoPagoLedgerOnlyAdjustmentMakesZeroGatewayCallsAndSendsNoDefaultEmail(): void
    {
        $session = $this->makeSession('admin', 1);

        $resp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-mp-canc-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'settlement_mode' => 'partial_refund',
                    'target_refunded_amount' => '450000',
                    'dispatch_gateway_refund' => '0',
                    'reason' => 'Refunded via Mercado Pago dashboard out of band',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );

        $this->assertSame(200, $resp->getStatusCode());
        $this->assertEmpty($this->paymentGateway->getRefundCalls());
        // Zero guest emails dispatched (guest notice unchecked), while eligible active admins receive host settlement notice
        $sentRecipients = array_map(static fn (array $m): string => $m['to'], $this->emailSender->getSentMessages());
        $this->assertNotContains('laura@example.com', $sentRecipients);
        $this->assertSame(
            ['admin@oceanviewflats.com', 'superadmin@oceanviewflats.com', 'manager@oceanviewflats.com'],
            $sentRecipients
        );

        $refundRows = $this->queryAll("SELECT amount, status, source, mercadopago_refund_id, mercadopago_payment_id FROM reservation_refunds WHERE reservation_uid = 'res-mp-canc-1'");
        $this->assertCount(1, $refundRows);
        $this->assertEquals(450000.0, (float) $refundRows[0]['amount']);
        $this->assertSame('approved', $refundRows[0]['status']);
        $this->assertSame('admin_adjustment', $refundRows[0]['source']);
        $this->assertNull($refundRows[0]['mercadopago_refund_id']);
        $this->assertSame('pay-mp-998877', $refundRows[0]['mercadopago_payment_id']);
    }

    public function testGuestCancellationNoticeCheckboxDisabledAndServerSideSuppressedForPiiPlaceholderAndVoid(): void
    {
        $session = $this->makeSession('admin', 1);

        // 1. UI Check: PII-redacted stay disables checkbox permanently
        $redactedModal = $this->app->handle(
            new Request('GET', '/reservations/res-redacted-canc-1/adjust-settlement', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(200, $redactedModal->getStatusCode());
        $this->assertSame(1, preg_match('/<input[^>]*id="adjust-send-cancellation-email"[^>]*>/s', $redactedModal->getBody(), $redactedMatch));
        $this->assertMatchesRegularExpression('/\sdisabled(?=[\s>\/])/', $redactedMatch[0] ?? '');
        $this->assertStringContainsString('data-permanently-disabled="1"', $redactedMatch[0] ?? '');

        // 2. UI Check: Placeholder Airbnb email disables checkbox permanently
        $abnbModal = $this->app->handle(
            new Request('GET', '/reservations/res-abnb-canc-1/adjust-settlement', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(200, $abnbModal->getStatusCode());
        $this->assertSame(1, preg_match('/<input[^>]*id="adjust-send-cancellation-email"[^>]*>/s', $abnbModal->getBody(), $abnbMatch));
        $this->assertMatchesRegularExpression('/\sdisabled(?=[\s>\/])/', $abnbMatch[0] ?? '');
        $this->assertStringContainsString('data-permanently-disabled="1"', $abnbMatch[0] ?? '');

        // 3. UI Check: Eligible direct stay has checkbox unchecked by default and enabled
        $mpModal = $this->app->handle(
            new Request('GET', '/reservations/res-mp-canc-1/adjust-settlement', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(200, $mpModal->getStatusCode());
        $this->assertSame(1, preg_match('/<input[^>]*id="adjust-send-cancellation-email"[^>]*>/s', $mpModal->getBody(), $mpMatch));
        $this->assertDoesNotMatchRegularExpression('/\schecked(?=[\s>\/])/', $mpMatch[0] ?? '');
        $this->assertDoesNotMatchRegularExpression('/\sdisabled(?=[\s>\/])/', $mpMatch[0] ?? '');
        $this->assertStringContainsString('data-permanently-disabled="0"', $mpMatch[0] ?? '');

        // 4. Server-side suppression even when send_cancellation_email=1 is forged in POST:
        //    (a) PII-redacted stay
        $r1 = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-redacted-canc-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'settlement_mode' => 'full_refund',
                    'send_cancellation_email' => '1',
                    'reason' => 'Redacted stay refund',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );
        $this->assertSame(200, $r1->getStatusCode());

        //    (b) Placeholder email stay
        $r2 = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-abnb-canc-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'settlement_mode' => 'full_refund',
                    'send_cancellation_email' => '1',
                    'reason' => 'Placeholder email stay refund',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );
        $this->assertSame(200, $r2->getStatusCode());

        //    (c) Void settlement mode on stay with real guest email
        $r3 = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/reservations/res-mp-canc-1/adjust-settlement',
                post: [
                    'csrf_token' => $session['csrf_token'],
                    'settlement_mode' => 'void',
                    'dispatch_gateway_refund' => '0',
                    'send_cancellation_email' => '1',
                    'reason' => 'Void mode suppresses notice',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );
        $this->assertSame(200, $r3->getStatusCode());

        // Zero guest emails must have been dispatched across all three suppressed cases (host notices only to eligible admins)
        $sentRecipients = array_map(static fn (array $m): string => $m['to'], $this->emailSender->getSentMessages());
        $this->assertNotContains('redacted@oceanviewflats.local', $sentRecipients);
        $this->assertNotContains('airbnb-elena@guest.oceanviewflats.com', $sentRecipients);
        $this->assertNotContains('laura@example.com', $sentRecipients);
        $this->assertNotContains('viewer@oceanviewflats.com', $sentRecipients);
        $this->assertCount(9, $sentRecipients);
        $this->assertEmpty($this->queryAll("SELECT * FROM admin_audit_logs WHERE action = 'cancellation_email_sent'"));
    }

    public function testFullyGatewayRefundedStayRendersCleanReadOnlyModalWithoutInvalidPartialRange(): void
    {
        $session = $this->makeSession('admin', 1);

        // Seed 100% verified Mercado Pago gateway refund on res-mp-canc-1 (total_price = 1,200,000)
        $this->pdo->exec("UPDATE reservations SET refunded_amount = 1200000.00, payment_status = 'refunded' WHERE reservation_uid = 'res-mp-canc-1'");
        $this->pdo->exec("
            INSERT INTO reservation_refunds (reservation_uid, mercadopago_refund_id, mercadopago_payment_id, amount, status, reason, source, admin_user_id)
            VALUES ('res-mp-canc-1', 'mp-full-1200', 'pay-mp-998877', 1200000.00, 'approved', 'Full MP gateway refund', 'admin_pms', 1)
        ");

        $modalResp = $this->app->handle(
            new Request('GET', '/reservations/res-mp-canc-1/adjust-settlement', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(200, $modalResp->getStatusCode());
        $html = $modalResp->getBody();

        // Clear read-only notice explaining 100% Quote has been refunded via Mercado Pago
        $this->assertStringContainsString('id="adjust-fully-gateway-refunded-notice"', $html);
        $this->assertStringContainsString('100% of Quote Already Refunded via Mercado Pago', $html);

        // Must NOT render an impossible min > max partial-refund input
        $this->assertStringNotContainsString('id="adjust-partial-refund-amount"', $html);
        $this->assertStringNotContainsString('Must be between $1,200,000 and $1,199,999', $html);

        // All settlement mode radios must be disabled and none selected as an invalid default
        foreach (['full_refund', 'partial_refund', 'policy_retention', 'void'] as $mode) {
            $this->assertSame(
                1,
                preg_match('/<input[^>]*name="settlement_mode"[^>]*value="' . preg_quote($mode, '/') . '"[^>]*>/s', $html, $match),
                "Expected radio input for mode {$mode}"
            );
            $this->assertMatchesRegularExpression('/\sdisabled(?=[\s>\/])/', $match[0] ?? '', "Expected {$mode} radio to be disabled");
            $this->assertDoesNotMatchRegularExpression('/\schecked(?=[\s>\/])/', $match[0] ?? '', "Expected {$mode} radio NOT to be checked");
        }

        // Submit button must be disabled cleanly
        $this->assertSame(1, preg_match('/<button[^>]*id="adjust-settlement-submit"[^>]*>/s', $html, $submitMatch));
        $this->assertMatchesRegularExpression('/\sdisabled(?=[\s>\/])/', $submitMatch[0] ?? '');
    }
}
