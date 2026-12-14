<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Http\Response;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Domain\Finance\ColombianStatutoryCalendar;
use OceanViewFlats\Domain\Finance\ParafiscalPeriod;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Full-kernel in-process HTTP integration tests for Ticket #402:
 * Contextual date layers on the Reservation Calendar:
 * - Colombian Statutory Holidays (Law 51 / Ley Emiliani) + Holidays toggle
 * - Seasonal Rate Tier sub-row with coalesced bands, amber unpriced gaps & Rates toggle
 * - Privileged RBAC-gated FONTUR Parafiscal Period statutory due-date pills (4-role matrix)
 */
final class ReservationCalendarContextualLayersTest extends TestCase
{
    private PDO $pdo;
    private DateTimeImmutable $fixedNow;

    /** @var array<string, mixed> */
    private array $baseSession;

    protected function setUp(): void
    {
        $this->pdo = AdminDatabaseTestHelper::createDatabaseWithDefaultAdmin();
        $this->fixedNow = new DateTimeImmutable('2026-04-15 14:00:00', new DateTimeZone('America/Bogota'));

        $this->baseSession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Admin Operator',
            'admin_user_email' => 'admin@oceanviewflats.com',
            'admin_user_role' => 'admin',
            'csrf_token' => 'test-csrf-token-402',
        ];
    }

    private function createApp(?DateTimeImmutable $now = null): AdminApp
    {
        return AdminApp::createDefault($this->pdo, [
            'calendar_now' => $now ?? $this->fixedNow,
        ]);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $server
     */
    private function getReservations(
        array $query = [],
        array $server = [],
        string $role = 'admin',
        ?DateTimeImmutable $now = null
    ): Response {
        $session = $this->baseSession;
        $session['admin_user_role'] = $role;

        return $this->createApp($now)->handle(
            new Request('GET', '/reservations', query: $query, server: $server),
            $session
        );
    }

    private function insertRateTier(
        string $propertyId,
        string $startDate,
        string $endDate,
        string $seasonName,
        float $pricePerNight,
        int $minStay = 2
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO property_rates (
                property_id, start_date, end_date, season_name, price_per_night, min_stay, cleaning_fee, created_by
            ) VALUES (
                :property_id, :start_date, :end_date, :season_name, :price_per_night, :min_stay, :cleaning_fee, :created_by
            )'
        );
        $stmt->execute([
            'property_id' => $propertyId,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'season_name' => $seasonName,
            'price_per_night' => $pricePerNight,
            'min_stay' => $minStay,
            'cleaning_fee' => $propertyId === '1606' ? 80000.0 : 100000.0,
            'created_by' => 1,
        ]);
    }

    private function insertSettledParafiscal(string $propertyId, string $periodKey, float $settledAmount = 12500.0): void
    {
        $qMeta = ColombianStatutoryCalendar::parseQuarterKey($periodKey);
        $dueDate = ColombianStatutoryCalendar::calculateQuarterDueDate($periodKey);
        $rntNumber = $propertyId === '1606' ? '270413' : '268781';

        $stmt = $this->pdo->prepare(
            'INSERT INTO parafiscal_settlements (
                settlement_uid, property_id, rnt_number, period_key, period_start, period_end,
                due_date, status, settled_taxable_base, settled_calculated_amount, settled_amount,
                payment_date, reference_code, settled_by, settled_at
            ) VALUES (
                :settlement_uid, :property_id, :rnt_number, :period_key, :period_start, :period_end,
                :due_date, :status, :settled_taxable_base, :settled_calculated_amount, :settled_amount,
                :payment_date, :reference_code, :settled_by, :settled_at
            )'
        );
        $stmt->execute([
            'settlement_uid' => 'pfs-' . $propertyId . '-' . strtolower($periodKey),
            'property_id' => $propertyId,
            'rnt_number' => $rntNumber,
            'period_key' => $periodKey,
            'period_start' => $qMeta['period_start'],
            'period_end' => $qMeta['period_end'],
            'due_date' => $dueDate,
            'status' => 'settled',
            'settled_taxable_base' => 5000000.00,
            'settled_calculated_amount' => $settledAmount,
            'settled_amount' => $settledAmount,
            'payment_date' => $dueDate,
            'reference_code' => 'FONTUR-REF-' . $propertyId,
            'settled_by' => 1,
            'settled_at' => $dueDate . ' 10:00:00',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePopoverFromTag(string $openingTag): array
    {
        $matched = preg_match('/data-calendar-popover="([^"]+)"/', $openingTag, $matches);
        $this->assertSame(1, $matched, 'Expected data-calendar-popover JSON attribute on tag: ' . $openingTag);

        $decoded = json_decode(html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function testColombianStatutoryHolidaysRenderAccentBadgeShadingAndSpanishPopover(): void
    {
        // July 2026 includes 2026-07-20 ("Día de la Independencia")
        $response = $this->getReservations(query: ['view' => 'calendar', 'month' => '2026-07']);
        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();

        // Holiday day header carries accent marker, holiday name, subtle teal shading, and CSP-safe popover JSON
        $matched = preg_match('/<div[^>]*data-calendar-day-header="2026-07-20"[^>]*>/', $html, $headerMatches);
        $this->assertSame(1, $matched, 'Expected day header for 2026-07-20.');
        $headerTag = $headerMatches[0];
        $this->assertStringContainsString('data-calendar-holiday="true"', $headerTag);
        $this->assertStringContainsString('data-holiday-name="Día de la Independencia"', $headerTag);
        $this->assertStringContainsString('bg-teal-50/85', $headerTag);

        $popover = $this->decodePopoverFromTag($headerTag);
        $this->assertSame('holiday', $popover['type']);
        $this->assertSame('Día de la Independencia', $popover['title']);
        $this->assertSame('Colombian Statutory Holiday', $popover['status']);
        $this->assertSame('2026-07-20', $popover['date']);

        // Accent badge rendered inside header and holiday shading applied to daily column cells
        $this->assertStringContainsString('data-calendar-holiday-badge="true"', $html);
        $this->assertMatchesRegularExpression(
            '/data-date="2026-07-20"[^>]*data-holiday="1"[^>]*class="[^"]*bg-teal-50\/55/',
            $html
        );

        // Non-holiday weekday (2026-07-21) is NOT marked as a holiday
        $weekdayMatched = preg_match('/<div[^>]*data-calendar-day-header="2026-07-21"[^>]*>/', $html, $weekdayMatches);
        $this->assertSame(1, $weekdayMatched);
        $this->assertStringNotContainsString('data-calendar-holiday="true"', $weekdayMatches[0]);

        // Ley Emiliani holiday in May 2026 (2026-05-01 Día del Trabajo & 2026-05-18 Ascensión del Señor)
        $mayHtml = $this->getReservations(query: ['view' => 'calendar', 'month' => '2026-05'])->getBody();
        $this->assertStringContainsString('data-holiday-name="Día del Trabajo"', $mayHtml);
        $this->assertStringContainsString('data-holiday-name="Ascensión del Señor"', $mayHtml);
    }

    public function testHolidaysToolbarToggleShowsAndHidesHolidayHighlightingCleanly(): void
    {
        // Default: Holidays toggle is active (aria-pressed="true")
        $defaultResp = $this->getReservations(
            query: ['view' => 'calendar', 'month' => '2026-07'],
            server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'reservation-calendar-container']
        );
        $this->assertSame(200, $defaultResp->getStatusCode());
        $defaultHtml = $defaultResp->getBody();

        $this->assertMatchesRegularExpression(
            '/aria-pressed="true"\s+data-calendar-layer-toggle="holidays"/',
            $defaultHtml
        );
        $this->assertStringContainsString('show_holidays=0', $defaultHtml);
        $this->assertStringContainsString('data-calendar-holiday="true"', $defaultHtml);
        $this->assertStringContainsString('data-calendar-holiday-badge="true"', $defaultHtml);

        // Toggled off: show_holidays=0 cleanly removes holiday badges, holiday shading, and holiday popovers
        $hiddenResp = $this->getReservations(
            query: ['view' => 'calendar', 'month' => '2026-07', 'show_holidays' => '0'],
            server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'reservation-calendar-container']
        );
        $this->assertSame(200, $hiddenResp->getStatusCode());
        $hiddenHtml = $hiddenResp->getBody();

        $this->assertMatchesRegularExpression(
            '/aria-pressed="false"\s+data-calendar-layer-toggle="holidays"/',
            $hiddenHtml
        );
        $this->assertStringContainsString('data-show-holidays="0"', $hiddenHtml);
        $this->assertStringNotContainsString('data-calendar-holiday="true"', $hiddenHtml);
        $this->assertStringNotContainsString('data-calendar-holiday-badge="true"', $hiddenHtml);
        $this->assertStringNotContainsString('data-holiday="1"', $hiddenHtml);
        $this->assertStringNotContainsString('Día de la Independencia', $hiddenHtml);
        // Preserves show_holidays=0 across navigation links & weekend shading stays intact
        $this->assertStringContainsString('month=2026-06&amp;show_holidays=0', $hiddenHtml);
        $this->assertStringContainsString('bg-slate-100/75', $hiddenHtml);
    }

    public function testSeasonalRateTierSubRowCoalescesBandsUnpricedGapsPopoversAndRatesLinks(): void
    {
        // Seed Property 1606 with two seasonal tiers separated by an unpriced gap (Jul 11..19)
        $this->insertRateTier('1606', '2026-06-25', '2026-07-10', 'Mid-Year High', 480000.0, 3);
        $this->insertRateTier('1606', '2026-07-20', '2026-07-31', 'Independence Peak', 620000.0, 4);
        // Leave Property 1707 completely unpriced to verify full-month amber default fallback band

        $response = $this->getReservations(query: ['view' => 'calendar', 'month' => '2026-07']);
        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();

        // Both Property rate sub-rows rendered by default
        $this->assertStringContainsString('data-calendar-rate-row="1606"', $html);
        $this->assertStringContainsString('data-calendar-rate-row="1707"', $html);

        // Extract all rate band <a> opening tags for Property 1606
        $p1606Count = preg_match_all(
            '/<a\b[^>]*data-calendar-rate-band="true"[^>]*data-property-id="1606"[^>]*>/',
            $html,
            $p1606Tags
        );
        $this->assertSame(3, $p1606Count, 'Expected 3 coalesced rate bands for Property 1606 in July 2026.');

        // Band 1: Mid-Year High (days 1..10, full tier window 2026-06-25 -> 2026-07-10)
        $band1Tag = $p1606Tags[0][0];
        $this->assertStringContainsString('href="/rates?property_id=1606&amp;year=2026"', $band1Tag);
        $this->assertStringContainsString('grid-column: 1 / span 10;', $band1Tag);
        $this->assertStringContainsString('data-rate-fallback="0"', $band1Tag);
        $band1Pop = $this->decodePopoverFromTag($band1Tag);
        $this->assertSame('rate_band', $band1Pop['type']);
        $this->assertSame('Mid-Year High', $band1Pop['title']);
        $this->assertSame('480,000', $band1Pop['nightlyRateCop']);
        $this->assertSame(3, $band1Pop['minimumStay']);
        $this->assertSame('2026-06-25', $band1Pop['dateWindowStart']);
        $this->assertSame('2026-07-10', $band1Pop['dateWindowEnd']);
        $this->assertFalse($band1Pop['isDefaultFallback']);

        // Band 2: Amber default/unpriced gap (days 11..19, default rate 350,000 COP, min stay 2)
        $band2Tag = $p1606Tags[0][1];
        $this->assertStringContainsString('href="/rates?property_id=1606&amp;year=2026"', $band2Tag);
        $this->assertStringContainsString('grid-column: 11 / span 9;', $band2Tag);
        $this->assertStringContainsString('data-rate-fallback="1"', $band2Tag);
        $this->assertStringContainsString('bg-amber-50', $band2Tag);
        $band2Pop = $this->decodePopoverFromTag($band2Tag);
        $this->assertTrue($band2Pop['isDefaultFallback']);
        $this->assertSame('350,000', $band2Pop['nightlyRateCop']);
        $this->assertSame(2, $band2Pop['minimumStay']);
        $this->assertSame('2026-07-11', $band2Pop['dateWindowStart']);
        $this->assertSame('2026-07-19', $band2Pop['dateWindowEnd']);

        // Band 3: Independence Peak (days 20..31, 620,000 COP, min stay 4)
        $band3Tag = $p1606Tags[0][2];
        $this->assertStringContainsString('grid-column: 20 / span 12;', $band3Tag);
        $this->assertStringContainsString('data-rate-fallback="0"', $band3Tag);
        $band3Pop = $this->decodePopoverFromTag($band3Tag);
        $this->assertSame('Independence Peak', $band3Pop['title']);
        $this->assertSame('620,000', $band3Pop['nightlyRateCop']);
        $this->assertSame(4, $band3Pop['minimumStay']);
        $this->assertSame('2026-07-20', $band3Pop['dateWindowStart']);
        $this->assertSame('2026-07-31', $band3Pop['dateWindowEnd']);

        // Visible band labels display season names and formatted Nightly Rates
        $this->assertStringContainsString('Mid-Year High', $html);
        $this->assertStringContainsString('$480,000', $html);
        $this->assertStringContainsString('$350,000', $html);
        $this->assertStringContainsString('Independence Peak', $html);
        $this->assertStringContainsString('$620,000', $html);

        // Property 1707: single full-month amber default gap band ($450,000) linking to /rates?property_id=1707&year=2026
        $p1707Count = preg_match_all(
            '/<a\b[^>]*data-calendar-rate-band="true"[^>]*data-property-id="1707"[^>]*>/',
            $html,
            $p1707Tags
        );
        $this->assertSame(1, $p1707Count, 'Expected 1 coalesced default gap band for unpriced Property 1707.');
        $this->assertStringContainsString('href="/rates?property_id=1707&amp;year=2026"', $p1707Tags[0][0]);
        $this->assertStringContainsString('grid-column: 1 / span 31;', $p1707Tags[0][0]);
        $this->assertStringContainsString('data-rate-fallback="1"', $p1707Tags[0][0]);
        $this->assertStringContainsString('$450,000', $html);

        // Clicking through to /rates?property_id=1606&year=2026 resolves cleanly via AdminApp
        $session = $this->baseSession;
        $ratesResp = $this->createApp()->handle(
            new Request('GET', '/rates', query: ['property_id' => '1606', 'year' => '2026']),
            $session
        );
        $this->assertSame(200, $ratesResp->getStatusCode());
        $this->assertStringContainsString('Mid-Year High', $ratesResp->getBody());
    }

    public function testRatesToolbarToggleShowsAndHidesSeasonalRateSubRows(): void
    {
        $defaultResp = $this->getReservations(
            query: ['view' => 'calendar', 'month' => '2026-07'],
            server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'reservation-calendar-container']
        );
        $defaultHtml = $defaultResp->getBody();

        $this->assertMatchesRegularExpression(
            '/aria-pressed="true"\s+data-calendar-layer-toggle="rates"/',
            $defaultHtml
        );
        $this->assertStringContainsString('show_rates=0', $defaultHtml);
        $this->assertStringContainsString('data-calendar-rate-row="1606"', $defaultHtml);

        // Toggled off: show_rates=0 hides Seasonal Rate Tier sub-rows and preserves state in nav links
        $hiddenResp = $this->getReservations(
            query: ['view' => 'calendar', 'month' => '2026-07', 'show_rates' => '0'],
            server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'reservation-calendar-container']
        );
        $this->assertSame(200, $hiddenResp->getStatusCode());
        $hiddenHtml = $hiddenResp->getBody();

        $this->assertMatchesRegularExpression(
            '/aria-pressed="false"\s+data-calendar-layer-toggle="rates"/',
            $hiddenHtml
        );
        $this->assertStringContainsString('data-show-rates="0"', $hiddenHtml);
        $this->assertStringNotContainsString('data-calendar-rate-row=', $hiddenHtml);
        $this->assertStringNotContainsString('data-calendar-rate-band=', $hiddenHtml);
        $this->assertStringContainsString('month=2026-08&amp;show_rates=0', $hiddenHtml);
    }

    private function extractParafiscalPillTag(string $html): string
    {
        $matched = preg_match('/<a\b[^>]*data-calendar-parafiscal-pill="true"[^>]*>/', $html, $matches);
        $this->assertSame(1, $matched, 'Expected Parafiscal milestone pill link in calendar HTML.');
        $this->assertArrayHasKey(0, $matches);

        return $matches[0];
    }

    public function testParafiscalDueDatePillReflectsPendingOverdueAndSettledStatusesForPrivilegedUsers(): void
    {
        $q1DueDate = ColombianStatutoryCalendar::calculateQuarterDueDate('2026-Q1');
        $this->assertStringStartsWith('2026-04-', $q1DueDate);

        // 1. Pending (unsettled, before due date): rose pill linking to /financial-report
        $pendingHtml = $this->getReservations(
            query: ['view' => 'calendar', 'month' => '2026-04'],
            role: 'admin',
            now: new DateTimeImmutable('2026-04-15 10:00:00', new DateTimeZone('America/Bogota'))
        )->getBody();

        $pendingTag = $this->extractParafiscalPillTag($pendingHtml);
        $this->assertStringContainsString('href="' . ParafiscalPeriod::DEEP_LINK_URL . '"', $pendingTag);
        $this->assertStringContainsString('data-parafiscal-period="2026-Q1"', $pendingTag);
        $this->assertStringContainsString('data-parafiscal-status="pending"', $pendingTag);
        $this->assertStringContainsString('data-parafiscal-settled="0"', $pendingTag);
        $this->assertStringContainsString('bg-rose-100 text-rose-800', $pendingTag);

        $pendingPop = $this->decodePopoverFromTag($pendingTag);
        $this->assertSame('parafiscal', $pendingPop['type']);
        $this->assertSame('2026-Q1', $pendingPop['periodKey']);
        $this->assertSame($q1DueDate, $pendingPop['dueDate']);
        $this->assertSame('Pending', $pendingPop['status']);
        $this->assertFalse($pendingPop['isSettled']);

        // 2. Overdue (clock past due date, still unsettled): solid rose overdue pill
        $overdueHtml = $this->getReservations(
            query: ['view' => 'calendar', 'month' => '2026-04'],
            role: 'superadmin',
            now: new DateTimeImmutable('2026-05-10 10:00:00', new DateTimeZone('America/Bogota'))
        )->getBody();

        $overdueTag = $this->extractParafiscalPillTag($overdueHtml);
        $this->assertStringContainsString('data-parafiscal-status="overdue"', $overdueTag);
        $this->assertStringContainsString('data-parafiscal-settled="0"', $overdueTag);
        $this->assertStringContainsString('bg-rose-600 text-white', $overdueTag);

        // 3. Partially settled (Property 1606 settled, Property 1707 pending):
        //    - All Properties => unsettled rose ("Pending (1/2 Settled)")
        //    - Property 1606  => settled emerald ("Settled")
        //    - Property 1707  => unsettled rose ("Pending")
        $this->insertSettledParafiscal('1606', '2026-Q1');

        $allPartialHtml = $this->getReservations(
            query: ['view' => 'calendar', 'month' => '2026-04', 'property_id' => 'all'],
            role: 'admin',
            now: new DateTimeImmutable('2026-04-15 10:00:00', new DateTimeZone('America/Bogota'))
        )->getBody();
        $allPartialTag = $this->extractParafiscalPillTag($allPartialHtml);
        $this->assertStringContainsString('data-parafiscal-settled="0"', $allPartialTag);
        $this->assertStringContainsString('bg-rose-100', $allPartialTag);
        $allPartialPop = $this->decodePopoverFromTag($allPartialTag);
        $this->assertSame('Pending (1/2 Settled)', $allPartialPop['status']);

        $prop1606Html = $this->getReservations(
            query: ['view' => 'calendar', 'month' => '2026-04', 'property_id' => '1606'],
            role: 'admin',
            now: new DateTimeImmutable('2026-04-15 10:00:00', new DateTimeZone('America/Bogota'))
        )->getBody();
        $p1606Tag = $this->extractParafiscalPillTag($prop1606Html);
        $this->assertStringContainsString('data-parafiscal-status="settled"', $p1606Tag);
        $this->assertStringContainsString('data-parafiscal-settled="1"', $p1606Tag);
        $this->assertStringContainsString('bg-emerald-100 text-emerald-800', $p1606Tag);

        // 4. Fully settled (both 1606 and 1707 settled): emerald pill on All Properties
        $this->insertSettledParafiscal('1707', '2026-Q1');
        $settledHtml = $this->getReservations(
            query: ['view' => 'calendar', 'month' => '2026-04'],
            role: 'admin',
            now: new DateTimeImmutable('2026-04-15 10:00:00', new DateTimeZone('America/Bogota'))
        )->getBody();
        $settledTag = $this->extractParafiscalPillTag($settledHtml);
        $this->assertStringContainsString('data-parafiscal-status="settled"', $settledTag);
        $this->assertStringContainsString('data-parafiscal-settled="1"', $settledTag);
        $this->assertStringContainsString('bg-emerald-100 text-emerald-800', $settledTag);
        $settledPop = $this->decodePopoverFromTag($settledTag);
        $this->assertSame('Settled', $settledPop['status']);
        $this->assertTrue($settledPop['isSettled']);

        // 5. Non-due-date month (May 2026) emits zero Parafiscal milestone pills
        $mayHtml = $this->getReservations(query: ['view' => 'calendar', 'month' => '2026-05'], role: 'admin')->getBody();
        $this->assertStringNotContainsString('data-calendar-parafiscal-pill', $mayHtml);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function fourRoleRbacMatrixProvider(): array
    {
        return [
            'viewer (non-privileged)' => ['viewer', false],
            'manager (non-privileged)' => ['manager', false],
            'admin (privileged)' => ['admin', true],
            'superadmin (privileged)' => ['superadmin', true],
        ];
    }

    #[DataProvider('fourRoleRbacMatrixProvider')]
    public function testFourRoleRbacMatrixStrictlyGatesParafiscalMilestonesAndFinancialReportLinks(
        string $role,
        bool $expectPrivilegedParafiscal
    ): void {
        // Test BOTH full-page HTML and HTMX calendar partial in a Parafiscal due-date month (April 2026)
        $fullResp = $this->getReservations(query: ['view' => 'calendar', 'month' => '2026-04'], role: $role);
        $partialResp = $this->getReservations(
            query: ['view' => 'calendar', 'month' => '2026-04'],
            server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'reservation-calendar-container'],
            role: $role
        );

        $this->assertSame(200, $fullResp->getStatusCode());
        $this->assertSame(200, $partialResp->getStatusCode());

        foreach ([$fullResp->getBody(), $partialResp->getBody()] as $html) {
            // Holidays and Seasonal Rate Tier layers are accessible to all 4 roles
            $this->assertStringContainsString('data-calendar-holiday="true"', $html);
            $this->assertStringContainsString('data-holiday-name="Jueves Santo"', $html);
            $this->assertStringContainsString('data-calendar-rate-row="1606"', $html);

            if ($expectPrivilegedParafiscal) {
                $this->assertStringContainsString('data-calendar-parafiscal-pill="true"', $html);
                $this->assertStringContainsString('data-parafiscal-period="2026-Q1"', $html);
                $this->assertStringContainsString(ParafiscalPeriod::DEEP_LINK_URL, $html);
                $this->assertStringContainsString('&quot;type&quot;:&quot;parafiscal&quot;', $html);
            } else {
                // Strictly omitted for manager and viewer across HTML and popover payloads
                $this->assertStringNotContainsString('data-calendar-parafiscal-pill', $html);
                $this->assertStringNotContainsString('data-parafiscal-period', $html);
                $this->assertStringNotContainsString('/financial-report', $html);
                $this->assertStringNotContainsString('FONTUR', $html);
                $this->assertStringNotContainsString('&quot;type&quot;:&quot;parafiscal&quot;', $html);
            }
        }
    }

    #[DataProvider('fourRoleRbacMatrixProvider')]
    public function testParafiscalDueDateSpilloverIntoFollowingMonthRendersForPrivilegedRolesOnly(
        string $role,
        bool $expectPrivilegedParafiscal
    ): void {
        // 2026-Q4 20th Colombian business day spills past January 2027 into 2027-02-01
        $q4DueDate = ColombianStatutoryCalendar::calculateQuarterDueDate('2026-Q4');
        $this->assertSame('2027-02-01', $q4DueDate);

        $clock = new DateTimeImmutable('2027-01-20 10:00:00', new DateTimeZone('America/Bogota'));

        // January 2027 must NOT show 2026-Q4 pill because due date lands in February 2027
        $janResp = $this->getReservations(
            query: ['view' => 'calendar', 'month' => '2027-01'],
            role: $role,
            now: $clock
        );
        $this->assertSame(200, $janResp->getStatusCode());
        $this->assertStringNotContainsString('data-calendar-parafiscal-pill', $janResp->getBody());

        // February 2027 MUST show 2026-Q4 pill on 2027-02-01 for admin/superadmin, hidden for manager/viewer
        $febFullResp = $this->getReservations(
            query: ['view' => 'calendar', 'month' => '2027-02'],
            role: $role,
            now: $clock
        );
        $febPartialResp = $this->getReservations(
            query: ['view' => 'calendar', 'month' => '2027-02'],
            server: ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'reservation-calendar-container'],
            role: $role,
            now: $clock
        );
        $this->assertSame(200, $febFullResp->getStatusCode());
        $this->assertSame(200, $febPartialResp->getStatusCode());

        foreach ([$febFullResp->getBody(), $febPartialResp->getBody()] as $html) {
            if ($expectPrivilegedParafiscal) {
                $pillTag = $this->extractParafiscalPillTag($html);
                $this->assertStringContainsString('data-parafiscal-period="2026-Q4"', $pillTag);
                $this->assertStringContainsString('data-parafiscal-status="pending"', $pillTag);
                $this->assertStringContainsString('href="' . ParafiscalPeriod::DEEP_LINK_URL . '"', $pillTag);

                $popover = $this->decodePopoverFromTag($pillTag);
                $this->assertSame('parafiscal', $popover['type']);
                $this->assertSame('2026-Q4', $popover['periodKey']);
                $this->assertSame('2027-02-01', $popover['dueDate']);
            } else {
                $this->assertStringNotContainsString('data-calendar-parafiscal-pill', $html);
                $this->assertStringNotContainsString('data-parafiscal-period', $html);
                $this->assertStringNotContainsString('/financial-report', $html);
                $this->assertStringNotContainsString('FONTUR', $html);
            }
        }
    }
}
