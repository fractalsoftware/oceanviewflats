<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Http\Response;
use OceanViewFlats\Admin\Service\Calendar\CalendarTimelineBar;
use OceanViewFlats\Admin\Service\ReservationCalendarQueryService;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Domain\Privacy\PiiRedactionServiceInterface;
use OceanViewFlats\Domain\Reservation\PdoReservationRepository;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Full-kernel in-process HTTP integration tests for Ticket #400:
 * Reservation Calendar tracer bullet (Calendar | List switcher & core monthly timeline).
 */
final class ReservationCalendarTracerBulletTest extends TestCase
{
    private PDO $pdo;
    private DateTimeImmutable $fixedNow;
    private AdminApp $app;

    /** @var array<string, mixed> */
    private array $adminSession;

    protected function setUp(): void
    {
        $this->pdo = AdminDatabaseTestHelper::createDatabaseWithDefaultAdmin();
        $this->fixedNow = new DateTimeImmutable('2026-05-15 14:00:00', new DateTimeZone('America/Bogota'));
        $this->app = AdminApp::createDefault($this->pdo, [
            'calendar_now' => $this->fixedNow,
        ]);

        $this->adminSession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Admin Operator',
            'admin_user_email' => 'admin@oceanviewflats.com',
            'admin_user_role' => 'admin',
            'csrf_token' => 'test-csrf-token-400',
        ];
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $server
     */
    private function getReservations(array $query = [], array $server = [], string $role = 'admin'): Response
    {
        $session = $this->adminSession;
        $session['admin_user_role'] = $role;

        return $this->app->handle(new Request('GET', '/reservations', query: $query, server: $server), $session);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function insertReservation(array $overrides): void
    {
        $defaults = [
            'reservation_uid' => 'res-test-' . bin2hex(random_bytes(4)),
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
            'registry_completed' => 0,
            'pii_redacted_at' => null,
            'created_at' => $this->toDbTimestamp($this->fixedNow),
        ];

        $row = array_merge($defaults, $overrides);
        $stmt = $this->pdo->prepare(
            'INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, status, payment_method_id,
                source, registry_completed, pii_redacted_at, created_at
            ) VALUES (
                :reservation_uid, :property_id, :guest_name, :guest_email, :guest_phone,
                :check_in, :check_out, :total_price, :status, :payment_method_id,
                :source, :registry_completed, :pii_redacted_at, :created_at
            )'
        );
        $stmt->execute($row);
    }

    private function toDbTimestamp(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }

    public function testReservationsDefaultsToCalendarViewWithNavigationControlsAndLegend(): void
    {
        $response = $this->getReservations();
        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();

        // Full layout + workspace in Calendar mode
        $this->assertStringContainsString('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('data-active-view="calendar"', $html);
        $this->assertStringContainsString('data-view-switcher="calendar"', $html);
        $this->assertStringContainsString('data-view-switcher="list"', $html);
        $this->assertStringContainsString('id="reservation-calendar-container"', $html);
        $this->assertStringContainsString('id="calendar-popover"', $html);

        // Current month from deterministic clock (May 2026) and navigation controls
        $this->assertStringContainsString('data-calendar-month="2026-05"', $html);
        $this->assertStringContainsString('May 2026', $html);
        $this->assertStringContainsString('month=2026-04', $html);
        $this->assertStringContainsString('month=2026-06', $html);
        $this->assertStringContainsString('id="calendar-month-part"', $html);
        $this->assertStringContainsString('id="calendar-year-part"', $html);
        $this->assertStringContainsString('data-calendar-nav="prev"', $html);
        $this->assertStringContainsString('data-calendar-nav="next"', $html);
        $this->assertStringContainsString('data-calendar-nav="today"', $html);

        // Today highlight on 2026-05-15 (day index 14)
        $this->assertStringContainsString('data-today-index="14"', $html);
        $this->assertMatchesRegularExpression('/data-calendar-day-header="2026-05-15"\s+data-calendar-today="true"/', $html);

        // Both managed Properties rendered with sticky left column & inline Color Legend
        $this->assertStringContainsString('data-calendar-property-row="1606"', $html);
        $this->assertStringContainsString('data-calendar-property-row="1707"', $html);
        $this->assertStringContainsString('Property 1606', $html);
        $this->assertStringContainsString('Property 1707', $html);
        $this->assertStringContainsString('sticky left-0', $html);
        $this->assertStringContainsString('data-calendar-legend="true"', $html);
        $this->assertStringContainsString('Direct Online', $html);
        $this->assertStringContainsString('External OTA', $html);
        $this->assertStringContainsString('Owner Stay', $html);
        $this->assertStringContainsString('Pending Reservation', $html);

        // HTMX live refresh wiring
        $this->assertStringContainsString(
            'hx-trigger="reservationUpdated from:body, blockSaved from:body, blockReleased from:body"',
            $html
        );
    }

    public function testHtmxPartialSwitchingBetweenCalendarWorkspaceAndListTable(): void
    {
        $this->insertReservation([
            'reservation_uid' => 'res-switch-1',
            'property_id' => '1606',
            'guest_name' => 'Elena Switcher',
            'check_in' => '2026-05-18',
            'check_out' => '2026-05-21',
        ]);

        // 1. HTMX calendar partial (targeting reservation-calendar-container)
        $calPartial = $this->getReservations(
            query: ['view' => 'calendar', 'month' => '2026-05', 'property_id' => '1606'],
            server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'reservation-calendar-container']
        );
        $this->assertSame(200, $calPartial->getStatusCode());
        $this->assertStringNotContainsString('<!DOCTYPE html>', $calPartial->getBody());
        $this->assertStringContainsString('id="reservation-calendar-container"', $calPartial->getBody());
        $this->assertStringContainsString('Elena Switcher', $calPartial->getBody());
        $this->assertStringContainsString('data-calendar-property-row="1606"', $calPartial->getBody());
        $this->assertStringNotContainsString('data-calendar-property-row="1707"', $calPartial->getBody());

        // 2. HTMX workspace switcher to List view
        $listWorkspace = $this->getReservations(
            query: ['view' => 'list', 'property_id' => '1606'],
            server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'reservations-workspace']
        );
        $this->assertSame(200, $listWorkspace->getStatusCode());
        $this->assertStringNotContainsString('<!DOCTYPE html>', $listWorkspace->getBody());
        $this->assertStringContainsString('data-active-view="list"', $listWorkspace->getBody());
        $this->assertStringContainsString('id="filter-form"', $listWorkspace->getBody());
        $this->assertStringContainsString('Elena Switcher', $listWorkspace->getBody());

        // 3. HTMX table partial in List view
        $tablePartial = $this->getReservations(
            query: ['view' => 'list', 'property_id' => '1606'],
            server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'reservations-table-container']
        );
        $this->assertSame(200, $tablePartial->getStatusCode());
        $this->assertStringNotContainsString('<!DOCTYPE html>', $tablePartial->getBody());
        $this->assertStringNotContainsString('id="filter-form"', $tablePartial->getBody());
        $this->assertStringContainsString('Elena Switcher', $tablePartial->getBody());

        // 4. HTMX targeting body returns full HTML layout
        $bodyRes = $this->getReservations(
            query: ['view' => 'calendar', 'month' => '2026-05'],
            server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'body']
        );
        $this->assertSame(200, $bodyRes->getStatusCode());
        $this->assertStringContainsString('<!DOCTYPE html>', $bodyRes->getBody());
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function legacyListOnlyQueryProvider(): array
    {
        return [
            'search param' => [['search' => 'Camila'], 'value="Camila"'],
            'status param' => [['status' => 'confirmed'], 'value="confirmed" selected'],
            'check_in_from param' => [['check_in_from' => '2026-05-01'], 'value="2026-05-01"'],
            'check_in_to param' => [['check_in_to' => '2026-05-31'], 'value="2026-05-31"'],
            'sort_by param' => [['sort_by' => 'check_in'], 'value="check_in" selected'],
            'page param' => [['page' => '1'], 'Page 1 of'],
        ];
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('legacyListOnlyQueryProvider')]
    public function testLegacyListOnlyQueryParamsAutoFallbackToListViewWithoutDroppingFilters(
        array $query,
        string $expectedFilterEvidence
    ): void {
        $this->insertReservation([
            'reservation_uid' => 'res-legacy-1',
            'guest_name' => 'Camila Legacy',
            'check_in' => '2026-05-12',
            'check_out' => '2026-05-15',
            'status' => 'confirmed',
        ]);

        $response = $this->getReservations(query: $query);
        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();

        $this->assertStringContainsString('data-active-view="list"', $html);
        $this->assertStringContainsString('id="filter-form"', $html);
        $this->assertStringContainsString($expectedFilterEvidence, $html);
        $this->assertStringContainsString('Camila Legacy', $html);

        // Explicit view=calendar overrides auto-fallback
        $explicitCal = $this->getReservations(query: array_merge($query, ['view' => 'calendar']));
        $this->assertSame(200, $explicitCal->getStatusCode());
        $this->assertStringContainsString('data-active-view="calendar"', $explicitCal->getBody());
    }

    public function testListViewBookingSourceFilterIncludesAndFiltersExternalOtaAirbnb(): void
    {
        $this->insertReservation([
            'reservation_uid' => 'res-abnb-filter-1',
            'guest_name' => 'Airbnb Traveler',
            'source' => 'airbnb',
            'check_in' => '2026-05-16',
            'check_out' => '2026-05-19',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-web-filter-1',
            'guest_name' => 'Direct Web Guest',
            'source' => 'web',
            'check_in' => '2026-05-20',
            'check_out' => '2026-05-22',
        ]);

        $listResp = $this->getReservations(query: ['view' => 'list', 'source' => 'airbnb']);
        $this->assertSame(200, $listResp->getStatusCode());
        $html = $listResp->getBody();

        $this->assertStringContainsString('<option value="airbnb" selected>External OTA (Airbnb)</option>', $html);
        $this->assertStringContainsString('Airbnb Traveler', $html);
        $this->assertStringNotContainsString('Direct Web Guest', $html);
    }

    public function testBookingSourcePalettesConcludedOpacityPiiRedactionAndCancelledExclusion(): void
    {
        // Confirmed Direct Online (emerald)
        $this->insertReservation([
            'reservation_uid' => 'res-src-web',
            'property_id' => '1606',
            'guest_name' => 'Direct Guest',
            'source' => 'web',
            'check_in' => '2026-05-16',
            'check_out' => '2026-05-18',
        ]);
        // Confirmed External OTA (sky)
        $this->insertReservation([
            'reservation_uid' => 'res-src-abnb',
            'property_id' => '1606',
            'guest_name' => 'Airbnb Guest',
            'source' => 'airbnb',
            'check_in' => '2026-05-19',
            'check_out' => '2026-05-21',
        ]);
        // Confirmed Manual (indigo)
        $this->insertReservation([
            'reservation_uid' => 'res-src-manual',
            'property_id' => '1606',
            'guest_name' => 'Manual Wire Guest',
            'source' => 'bank_transfer',
            'check_in' => '2026-05-22',
            'check_out' => '2026-05-24',
        ]);
        // Confirmed Owner Stay (slate)
        $this->insertReservation([
            'reservation_uid' => 'res-src-owner',
            'property_id' => '1707',
            'guest_name' => 'Owner Family',
            'source' => 'owner_stay',
            'check_in' => '2026-05-16',
            'check_out' => '2026-05-19',
        ]);
        // Past Concluded Reservation with PII Redaction (reduced opacity + "Redacted Guest")
        $this->insertReservation([
            'reservation_uid' => 'res-concluded-pii',
            'property_id' => '1707',
            'guest_name' => PiiRedactionServiceInterface::REDACTED_GUEST_NAME,
            'guest_email' => PiiRedactionServiceInterface::REDACTED_GUEST_EMAIL,
            'guest_phone' => PiiRedactionServiceInterface::REDACTED_GUEST_PHONE,
            'source' => 'web',
            'check_in' => '2026-05-02',
            'check_out' => '2026-05-05',
            'pii_redacted_at' => '2026-05-10 12:00:00',
        ]);
        // Cancelled Reservation (must be excluded from Calendar, visible in List)
        $this->insertReservation([
            'reservation_uid' => 'res-cancelled-hidden',
            'property_id' => '1606',
            'guest_name' => 'Cancelled Ghost Guest',
            'source' => 'web',
            'status' => 'cancelled',
            'check_in' => '2026-05-25',
            'check_out' => '2026-05-27',
        ]);

        $calResp = $this->getReservations(query: ['view' => 'calendar', 'month' => '2026-05']);
        $this->assertSame(200, $calResp->getStatusCode());
        $html = $calResp->getBody();

        // Palette verification per Booking Source
        $this->assertMatchesRegularExpression('/data-reservation-uid="res-src-web"[^>]*data-source-group="direct"[^>]*class="[^"]*bg-emerald-600/', $html);
        $this->assertMatchesRegularExpression('/data-reservation-uid="res-src-abnb"[^>]*data-source-group="external"[^>]*class="[^"]*bg-sky-600/', $html);
        $this->assertMatchesRegularExpression('/data-reservation-uid="res-src-manual"[^>]*data-source-group="manual"[^>]*class="[^"]*bg-indigo-600/', $html);
        $this->assertMatchesRegularExpression('/data-reservation-uid="res-src-owner"[^>]*data-source-group="owner"[^>]*class="[^"]*bg-slate-600/', $html);

        // Concluded + PII-redacted rendering
        $this->assertMatchesRegularExpression('/data-reservation-uid="res-concluded-pii"[^>]*data-status="concluded"[^>]*class="[^"]*bg-emerald-600[^"]*opacity-60/', $html);
        $this->assertStringContainsString('Redacted Guest', $html);

        // Cancelled excluded from Calendar, accessible in List view
        $this->assertStringNotContainsString('res-cancelled-hidden', $html);
        $this->assertStringNotContainsString('Cancelled Ghost Guest', $html);

        $listResp = $this->getReservations(query: ['view' => 'list', 'status' => 'cancelled']);
        $this->assertStringContainsString('Cancelled Ghost Guest', $listResp->getBody());
    }

    public function testPendingReservationsRespectStandardAndVoucherHoldWindows(): void
    {
        // 1. Active standard hold (10m old < 30m Standard Hold Window) -> INCLUDED
        $this->insertReservation([
            'reservation_uid' => 'res-pending-active-card',
            'property_id' => '1606',
            'guest_name' => 'Active Card Hold',
            'status' => 'pending_payment',
            'payment_method_id' => 'visa',
            'check_in' => '2026-05-16',
            'check_out' => '2026-05-18',
            'created_at' => $this->toDbTimestamp($this->fixedNow->modify('-10 minutes')),
        ]);

        // 2. Expired standard hold (45m old > 30m Standard Hold Window) -> EXCLUDED
        $this->insertReservation([
            'reservation_uid' => 'res-pending-expired-card',
            'property_id' => '1606',
            'guest_name' => 'Expired Card Hold',
            'status' => 'pending_payment',
            'payment_method_id' => 'pse',
            'check_in' => '2026-05-19',
            'check_out' => '2026-05-21',
            'created_at' => $this->toDbTimestamp($this->fixedNow->modify('-45 minutes')),
        ]);

        // 3. Active Efecty Cash Voucher hold (48h old < 72h Voucher Hold Window) -> INCLUDED
        $this->insertReservation([
            'reservation_uid' => 'res-pending-active-efecty',
            'property_id' => '1707',
            'guest_name' => 'Active Efecty Hold',
            'status' => 'pending_payment',
            'payment_method_id' => 'efecty',
            'check_in' => '2026-05-20',
            'check_out' => '2026-05-23',
            'created_at' => $this->toDbTimestamp($this->fixedNow->modify('-48 hours')),
        ]);

        // 4. Expired Efecty Cash Voucher hold (80h old > 72h Voucher Hold Window) -> EXCLUDED
        $this->insertReservation([
            'reservation_uid' => 'res-pending-expired-efecty',
            'property_id' => '1707',
            'guest_name' => 'Expired Efecty Hold',
            'status' => 'pending_payment',
            'payment_method_id' => 'efecty',
            'check_in' => '2026-05-24',
            'check_out' => '2026-05-26',
            'created_at' => $this->toDbTimestamp($this->fixedNow->modify('-80 hours')),
        ]);

        $response = $this->getReservations(query: ['view' => 'calendar', 'month' => '2026-05']);
        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();

        // Active holds rendered with dashed amber styling
        $this->assertMatchesRegularExpression(
            '/data-reservation-uid="res-pending-active-card"[^>]*data-status="pending"[^>]*class="[^"]*bg-amber-50[^"]*border-dashed[^"]*border-amber-500/',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/data-reservation-uid="res-pending-active-efecty"[^>]*data-status="pending"[^>]*class="[^"]*bg-amber-50[^"]*border-dashed[^"]*border-amber-500/',
            $html
        );

        // Expired holds strictly excluded
        $this->assertStringNotContainsString('res-pending-expired-card', $html);
        $this->assertStringNotContainsString('Expired Card Hold', $html);
        $this->assertStringNotContainsString('res-pending-expired-efecty', $html);
        $this->assertStringNotContainsString('Expired Efecty Hold', $html);
    }

    public function testHalfOpenGeometryCrossMonthContinuationAndDayOneDepartureStub(): void
    {
        // Prior-month stay checking out on May 1 (morning departure stub on day 1)
        $this->insertReservation([
            'reservation_uid' => 'res-day1-stub',
            'property_id' => '1606',
            'guest_name' => 'April Departure Guest',
            'check_in' => '2026-04-27',
            'check_out' => '2026-05-01',
        ]);
        // Same-day May 1 check-in on 1606 (must coexist in lane 0 alongside day-1 stub!)
        $this->insertReservation([
            'reservation_uid' => 'res-day1-arrival',
            'property_id' => '1606',
            'guest_name' => 'May First Arrival',
            'check_in' => '2026-05-01',
            'check_out' => '2026-05-04',
        ]);
        // Same-day May 4 turnover on 1606 (must remain in lane 0!)
        $this->insertReservation([
            'reservation_uid' => 'res-day4-turnover',
            'property_id' => '1606',
            'guest_name' => 'May Fourth Arrival',
            'check_in' => '2026-05-04',
            'check_out' => '2026-05-07',
        ]);
        // Stay crossing from April into May on 1707
        $this->insertReservation([
            'reservation_uid' => 'res-cross-prev',
            'property_id' => '1707',
            'guest_name' => 'Cross From April',
            'check_in' => '2026-04-29',
            'check_out' => '2026-05-03',
        ]);
        // Stay crossing from May into June on 1707
        $this->insertReservation([
            'reservation_uid' => 'res-cross-next',
            'property_id' => '1707',
            'guest_name' => 'Cross Into June',
            'check_in' => '2026-05-29',
            'check_out' => '2026-06-03',
        ]);

        // Verify DTO geometry precision via service
        $service = new ReservationCalendarQueryService(new PdoReservationRepository($this->pdo));
        $viewData = $service->getMonthCalendar('2026-05', 'all', $this->fixedNow);

        $prop1606 = $viewData->properties[0];
        $prop1707 = $viewData->properties[1];

        // All three 1606 stays fit cleanly into a single non-overlapping lane 0
        $this->assertCount(1, $prop1606->lanes);
        $this->assertCount(3, $prop1606->lanes[0]->bars);

        $stubBar = $prop1606->lanes[0]->bars[0];
        $this->assertSame('res-day1-stub', $stubBar->id);
        $this->assertTrue($stubBar->isCheckoutStubOnly);
        $this->assertTrue($stubBar->continuesFromPreviousMonth);
        $this->assertFalse($stubBar->continuesIntoNextMonth);
        $this->assertEqualsWithDelta(0.0, $stubBar->leftPercent, 0.001);
        $this->assertEqualsWithDelta((0.5 / 31) * 100.0, $stubBar->widthPercent, 0.01);

        $day1ArrivalBar = $prop1606->lanes[0]->bars[1];
        $this->assertSame('res-day1-arrival', $day1ArrivalBar->id);
        $this->assertFalse($day1ArrivalBar->isCheckoutStubOnly);
        $this->assertEqualsWithDelta((0.5 / 31) * 100.0, $day1ArrivalBar->leftPercent, 0.01);
        $this->assertEqualsWithDelta((3.0 / 31) * 100.0, $day1ArrivalBar->widthPercent, 0.01);

        $day4Bar = $prop1606->lanes[0]->bars[2];
        $this->assertEqualsWithDelta((3.5 / 31) * 100.0, $day4Bar->leftPercent, 0.01);
        $this->assertEqualsWithDelta((3.0 / 31) * 100.0, $day4Bar->widthPercent, 0.01);

        // Verify cross-month continuation flags on 1707
        $this->assertCount(1, $prop1707->lanes);
        $crossPrev = $prop1707->lanes[0]->bars[0];
        $this->assertTrue($crossPrev->continuesFromPreviousMonth);
        $this->assertFalse($crossPrev->continuesIntoNextMonth);
        $this->assertEqualsWithDelta(0.0, $crossPrev->leftPercent, 0.001);
        $this->assertEqualsWithDelta((2.5 / 31) * 100.0, $crossPrev->widthPercent, 0.01);

        $crossNext = $prop1707->lanes[0]->bars[1];
        $this->assertFalse($crossNext->continuesFromPreviousMonth);
        $this->assertTrue($crossNext->continuesIntoNextMonth);
        $this->assertEqualsWithDelta((28.5 / 31) * 100.0, $crossNext->leftPercent, 0.01);
        $this->assertEqualsWithDelta((2.5 / 31) * 100.0, $crossNext->widthPercent, 0.01);

        // Verify HTML continuation cues (&larr; / &rarr;) and attributes
        $html = $this->getReservations(query: ['view' => 'calendar', 'month' => '2026-05'])->getBody();
        $this->assertMatchesRegularExpression('/data-reservation-uid="res-day1-stub"[^>]*data-checkout-stub="true"/', $html);
        $this->assertMatchesRegularExpression('/data-reservation-uid="res-cross-prev"[^>]*data-continues-prev="true"[^>]*class="[^"]*rounded-l-none/', $html);
        $this->assertMatchesRegularExpression('/data-reservation-uid="res-cross-next"[^>]*data-continues-next="true"[^>]*class="[^"]*rounded-r-none/', $html);
        $this->assertStringContainsString('&larr;', $html);
        $this->assertStringContainsString('&rarr;', $html);
    }

    public function testPopoverPayloadAndBarClickOpensDetailDrawerWithoutPushingUrl(): void
    {
        $this->insertReservation([
            'reservation_uid' => 'res-popover-1',
            'property_id' => '1606',
            'guest_name' => 'Mateo Popover',
            'source' => 'airbnb',
            'check_in' => '2026-05-18',
            'check_out' => '2026-05-22',
            'total_price' => 1850000.00,
            'registry_completed' => 1,
        ]);

        $calResp = $this->getReservations(query: ['view' => 'calendar', 'month' => '2026-05']);
        $html = $calResp->getBody();

        // Extract bar button opening tag for res-popover-1
        $matched = preg_match('/<button[^>]*data-reservation-uid="res-popover-1"[^>]*>/', $html, $btnMatches);
        $this->assertSame(1, $matched, 'Expected Reservation bar button for res-popover-1.');
        $btnTag = $btnMatches[0];

        // Opens existing Reservation detail drawer without clobbering /reservations?view=calendar URL
        $this->assertStringContainsString('hx-get="/reservations/res-popover-1"', $btnTag);
        $this->assertStringContainsString('hx-target="#drawer-container"', $btnTag);
        $this->assertStringNotContainsString('hx-push-url', $btnTag);

        // Extract and verify CSP-safe serialized popover JSON
        $popMatched = preg_match('/data-calendar-popover="([^"]+)"/', $btnTag, $popMatches);
        $this->assertSame(1, $popMatched);
        $decoded = json_decode(html_entity_decode($popMatches[1], ENT_QUOTES, 'UTF-8'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertSame('Mateo Popover', $decoded['title']);
        $this->assertSame('Property 1606', $decoded['property']);
        $this->assertSame('2026-05-18', $decoded['checkIn']);
        $this->assertSame('2026-05-22', $decoded['checkOut']);
        $this->assertSame(4, $decoded['nights']);
        $this->assertSame('External OTA (Airbnb)', $decoded['sourceLabel']);
        $this->assertSame('1,850,000', $decoded['totalCop']);
        $this->assertSame(true, $decoded['registryCompleted']);
        $this->assertSame('confirmed', $decoded['statusKey']);

        // Following the bar's HTMX request opens the existing Reservation detail drawer partial
        $drawerResp = $this->app->handle(
            new Request(
                'GET',
                '/reservations/res-popover-1',
                server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'drawer-container']
            ),
            $this->adminSession
        );
        $this->assertSame(200, $drawerResp->getStatusCode());
        $this->assertStringNotContainsString('<!DOCTYPE html>', $drawerResp->getBody());
        $this->assertStringContainsString('slide-over-title', $drawerResp->getBody());
        $this->assertStringContainsString('Mateo Popover', $drawerResp->getBody());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function allAdminRolesProvider(): array
    {
        return [
            'viewer' => ['viewer'],
            'manager' => ['manager'],
            'admin' => ['admin'],
            'superadmin' => ['superadmin'],
        ];
    }

    #[DataProvider('allAdminRolesProvider')]
    public function testCalendarAccessibleAcrossAllAuthenticatedRoles(string $role): void
    {
        $response = $this->getReservations(query: ['view' => 'calendar', 'month' => '2026-06'], role: $role);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('June 2026', $response->getBody());
        $this->assertStringContainsString('data-calendar-day-header="2026-06-30"', $response->getBody());
        $this->assertStringNotContainsString('data-calendar-today="true"', $response->getBody());
    }
}
