<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Http\Response;
use OceanViewFlats\Admin\Repository\AdminCalendarBlockRepository;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Domain\Reservation\ChannelBlock;
use OceanViewFlats\Domain\Reservation\InMemoryChannelBlockSource;
use OceanViewFlats\Domain\Reservation\PdoMaintenanceBlockRepository;
use OceanViewFlats\Domain\Reservation\PdoReservationRepository;
use OceanViewFlats\Domain\Reservation\ReservationLedger;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Full-kernel in-process HTTP integration tests for Ticket #404:
 * Vacant-Night click & drag-to-create workflow — server-rendered cell occupancy
 * & turnover attributes, 4-role RBAC gating (viewer read-only vs manager/admin/superadmin),
 * pre-filled HTMX creation modals (/reservations/new & /calendar-blocks/new),
 * and strict CSP compliance.
 */
final class ReservationCalendarVacantNightSelectionTest extends TestCase
{
    private PDO $pdo;
    private DateTimeImmutable $fixedNow;
    private InMemoryChannelBlockSource $channelBlockSource;
    private PdoReservationRepository $reservationRepo;
    private PdoMaintenanceBlockRepository $maintenanceBlockRepo;
    private ReservationLedger $ledger;
    private AdminApp $app;

    /** @var array<string, mixed> */
    private array $baseSession;

    protected function setUp(): void
    {
        $this->pdo = AdminDatabaseTestHelper::createDatabaseWithDefaultAdmin();
        $this->fixedNow = new DateTimeImmutable('2026-05-15 14:00:00', new DateTimeZone('America/Bogota'));

        $this->reservationRepo = new PdoReservationRepository($this->pdo);
        $this->maintenanceBlockRepo = new PdoMaintenanceBlockRepository($this->pdo);
        $this->channelBlockSource = new InMemoryChannelBlockSource();
        $this->ledger = new ReservationLedger(
            repository: $this->reservationRepo,
            channelBlockSource: $this->channelBlockSource,
            maintenanceBlockSource: $this->maintenanceBlockRepo
        );

        $this->app = AdminApp::createDefault($this->pdo, [
            'reservation_repository' => $this->reservationRepo,
            'maintenance_block_repository' => $this->maintenanceBlockRepo,
            'ledger' => $this->ledger,
            'calendar_now' => $this->fixedNow,
        ]);

        $this->baseSession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Admin Operator',
            'admin_user_email' => 'admin@oceanviewflats.com',
            'admin_user_role' => 'admin',
            'csrf_token' => 'test-csrf-token-404',
        ];
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $server
     */
    private function getCalendar(array $query = [], array $server = [], string $role = 'admin'): Response
    {
        $session = $this->baseSession;
        $session['admin_user_role'] = $role;

        return $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/reservations',
                query: array_merge(['view' => 'calendar', 'month' => '2026-05'], $query),
                server: $server
            ),
            $session
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function insertReservation(array $overrides): void
    {
        $defaults = [
            'reservation_uid' => 'res-404-' . bin2hex(random_bytes(4)),
            'property_id' => '1606',
            'guest_name' => 'Test Guest',
            'guest_email' => 'guest@example.com',
            'guest_phone' => '+573001112233',
            'check_in' => '2026-05-10',
            'check_out' => '2026-05-13',
            'total_price' => 1200000.00,
            'status' => 'confirmed',
            'payment_method_id' => null,
            'source' => 'web',
            'channel_block_uid' => null,
            'external_confirmation_code' => null,
            'registry_completed' => 0,
            'created_at' => $this->toDbTimestamp($this->fixedNow),
        ];

        $row = array_merge($defaults, $overrides);
        $stmt = $this->pdo->prepare(
            'INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, status, payment_method_id,
                source, channel_block_uid, external_confirmation_code, registry_completed, created_at
            ) VALUES (
                :reservation_uid, :property_id, :guest_name, :guest_email, :guest_phone,
                :check_in, :check_out, :total_price, :status, :payment_method_id,
                :source, :channel_block_uid, :external_confirmation_code, :registry_completed, :created_at
            )'
        );
        $stmt->execute($row);
    }

    private function insertMaintenanceBlock(
        string $propertyId,
        string $startDate,
        string $endDate,
        string $reason
    ): int {
        $repo = new AdminCalendarBlockRepository($this->pdo);
        return $repo->createBlock($propertyId, $startDate, $endDate, $reason, 1);
    }

    private function toDbTimestamp(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }

    private function extractCellTag(string $html, string $propertyId, string $date): string
    {
        $pattern = sprintf(
            '/<div\s+data-calendar-cell="true"\s+data-property-id="%s"\s+data-date="%s"[^>]*>/s',
            preg_quote($propertyId, '/'),
            preg_quote($date, '/')
        );
        $matched = preg_match($pattern, $html, $matches);
        $this->assertSame(1, $matched, "Expected cell tag for Property {$propertyId} on {$date}.");

        return $matches[0];
    }

    public function testCellOccupancyTurnoverAndSelectableAttributesAcrossAllEntityTypes(): void
    {
        // 1. Prior-month stay checking out on May 1 (morning stub on day 1; afternoon vacant!)
        $this->insertReservation([
            'reservation_uid' => 'res-404-stub',
            'property_id' => '1606',
            'guest_name' => 'April Departure',
            'check_in' => '2026-04-28',
            'check_out' => '2026-05-01',
        ]);

        // 2. Confirmed Reservation [May 4, May 7) -> May 4..6 occupied, May 7 checkout (afternoon vacant)
        $this->insertReservation([
            'reservation_uid' => 'res-404-confirmed',
            'property_id' => '1606',
            'guest_name' => 'Confirmed Guest',
            'check_in' => '2026-05-04',
            'check_out' => '2026-05-07',
        ]);

        // 3. Active Pending Reservation [May 10, May 12) -> May 10..11 occupied, May 12 vacant
        $this->insertReservation([
            'reservation_uid' => 'res-404-pending-active',
            'property_id' => '1606',
            'guest_name' => 'Active Pending',
            'status' => 'pending_payment',
            'payment_method_id' => 'visa',
            'check_in' => '2026-05-10',
            'check_out' => '2026-05-12',
            'created_at' => $this->toDbTimestamp($this->fixedNow->modify('-10 minutes')),
        ]);

        // 4. Expired Pending Reservation [May 13, May 15) -> must remain VACANT & selectable
        $this->insertReservation([
            'reservation_uid' => 'res-404-pending-expired',
            'property_id' => '1606',
            'guest_name' => 'Expired Pending',
            'status' => 'pending_payment',
            'payment_method_id' => 'visa',
            'check_in' => '2026-05-13',
            'check_out' => '2026-05-15',
            'created_at' => $this->toDbTimestamp($this->fixedNow->modify('-2 hours')),
        ]);

        // 5. Cancelled Reservation [May 16, May 18) -> must remain VACANT & selectable
        $this->insertReservation([
            'reservation_uid' => 'res-404-cancelled',
            'property_id' => '1606',
            'guest_name' => 'Cancelled Guest',
            'status' => 'cancelled',
            'check_in' => '2026-05-16',
            'check_out' => '2026-05-18',
        ]);

        // 6. Maintenance Block [May 20, May 23) on 1707 -> May 20..22 occupied, May 23 release date vacant
        $this->insertMaintenanceBlock('1707', '2026-05-20', '2026-05-23', 'Plumbing Upgrade');

        // 7. Un-onboarded Channel Block [May 25, May 28) on 1707 -> May 25..27 occupied, May 28 vacant
        $this->channelBlockSource->addBlock(new ChannelBlock('1707', '2026-05-25', '2026-05-28', 'airbnb'));

        $response = $this->getCalendar(role: 'manager');
        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();

        // Day-1 checkout stub: vacant afternoon half is eligible & carries has-checkout=1
        $may1 = $this->extractCellTag($html, '1606', '2026-05-01');
        $this->assertStringContainsString('data-occupied="0"', $may1);
        $this->assertStringContainsString('data-has-checkout="1"', $may1);
        $this->assertStringContainsString('data-selectable="1"', $may1);
        $this->assertStringContainsString('cursor-crosshair', $may1);

        // Confirmed Reservation [May 4, May 7)
        $may4 = $this->extractCellTag($html, '1606', '2026-05-04');
        $this->assertStringContainsString('data-occupied="1"', $may4);
        $this->assertStringContainsString('data-has-checkin="1"', $may4);
        $this->assertStringContainsString('data-selectable="0"', $may4);
        $this->assertStringNotContainsString('cursor-crosshair', $may4);

        $may6 = $this->extractCellTag($html, '1606', '2026-05-06');
        $this->assertStringContainsString('data-occupied="1"', $may6);
        $this->assertStringContainsString('data-selectable="0"', $may6);

        // May 7 Check-out Date: vacant afternoon half is eligible for same-day Turnover
        $may7 = $this->extractCellTag($html, '1606', '2026-05-07');
        $this->assertStringContainsString('data-occupied="0"', $may7);
        $this->assertStringContainsString('data-has-checkout="1"', $may7);
        $this->assertStringContainsString('data-selectable="1"', $may7);

        // Active Pending Reservation [May 10, May 12) locks May 10..11
        $may10 = $this->extractCellTag($html, '1606', '2026-05-10');
        $this->assertStringContainsString('data-occupied="1"', $may10);
        $this->assertStringContainsString('data-has-checkin="1"', $may10);
        $this->assertStringContainsString('data-selectable="0"', $may10);

        // Expired Pending Reservation (May 13..14) & Cancelled Reservation (May 16..17) stay vacant & selectable
        foreach (['2026-05-13', '2026-05-14', '2026-05-16', '2026-05-17'] as $vacantDate) {
            $cell = $this->extractCellTag($html, '1606', $vacantDate);
            $this->assertStringContainsString('data-occupied="0"', $cell, "{$vacantDate} should be vacant.");
            $this->assertStringContainsString('data-selectable="1"', $cell, "{$vacantDate} should be selectable.");
        }

        // Maintenance Block [May 20, May 23) on 1707 locks May 20..22; May 23 release date stays selectable
        $may20 = $this->extractCellTag($html, '1707', '2026-05-20');
        $this->assertStringContainsString('data-occupied="1"', $may20);
        $this->assertStringContainsString('data-selectable="0"', $may20);

        $may23 = $this->extractCellTag($html, '1707', '2026-05-23');
        $this->assertStringContainsString('data-occupied="0"', $may23);
        $this->assertStringContainsString('data-selectable="1"', $may23);

        // Un-onboarded Channel Block [May 25, May 28) on 1707 locks May 25..27; May 28 stays selectable
        $may25 = $this->extractCellTag($html, '1707', '2026-05-25');
        $this->assertStringContainsString('data-occupied="1"', $may25);
        $this->assertStringContainsString('data-selectable="0"', $may25);

        $may28 = $this->extractCellTag($html, '1707', '2026-05-28');
        $this->assertStringContainsString('data-occupied="0"', $may28);
        $this->assertStringContainsString('data-selectable="1"', $may28);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function roleMatrixProvider(): array
    {
        return [
            'viewer is strictly read-only' => ['viewer', false],
            'manager can select and create' => ['manager', true],
            'admin can select and create' => ['admin', true],
            'superadmin can select and create' => ['superadmin', true],
        ];
    }

    #[DataProvider('roleMatrixProvider')]
    public function testVacantNightSelectionAndCreationEndpointsEnforceRbacAcrossAllFourRoles(
        string $role,
        bool $canManage
    ): void {
        $this->insertReservation([
            'reservation_uid' => 'res-404-role-' . $role,
            'property_id' => '1606',
            'guest_name' => 'Role Test Guest',
            'check_in' => '2026-05-10',
            'check_out' => '2026-05-12',
        ]);

        $calResp = $this->getCalendar(role: $role);
        $this->assertSame(200, $calResp->getStatusCode());
        $html = $calResp->getBody();

        // Container RBAC attribute
        $this->assertStringContainsString('data-can-manage="' . ($canManage ? '1' : '0') . '"', $html);

        // Vacant cell (May 8) vs occupied cell (May 10)
        $vacantCell = $this->extractCellTag($html, '1606', '2026-05-08');
        $occupiedCell = $this->extractCellTag($html, '1606', '2026-05-10');

        $this->assertStringContainsString('data-occupied="0"', $vacantCell);
        $this->assertStringContainsString('data-occupied="1"', $occupiedCell);
        $this->assertStringContainsString('data-selectable="0"', $occupiedCell);

        if ($canManage) {
            $this->assertStringContainsString('data-selectable="1"', $vacantCell);
            $this->assertStringContainsString('cursor-crosshair', $vacantCell);
            $this->assertStringContainsString('id="calendar-selection-popover"', $html);
        } else {
            // Viewer: zero drag-selection affordances and zero creation popover in DOM
            $this->assertStringContainsString('data-selectable="0"', $vacantCell);
            $this->assertStringNotContainsString('data-selectable="1"', $html);
            $this->assertStringNotContainsString('cursor-crosshair', $html);
            $this->assertStringNotContainsString('id="calendar-selection-popover"', $html);
        }

        // Direct modal endpoints enforce matching RBAC (403 for viewer, 200 for MANAGER+)
        $session = $this->baseSession;
        $session['admin_user_role'] = $role;

        $resModalResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/reservations/new',
                query: ['property_id' => '1606', 'check_in' => '2026-05-07', 'check_out' => '2026-05-10'],
                server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'modal-container']
            ),
            $session
        );
        $this->assertSame($canManage ? 200 : 403, $resModalResp->getStatusCode());

        $blockModalResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/calendar-blocks/new',
                query: ['property_id' => '1707', 'start_date' => '2026-05-07', 'end_date' => '2026-05-10'],
                server: [
                    'HTTP_HX_REQUEST' => 'true',
                    'HTTP_HX_TARGET' => 'modal-container',
                    'HTTP_HX_CURRENT_URL' => 'https://admin.oceanviewflats.com/reservations?view=calendar&month=2026-05',
                ]
            ),
            $session
        );
        $this->assertSame($canManage ? 200 : 403, $blockModalResp->getStatusCode());
    }

    public function testContextualPopoverModalUrlsPreFillReservationAndMaintenanceBlockForms(): void
    {
        $managerSession = $this->baseSession;
        $managerSession['admin_user_role'] = 'manager';

        // 1. + New Reservation modal pre-fills property_id, check_in, check_out
        $resResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/reservations/new',
                query: [
                    'property_id' => '1606',
                    'check_in' => '2026-05-07',
                    'check_out' => '2026-05-10',
                ],
                server: [
                    'HTTP_HX_REQUEST' => 'true',
                    'HTTP_HX_TARGET' => 'modal-container',
                ]
            ),
            $managerSession
        );
        $this->assertSame(200, $resResp->getStatusCode());
        $resHtml = $resResp->getBody();
        $this->assertStringContainsString('<option value="1606" selected>', $resHtml);
        $this->assertMatchesRegularExpression('/id="create-check-in"[^>]*value="2026-05-07"/s', $resHtml);
        $this->assertMatchesRegularExpression('/id="create-check-out"[^>]*min="2026-05-08"[^>]*value="2026-05-10"/s', $resHtml);

        // 2. + Maintenance Block modal pre-fills property_id, start_date, end_date, and calendar return_context
        $blockResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/calendar-blocks/new',
                query: [
                    'property_id' => '1707',
                    'start_date' => '2026-05-07',
                    'end_date' => '2026-05-10',
                ],
                server: [
                    'HTTP_HX_REQUEST' => 'true',
                    'HTTP_HX_TARGET' => 'modal-container',
                    'HTTP_HX_CURRENT_URL' => 'https://admin.oceanviewflats.com/reservations?view=calendar&month=2026-05',
                ]
            ),
            $managerSession
        );
        $this->assertSame(200, $blockResp->getStatusCode());
        $blockHtml = $blockResp->getBody();
        $this->assertStringContainsString('<option value="1707" selected>', $blockHtml);
        $this->assertMatchesRegularExpression('/id="block-start-date"[^>]*value="2026-05-07"/s', $blockHtml);
        $this->assertMatchesRegularExpression('/id="block-end-date"[^>]*value="2026-05-10"/s', $blockHtml);
        $this->assertStringContainsString('name="return_context" value="calendar"', $blockHtml);
    }

    public function testCalendarPageEnforcesStrictCspAndLoadsLocalSelectionHelperScript(): void
    {
        $response = $this->getCalendar(role: 'admin');
        $this->assertSame(200, $response->getStatusCode());
        // Route must not override Response::send()'s strict default CSP header
        $this->assertNull($response->getHeader('Content-Security-Policy'));
        $this->assertStringContainsString("script-src 'self'", Response::CONTENT_SECURITY_POLICY);

        $html = $response->getBody();
        $this->assertStringContainsString('<script src="/assets/calendar-selection.js"></script>', $html);
        $this->assertStringContainsString('<script src="/assets/admin.js"></script>', $html);

        // Every <script> tag in rendered HTML must be a strict local allowlisted asset (zero inline scripts)
        preg_match_all('/<script\b[^>]*>/i', $html, $scriptMatches);
        $this->assertCount(4, $scriptMatches[0]);
        foreach ($scriptMatches[0] as $scriptTag) {
            $this->assertMatchesRegularExpression(
                '/^<script\s+src="\/assets\/(?:htmx\.min|random-avatar-generator|calendar-selection|admin)\.js">$/i',
                $scriptTag
            );
        }

        // Zero inline event handlers in rendered HTML
        $this->assertDoesNotMatchRegularExpression(
            '/\bon(?:click|dblclick|change|input|submit|keydown|keyup|pointerdown|pointermove|pointerup|mousedown|mouseup)\s*=/i',
            $html
        );
    }
}
