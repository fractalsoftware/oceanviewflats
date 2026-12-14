<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Http\Response;
use OceanViewFlats\Admin\Repository\AdminCalendarBlockRepository;
use OceanViewFlats\Admin\Tests\Support\AdminDatabaseTestHelper;
use OceanViewFlats\Domain\Fulfillment\CondominiumClearance;
use OceanViewFlats\Domain\Fulfillment\PdoCondominiumClearanceRepository;
use OceanViewFlats\Domain\Privacy\PiiRedactionServiceInterface;
use OceanViewFlats\Domain\Reservation\ChannelBlock;
use OceanViewFlats\Domain\Reservation\Dashboard\AlertType;
use OceanViewFlats\Domain\Reservation\Dashboard\PdoOperationalAlertDismissalRepository;
use OceanViewFlats\Domain\Reservation\InMemoryChannelBlockSource;
use OceanViewFlats\Domain\Reservation\PdoMaintenanceBlockRepository;
use OceanViewFlats\Domain\Reservation\PdoReservationRepository;
use OceanViewFlats\Domain\Reservation\ReservationLedger;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Full-kernel in-process HTTP integration tests for Ticket #403:
 * - Same-day Turnover Indicators (day-1 checkout stubs & mid-month turnarounds, PII-redaction safe)
 * - Operational Warning Indicators (incomplete Guest Registry, failed Condominium Clearance Sync,
 *   un-onboarded Channel Blocks) vs dismissed alerts & past Concluded Reservations
 * - Month Summary Strip (CalendarMonthSummary) honoring canonical Available Night / Occupied Night
 *   rules and Property Filter scoping
 * - Non-destructive Highlight / Dim Filter (Booking Source, Registry Pending, combined, and Clear)
 */
final class ReservationCalendarOperationalSignalsTest extends TestCase
{
    private PDO $pdo;
    private DateTimeImmutable $fixedNow;
    private InMemoryChannelBlockSource $channelBlockSource;
    private PdoReservationRepository $reservationRepo;
    private PdoMaintenanceBlockRepository $maintenanceBlockRepo;
    private PdoCondominiumClearanceRepository $clearanceRepo;
    private PdoOperationalAlertDismissalRepository $dismissalRepo;
    private ReservationLedger $ledger;
    private AdminApp $app;

    /** @var array<string, mixed> */
    private array $adminSession;

    protected function setUp(): void
    {
        $this->pdo = AdminDatabaseTestHelper::createDatabaseWithDefaultAdmin();
        $this->fixedNow = new DateTimeImmutable('2026-05-15 14:00:00', new DateTimeZone('America/Bogota'));

        $this->reservationRepo = new PdoReservationRepository($this->pdo);
        $this->maintenanceBlockRepo = new PdoMaintenanceBlockRepository($this->pdo);
        $this->clearanceRepo = new PdoCondominiumClearanceRepository($this->pdo);
        $this->dismissalRepo = new PdoOperationalAlertDismissalRepository($this->pdo);
        $this->channelBlockSource = new InMemoryChannelBlockSource();
        $this->ledger = new ReservationLedger(
            repository: $this->reservationRepo,
            channelBlockSource: $this->channelBlockSource,
            maintenanceBlockSource: $this->maintenanceBlockRepo
        );

        $this->app = AdminApp::createDefault($this->pdo, [
            'reservation_repository' => $this->reservationRepo,
            'maintenance_block_repository' => $this->maintenanceBlockRepo,
            'condominium_clearance_repository' => $this->clearanceRepo,
            'alert_dismissal_repository' => $this->dismissalRepo,
            'ledger' => $this->ledger,
            'calendar_now' => $this->fixedNow,
        ]);

        $this->adminSession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Admin Operator',
            'admin_user_email' => 'admin@oceanviewflats.com',
            'admin_user_role' => 'admin',
            'csrf_token' => 'test-csrf-token-403',
        ];
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $server
     */
    private function getCalendar(array $query = [], array $server = [], string $role = 'admin'): Response
    {
        $session = $this->adminSession;
        $session['admin_user_role'] = $role;

        return $this->app->handle(
            new Request(
                'GET',
                '/reservations',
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
            'reservation_uid' => 'res-403-' . bin2hex(random_bytes(4)),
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
            'registry_completed' => 1,
            'pii_redacted_at' => null,
            'created_at' => $this->toDbTimestamp($this->fixedNow),
        ];

        $row = array_merge($defaults, $overrides);
        $stmt = $this->pdo->prepare(
            'INSERT INTO reservations (
                reservation_uid, property_id, guest_name, guest_email, guest_phone,
                check_in, check_out, total_price, status, payment_method_id,
                source, channel_block_uid, external_confirmation_code, registry_completed,
                pii_redacted_at, created_at
            ) VALUES (
                :reservation_uid, :property_id, :guest_name, :guest_email, :guest_phone,
                :check_in, :check_out, :total_price, :status, :payment_method_id,
                :source, :channel_block_uid, :external_confirmation_code, :registry_completed,
                :pii_redacted_at, :created_at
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

    private function insertFailedClearance(
        string $reservationUid,
        string $propertyId,
        string $errorMessage = 'Portal timeout'
    ): void {
        $this->clearanceRepo->save(new CondominiumClearance(
            id: null,
            reservationUid: $reservationUid,
            propertyId: $propertyId,
            status: CondominiumClearance::STATUS_FAILED,
            clearanceNumber: null,
            errorMessage: $errorMessage,
            requestPayload: null,
            attempts: 2,
            lastAttemptAt: '2026-05-15 10:00:00',
            syncedAt: null
        ));
    }

    private function toDbTimestamp(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }

    private function createXPath(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($dom);
    }

    private function xpathCount(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        $this->assertNotFalse($nodes, "Invalid XPath expression: {$expression}");

        return $nodes->length;
    }

    private function requireBarById(DOMXPath $xpath, string $barId): DOMElement
    {
        $nodes = $xpath->query(sprintf('//*[@data-calendar-bar="true" and @data-bar-id="%s"]', $barId));
        $this->assertNotFalse($nodes);
        $this->assertSame(1, $nodes->length, "Expected exactly 1 calendar bar for ID {$barId}");
        $node = $nodes->item(0);
        $this->assertInstanceOf(DOMElement::class, $node);

        return $node;
    }

    public function testDayOneAndMidMonthTurnoverIndicatorsRenderWithBlueMarkersAndPopover(): void
    {
        // Day-1 turnover on Property 1606: prior-month PII-redacted stay checking out May 1 + May 1 check-in
        $this->insertReservation([
            'reservation_uid' => 'res-day1-out',
            'property_id' => '1606',
            'guest_name' => PiiRedactionServiceInterface::REDACTED_GUEST_NAME,
            'check_in' => '2026-04-27',
            'check_out' => '2026-05-01',
            'pii_redacted_at' => '2026-05-02 01:00:00',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-day1-in',
            'property_id' => '1606',
            'guest_name' => 'Elena Morales',
            'check_in' => '2026-05-01',
            'check_out' => '2026-05-05',
        ]);
        // Mid-month turnover on Property 1606 (May 5)
        $this->insertReservation([
            'reservation_uid' => 'res-mid-in',
            'property_id' => '1606',
            'guest_name' => 'Carlos Ruiz',
            'check_in' => '2026-05-05',
            'check_out' => '2026-05-09',
        ]);
        // Mid-month turnover on Property 1707 (May 16)
        $this->insertReservation([
            'reservation_uid' => 'res-1707-out',
            'property_id' => '1707',
            'guest_name' => 'Sofia Castro',
            'check_in' => '2026-05-12',
            'check_out' => '2026-05-16',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-1707-in',
            'property_id' => '1707',
            'guest_name' => 'David Gomez',
            'check_in' => '2026-05-16',
            'check_out' => '2026-05-20',
        ]);
        // Cancelled checkout on May 20 must NOT trigger a Turnover Indicator with a May 20 check-in
        $this->insertReservation([
            'reservation_uid' => 'res-cancelled-out',
            'property_id' => '1606',
            'guest_name' => 'Void Guest',
            'check_in' => '2026-05-17',
            'check_out' => '2026-05-20',
            'status' => 'cancelled',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-may20-in',
            'property_id' => '1606',
            'guest_name' => 'Laura Perez',
            'check_in' => '2026-05-20',
            'check_out' => '2026-05-23',
        ]);
        // Maintenance Block ending May 26 + check-in May 26 must NOT trigger a Turnover Indicator
        $this->insertMaintenanceBlock('1707', '2026-05-23', '2026-05-26', 'AC Maintenance');
        $this->insertReservation([
            'reservation_uid' => 'res-after-maint',
            'property_id' => '1707',
            'guest_name' => 'Mateo Silva',
            'check_in' => '2026-05-26',
            'check_out' => '2026-05-29',
        ]);

        $response = $this->getCalendar();
        $this->assertSame(200, $response->getStatusCode());
        $xpath = $this->createXPath($response->getBody());

        $turnovers = $xpath->query('//*[@data-calendar-turnover="true"]');
        $this->assertNotFalse($turnovers);
        $this->assertSame(3, $turnovers->length, 'Expected 3 Turnover Indicators (1606 May 1, 1606 May 5, 1707 May 16)');

        // Verify Day-1 Turnover Indicator (Property 1606, 2026-05-01)
        $day1Node = $xpath->query('//*[@data-calendar-turnover="true" and @data-property-id="1606" and @data-date="2026-05-01"]');
        $this->assertNotFalse($day1Node);
        $this->assertSame(1, $day1Node->length);
        $day1El = $day1Node->item(0);
        $this->assertInstanceOf(DOMElement::class, $day1El);
        $this->assertStringContainsString('bg-blue-600', $day1El->getAttribute('class'));

        $day1Payload = json_decode($day1El->getAttribute('data-calendar-popover'), true);
        $this->assertIsArray($day1Payload);
        $this->assertSame('turnover', $day1Payload['type']);
        $this->assertSame('Turnover', $day1Payload['status']);
        $this->assertSame('2026-05-01', $day1Payload['date']);
        $this->assertSame([PiiRedactionServiceInterface::REDACTED_GUEST_NAME], $day1Payload['departingGuests']);
        $this->assertSame(['Elena Morales'], $day1Payload['arrivingGuests']);

        // Verify mid-month Turnover Indicator on Property 1707 (2026-05-16)
        $mid1707 = $xpath->query('//*[@data-calendar-turnover="true" and @data-property-id="1707" and @data-date="2026-05-16"]');
        $this->assertNotFalse($mid1707);
        $this->assertSame(1, $mid1707->length);
        $mid1707El = $mid1707->item(0);
        $this->assertInstanceOf(DOMElement::class, $mid1707El);
        $midPayload = json_decode($mid1707El->getAttribute('data-calendar-popover'), true);
        $this->assertIsArray($midPayload);
        $this->assertSame(['Sofia Castro'], $midPayload['departingGuests']);
        $this->assertSame(['David Gomez'], $midPayload['arrivingGuests']);

        // Verify background cell turnover attribute
        $day1Cell = $xpath->query('//*[@data-calendar-cell="true" and @data-property-id="1606" and @data-date="2026-05-01" and @data-turnover="1"]');
        $this->assertNotFalse($day1Cell);
        $this->assertSame(1, $day1Cell->length);

        // Verify Month Summary Strip turnover counts across Property Filters
        $summaryAll = $xpath->query('//*[@data-summary-turnovers="3"]');
        $this->assertNotFalse($summaryAll);
        $this->assertSame(1, $summaryAll->length);

        $resp1606 = $this->getCalendar(['property_id' => '1606']);
        $xpath1606 = $this->createXPath($resp1606->getBody());
        $summary1606 = $xpath1606->query('//*[@data-summary-turnovers="2"]');
        $this->assertNotFalse($summary1606);
        $this->assertSame(1, $summary1606->length);

        $resp1707 = $this->getCalendar(['property_id' => '1707']);
        $xpath1707 = $this->createXPath($resp1707->getBody());
        $summary1707 = $xpath1707->query('//*[@data-summary-turnovers="1"]');
        $this->assertNotFalse($summary1707);
        $this->assertSame(1, $summary1707->length);
    }

    public function testOperationalWarningIndicatorsGateActiveVsDismissedVsConcludedAndChannelBlocks(): void
    {
        // A. Active upcoming Confirmed Reservation within 7-day lookahead with incomplete Guest Registry (1606)
        $this->insertReservation([
            'reservation_uid' => 'res-warn-reg',
            'property_id' => '1606',
            'guest_name' => 'Ana Upcoming',
            'check_in' => '2026-05-18',
            'check_out' => '2026-05-21',
            'registry_completed' => 0,
        ]);

        // B. Active Confirmed Reservation with failed Condominium Clearance Sync (1606)
        $this->insertReservation([
            'reservation_uid' => 'res-warn-clr',
            'property_id' => '1606',
            'guest_name' => 'Bruno Clearance',
            'check_in' => '2026-05-21',
            'check_out' => '2026-05-24',
            'registry_completed' => 1,
        ]);
        $this->insertFailedClearance('res-warn-clr', '1606', 'Huesped Manager 503');

        // C. Far-future Confirmed Reservation (> 7-day lookahead) with incomplete Guest Registry — no warning yet
        $this->insertReservation([
            'reservation_uid' => 'res-far-future',
            'property_id' => '1606',
            'guest_name' => 'Far Future Guest',
            'check_in' => '2026-05-27',
            'check_out' => '2026-05-30',
            'registry_completed' => 0,
        ]);

        // D. Upcoming Confirmed Reservation whose incomplete Guest Registry alert was dismissed (1707)
        $this->insertReservation([
            'reservation_uid' => 'res-dismissed-reg',
            'property_id' => '1707',
            'guest_name' => 'Dismissed Reg Guest',
            'check_in' => '2026-05-16',
            'check_out' => '2026-05-19',
            'registry_completed' => 0,
        ]);
        $this->dismissalRepo->dismiss(
            alertId: AlertType::registryAlertId('res-dismissed-reg'),
            alertType: AlertType::INCOMPLETE_GUEST_REGISTRY->value,
            propertyId: '1707',
            reservationUid: 'res-dismissed-reg',
            dismissedBy: 1
        );

        // E. Upcoming Confirmed Reservation whose failed Clearance alert was dismissed (1707)
        $this->insertReservation([
            'reservation_uid' => 'res-dismissed-clr',
            'property_id' => '1707',
            'guest_name' => 'Dismissed Clr Guest',
            'check_in' => '2026-05-24',
            'check_out' => '2026-05-27',
            'registry_completed' => 1,
        ]);
        $this->insertFailedClearance('res-dismissed-clr', '1707', 'Portal timeout');
        $this->dismissalRepo->dismiss(
            alertId: AlertType::clearanceAlertId('res-dismissed-clr'),
            alertType: AlertType::FAILED_CONDOMINIUM_CLEARANCE->value,
            propertyId: '1707',
            reservationUid: 'res-dismissed-clr',
            dismissedBy: 1
        );

        // F. Past Concluded Reservation with BOTH incomplete Guest Registry AND failed Clearance — suppressed!
        $this->insertReservation([
            'reservation_uid' => 'res-concluded-past',
            'property_id' => '1606',
            'guest_name' => 'Past Guest',
            'check_in' => '2026-05-02',
            'check_out' => '2026-05-06',
            'registry_completed' => 0,
        ]);
        $this->insertFailedClearance('res-concluded-past', '1606', 'Old sync failure');

        // G. Active un-onboarded Airbnb Channel Block (1707) — displays rose Operational Warning Indicator
        $activeChannelBlock = new ChannelBlock('1707', '2026-05-19', '2026-05-22', 'airbnb', 'Reserved');
        // H. Dismissed un-onboarded Airbnb Channel Block (1707) — warning dot suppressed
        $dismissedChannelBlock = new ChannelBlock('1707', '2026-05-28', '2026-05-30', 'airbnb', 'Reserved');
        // I. Past un-onboarded Airbnb Channel Block (1606) — warning dot suppressed
        $pastChannelBlock = new ChannelBlock('1606', '2026-05-07', '2026-05-10', 'airbnb', 'Reserved');

        $this->channelBlockSource->addBlock($activeChannelBlock);
        $this->channelBlockSource->addBlock($dismissedChannelBlock);
        $this->channelBlockSource->addBlock($pastChannelBlock);
        $this->dismissalRepo->dismiss(
            alertId: AlertType::channelBlockAlertId($dismissedChannelBlock->uid()),
            alertType: AlertType::UNONBOARDED_CHANNEL_BLOCK->value,
            propertyId: '1707',
            reservationUid: null,
            dismissedBy: 1
        );

        $response = $this->getCalendar();
        $this->assertSame(200, $response->getStatusCode());
        $xpath = $this->createXPath($response->getBody());

        // A. Incomplete Guest Registry bar has rose dot + popover warning
        $regBar = $this->requireBarById($xpath, 'res-warn-reg');
        $this->assertSame('1', $regBar->getAttribute('data-has-warning'));
        $regDot = $xpath->query('.//*[@data-calendar-warning="true"]', $regBar);
        $this->assertNotFalse($regDot);
        $this->assertSame(1, $regDot->length);
        $regPayload = json_decode($regBar->getAttribute('data-calendar-popover'), true);
        $this->assertIsArray($regPayload);
        $this->assertTrue($regPayload['hasWarning']);
        $this->assertStringContainsString('Incomplete Guest Registry', implode(' ', $regPayload['warnings']));

        // B. Failed Condominium Clearance bar has rose dot + popover warning
        $clrBar = $this->requireBarById($xpath, 'res-warn-clr');
        $this->assertSame('1', $clrBar->getAttribute('data-has-warning'));
        $clrDot = $xpath->query('.//*[@data-calendar-warning="true"]', $clrBar);
        $this->assertNotFalse($clrDot);
        $this->assertSame(1, $clrDot->length);
        $clrPayload = json_decode($clrBar->getAttribute('data-calendar-popover'), true);
        $this->assertIsArray($clrPayload);
        $this->assertTrue($clrPayload['hasWarning']);
        $this->assertStringContainsString('Condominium Clearance Sync failed: Huesped Manager 503', implode(' ', $clrPayload['warnings']));

        // C, D, E, F: No Operational Warning Indicator dot
        foreach (['res-far-future', 'res-dismissed-reg', 'res-dismissed-clr', 'res-concluded-past'] as $cleanUid) {
            $bar = $this->requireBarById($xpath, $cleanUid);
            $this->assertSame('0', $bar->getAttribute('data-has-warning'), "Expected no warning on {$cleanUid}");
            $dots = $xpath->query('.//*[@data-calendar-warning="true"]', $bar);
            $this->assertNotFalse($dots);
            $this->assertSame(0, $dots->length, "Expected 0 warning dots on {$cleanUid}");
        }

        // G. Active un-onboarded Channel Block has rose warning dot + popover warning
        $activeCbBar = $this->requireBarById($xpath, $activeChannelBlock->uid());
        $this->assertSame('1', $activeCbBar->getAttribute('data-has-warning'));
        $activeCbDot = $xpath->query('.//*[@data-calendar-warning="true"]', $activeCbBar);
        $this->assertNotFalse($activeCbDot);
        $this->assertSame(1, $activeCbDot->length);
        $cbPayload = json_decode($activeCbBar->getAttribute('data-calendar-popover'), true);
        $this->assertIsArray($cbPayload);
        $this->assertTrue($cbPayload['hasWarning']);
        $this->assertStringContainsString('Un-onboarded Airbnb Channel Block', implode(' ', $cbPayload['warnings']));

        // H & I: Dismissed and past Channel Blocks suppress rose warning dot
        foreach ([$dismissedChannelBlock->uid(), $pastChannelBlock->uid()] as $cbUid) {
            $bar = $this->requireBarById($xpath, $cbUid);
            $this->assertSame('0', $bar->getAttribute('data-has-warning'));
            $dots = $xpath->query('.//*[@data-calendar-warning="true"]', $bar);
            $this->assertNotFalse($dots);
            $this->assertSame(0, $dots->length);
        }

        // Verify Month Summary Strip warning & channel block counts across Property Filter scopes
        $allWarnEl = $xpath->query('//*[@data-summary-warnings="3"]');
        $this->assertNotFalse($allWarnEl);
        $this->assertSame(1, $allWarnEl->length, 'All properties: 2 reservation warnings + 1 active channel block warning = 3');

        $allCbEl = $xpath->query('//*[@data-summary-channel-blocks="3"]');
        $this->assertNotFalse($allCbEl);
        $this->assertSame(1, $allCbEl->length);

        // Scoped to Property 1606: 2 reservation warnings, 1 un-onboarded channel block (past)
        $xpath1606 = $this->createXPath($this->getCalendar(['property_id' => '1606'])->getBody());
        $warn1606 = $xpath1606->query('//*[@data-summary-warnings="2"]');
        $this->assertNotFalse($warn1606);
        $this->assertSame(1, $warn1606->length);
        $cb1606 = $xpath1606->query('//*[@data-summary-channel-blocks="1"]');
        $this->assertNotFalse($cb1606);
        $this->assertSame(1, $cb1606->length);

        // Scoped to Property 1707: 1 active channel block warning, 2 un-onboarded channel blocks
        $xpath1707 = $this->createXPath($this->getCalendar(['property_id' => '1707'])->getBody());
        $warn1707 = $xpath1707->query('//*[@data-summary-warnings="1"]');
        $this->assertNotFalse($warn1707);
        $this->assertSame(1, $warn1707->length);
        $cb1707 = $xpath1707->query('//*[@data-summary-channel-blocks="2"]');
        $this->assertNotFalse($cb1707);
        $this->assertSame(1, $cb1707->length);
    }

    public function testMonthSummaryStripHonorsCanonicalAvailableAndOccupiedNightRulesAndPropertyFilter(): void
    {
        // May 2026 has 31 calendar Nights.
        // Property 1606:
        // - Confirmed Direct Online stay: May 1 -> May 11 (10 commercial Occupied Nights)
        // - Confirmed External OTA stay: May 11 -> May 16 (5 commercial Occupied Nights + 1 Turnover on May 11)
        // - Maintenance Block: May 16 -> May 21 (5 deducted Nights)
        // - Confirmed Owner Stay: May 21 -> May 27 (6 deducted Nights)
        // - Active Pending hold: May 28 -> May 30 (2 pending Nights — excluded from Occupied & Deducted)
        // => Occupied = 15, Available = 31 - 5 - 6 = 20, Occupancy = 75.0%
        $this->insertReservation([
            'reservation_uid' => 'res-1606-web',
            'property_id' => '1606',
            'source' => 'web',
            'check_in' => '2026-05-01',
            'check_out' => '2026-05-11',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-1606-abnb',
            'property_id' => '1606',
            'source' => 'airbnb',
            'check_in' => '2026-05-11',
            'check_out' => '2026-05-16',
        ]);
        $this->insertMaintenanceBlock('1606', '2026-05-16', '2026-05-21', 'Plumbing Upgrade');
        $this->insertReservation([
            'reservation_uid' => 'res-1606-owner',
            'property_id' => '1606',
            'source' => 'owner_stay',
            'total_price' => 0.0,
            'check_in' => '2026-05-21',
            'check_out' => '2026-05-27',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-1606-pending',
            'property_id' => '1606',
            'source' => 'web',
            'status' => 'pending_payment',
            'check_in' => '2026-05-28',
            'check_out' => '2026-05-30',
            'created_at' => $this->toDbTimestamp($this->fixedNow->modify('-5 minutes')),
        ]);

        // Property 1707:
        // - Cross-month Confirmed Bank Wire: Apr 29 -> May 5 (4 Nights in May)
        // - Cross-month Confirmed Direct Online: May 29 -> Jun 3 (3 Nights in May)
        // - Un-onboarded Channel Block: May 10 -> May 14 (NOT counted as commercial Occupied Nights)
        // - Cancelled stay: May 15 -> May 20 (excluded)
        // => Occupied = 7, Available = 31, Occupancy = round(7/31*100, 1) = 22.6%
        $this->insertReservation([
            'reservation_uid' => 'res-1707-cross-start',
            'property_id' => '1707',
            'source' => 'bank_transfer',
            'check_in' => '2026-04-29',
            'check_out' => '2026-05-05',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-1707-cross-end',
            'property_id' => '1707',
            'source' => 'web',
            'check_in' => '2026-05-29',
            'check_out' => '2026-06-03',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-1707-cancelled',
            'property_id' => '1707',
            'source' => 'web',
            'status' => 'cancelled',
            'check_in' => '2026-05-15',
            'check_out' => '2026-05-20',
        ]);
        $this->channelBlockSource->addBlock(
            new ChannelBlock('1707', '2026-05-10', '2026-05-14', 'airbnb', 'Reserved')
        );

        // All Properties scope
        $htmlAll = $this->getCalendar()->getBody();
        $xpathAll = $this->createXPath($htmlAll);

        $strip = $xpathAll->query('//*[@data-calendar-month-summary="true"]');
        $this->assertNotFalse($strip);
        $this->assertSame(1, $strip->length);

        $prop1606Metric = $xpathAll->query('//*[@data-summary-property="1606"]');
        $this->assertNotFalse($prop1606Metric);
        $this->assertSame(1, $prop1606Metric->length);
        $el1606 = $prop1606Metric->item(0);
        $this->assertInstanceOf(DOMElement::class, $el1606);
        $this->assertSame('15', $el1606->getAttribute('data-occupied-nights'));
        $this->assertSame('20', $el1606->getAttribute('data-available-nights'));
        $this->assertSame('11', $el1606->getAttribute('data-deducted-nights'));
        $this->assertSame('75.0', $el1606->getAttribute('data-occupancy-pct'));
        $this->assertStringContainsString('15/20', $el1606->textContent);
        $this->assertStringContainsString('75.0%', $el1606->textContent);

        $prop1707Metric = $xpathAll->query('//*[@data-summary-property="1707"]');
        $this->assertNotFalse($prop1707Metric);
        $this->assertSame(1, $prop1707Metric->length);
        $el1707 = $prop1707Metric->item(0);
        $this->assertInstanceOf(DOMElement::class, $el1707);
        $this->assertSame('7', $el1707->getAttribute('data-occupied-nights'));
        $this->assertSame('31', $el1707->getAttribute('data-available-nights'));
        $this->assertSame('0', $el1707->getAttribute('data-deducted-nights'));
        $this->assertSame('22.6', $el1707->getAttribute('data-occupancy-pct'));

        // Scoped to Property 1606: only Property 1606 appears in Month Summary Strip
        $xpath1606 = $this->createXPath($this->getCalendar(['property_id' => '1606'])->getBody());
        $this->assertSame(1, $this->xpathCount($xpath1606, '//*[@data-summary-property="1606"]'));
        $this->assertSame(0, $this->xpathCount($xpath1606, '//*[@data-summary-property="1707"]'));
        $this->assertSame(1, $this->xpathCount($xpath1606, '//*[@data-summary-turnovers="1"]'));

        // Scoped to Property 1707: only Property 1707 appears in Month Summary Strip
        $xpath1707 = $this->createXPath($this->getCalendar(['property_id' => '1707'])->getBody());
        $this->assertSame(0, $this->xpathCount($xpath1707, '//*[@data-summary-property="1606"]'));
        $this->assertSame(1, $this->xpathCount($xpath1707, '//*[@data-summary-property="1707"]'));
        $this->assertSame(1, $this->xpathCount($xpath1707, '//*[@data-summary-turnovers="0"]'));
    }

    public function testNonDestructiveHighlightDimFilterByBookingSourceRegistryPendingCombinedAndClear(): void
    {
        $this->insertReservation([
            'reservation_uid' => 'res-direct-done',
            'property_id' => '1606',
            'source' => 'web',
            'registry_completed' => 1,
            'check_in' => '2026-05-16',
            'check_out' => '2026-05-18',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-ext-pending',
            'property_id' => '1606',
            'source' => 'airbnb',
            'registry_completed' => 0,
            'check_in' => '2026-05-19',
            'check_out' => '2026-05-22',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-manual-pending',
            'property_id' => '1606',
            'source' => 'bank_transfer',
            'registry_completed' => 0,
            'check_in' => '2026-05-23',
            'check_out' => '2026-05-25',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-concluded-ext',
            'property_id' => '1707',
            'source' => 'airbnb',
            'registry_completed' => 0,
            'check_in' => '2026-05-02',
            'check_out' => '2026-05-05',
        ]);
        $maintId = $this->insertMaintenanceBlock('1707', '2026-05-10', '2026-05-13', 'Deep Clean');
        $channelBlock = new ChannelBlock('1707', '2026-05-26', '2026-05-29', 'airbnb', 'Reserved');
        $this->channelBlockSource->addBlock($channelBlock);

        $allBarIds = [
            'res-direct-done',
            'res-ext-pending',
            'res-manual-pending',
            'res-concluded-ext',
            (string) $maintId,
            $channelBlock->uid(),
        ];

        // 1. Highlight by Booking Source: external (Airbnb)
        $respSource = $this->getCalendar(
            ['highlight_source' => 'external'],
            ['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_TARGET' => 'reservation-calendar-container']
        );
        $this->assertSame(200, $respSource->getStatusCode());
        $htmlSource = $respSource->getBody();
        $this->assertStringNotContainsString('<!DOCTYPE html>', $htmlSource);
        $xpathSource = $this->createXPath($htmlSource);

        // Non-destructive: all 6 bars remain present in DOM
        foreach ($allBarIds as $id) {
            $bar = $this->requireBarById($xpathSource, $id);
            $expectedDimmed = in_array($id, ['res-ext-pending', 'res-concluded-ext'], true) ? '0' : '1';
            $this->assertSame($expectedDimmed, $bar->getAttribute('data-calendar-dimmed'), "Source filter dim mismatch on {$id}");
            if ($expectedDimmed === '1') {
                $this->assertStringContainsString('opacity-25', $bar->getAttribute('class'));
            } else {
                $this->assertStringNotContainsString('opacity-25', $bar->getAttribute('class'));
            }
        }

        // Clear button rendered and navigation preserves highlight_source
        $clearBtn = $xpathSource->query('//*[@data-calendar-highlight-clear="true"]');
        $this->assertNotFalse($clearBtn);
        $this->assertSame(1, $clearBtn->length);
        $clearEl = $clearBtn->item(0);
        $this->assertInstanceOf(DOMElement::class, $clearEl);
        $this->assertStringNotContainsString('highlight_source', $clearEl->getAttribute('href'));

        $nextBtn = $xpathSource->query('//*[@data-calendar-nav="next"]');
        $this->assertNotFalse($nextBtn);
        $nextEl = $nextBtn->item(0);
        $this->assertInstanceOf(DOMElement::class, $nextEl);
        $this->assertStringContainsString('highlight_source=external', $nextEl->getAttribute('href'));

        // 2. Highlight by Registry Pending
        $xpathReg = $this->createXPath($this->getCalendar(['highlight_registry' => 'pending'])->getBody());
        foreach ($allBarIds as $id) {
            $bar = $this->requireBarById($xpathReg, $id);
            // Only active non-concluded reservations with registry_completed=0 match
            $expectedDimmed = in_array($id, ['res-ext-pending', 'res-manual-pending'], true) ? '0' : '1';
            $this->assertSame($expectedDimmed, $bar->getAttribute('data-calendar-dimmed'), "Registry filter dim mismatch on {$id}");
            if ($expectedDimmed === '1') {
                $this->assertStringContainsString('opacity-25', $bar->getAttribute('class'));
            } else {
                $this->assertStringNotContainsString('opacity-25', $bar->getAttribute('class'));
            }
        }
        $regToggle = $xpathReg->query('//*[@data-calendar-highlight-registry="true" and @aria-pressed="true"]');
        $this->assertNotFalse($regToggle);
        $this->assertSame(1, $regToggle->length);

        // 3. Combined: highlight_source=external + highlight_registry=pending
        $xpathCombined = $this->createXPath($this->getCalendar([
            'highlight_source' => 'external',
            'highlight_registry' => 'pending',
        ])->getBody());
        foreach ($allBarIds as $id) {
            $bar = $this->requireBarById($xpathCombined, $id);
            $expectedDimmed = ($id === 'res-ext-pending') ? '0' : '1';
            $this->assertSame($expectedDimmed, $bar->getAttribute('data-calendar-dimmed'), "Combined filter dim mismatch on {$id}");
        }

        // 4. Cleared filter restores full opacity and removes Clear control
        $xpathCleared = $this->createXPath($this->getCalendar()->getBody());
        foreach ($allBarIds as $id) {
            $bar = $this->requireBarById($xpathCleared, $id);
            $this->assertSame('0', $bar->getAttribute('data-calendar-dimmed'));
            $this->assertStringNotContainsString('opacity-25', $bar->getAttribute('class'));
        }
        // Concluded reservation retains its normal muted opacity-60
        $concludedBar = $this->requireBarById($xpathCleared, 'res-concluded-ext');
        $this->assertStringContainsString('opacity-60', $concludedBar->getAttribute('class'));
        $this->assertSame(0, $this->xpathCount($xpathCleared, '//*[@data-calendar-highlight-clear="true"]'));
    }

    public function testReservationPopoverIncludesCondominiumClearanceStatusAcrossStates(): void
    {
        // 1. Synced Condominium Clearance with Clearance Number (#12345)
        $this->insertReservation([
            'reservation_uid' => 'res-clr-synced',
            'property_id' => '1606',
            'guest_name' => 'Synced Guest',
            'check_in' => '2026-05-16',
            'check_out' => '2026-05-18',
            'registry_completed' => 1,
        ]);
        $this->clearanceRepo->save(new CondominiumClearance(
            id: null,
            reservationUid: 'res-clr-synced',
            propertyId: '1606',
            status: CondominiumClearance::STATUS_SYNCED,
            clearanceNumber: '12345',
            errorMessage: null,
            requestPayload: null,
            attempts: 1,
            lastAttemptAt: '2026-05-15 09:00:00',
            syncedAt: '2026-05-15 09:00:05'
        ));

        // 2. Failed Condominium Clearance
        $this->insertReservation([
            'reservation_uid' => 'res-clr-failed',
            'property_id' => '1606',
            'guest_name' => 'Failed Clearance Guest',
            'check_in' => '2026-05-19',
            'check_out' => '2026-05-21',
            'registry_completed' => 1,
        ]);
        $this->insertFailedClearance('res-clr-failed', '1606', 'HTTP 502 Bad Gateway');

        // 3. Explicit Pending Condominium Clearance record
        $this->insertReservation([
            'reservation_uid' => 'res-clr-pending-record',
            'property_id' => '1606',
            'guest_name' => 'Pending Record Guest',
            'check_in' => '2026-05-22',
            'check_out' => '2026-05-24',
            'registry_completed' => 1,
        ]);
        $this->clearanceRepo->save(CondominiumClearance::createPending('res-clr-pending-record', '1606'));

        // 4. Guest Registry completed with no clearance record yet -> Pending
        $this->insertReservation([
            'reservation_uid' => 'res-clr-pending-implicit',
            'property_id' => '1707',
            'guest_name' => 'Registered Pending Guest',
            'check_in' => '2026-05-16',
            'check_out' => '2026-05-19',
            'registry_completed' => 1,
        ]);

        // 5. Guest Registry incomplete with no clearance record -> Awaiting Guest Registry
        $this->insertReservation([
            'reservation_uid' => 'res-clr-awaiting-reg',
            'property_id' => '1707',
            'guest_name' => 'Unregistered Guest',
            'check_in' => '2026-05-20',
            'check_out' => '2026-05-23',
            'registry_completed' => 0,
        ]);

        $response = $this->getCalendar();
        $this->assertSame(200, $response->getStatusCode());
        $xpath = $this->createXPath($response->getBody());

        $expectedStates = [
            'res-clr-synced' => ['Synced (#12345)', 'synced'],
            'res-clr-failed' => ['Failed', 'failed'],
            'res-clr-pending-record' => ['Pending', 'pending'],
            'res-clr-pending-implicit' => ['Pending', 'pending'],
            'res-clr-awaiting-reg' => ['Awaiting Guest Registry', 'awaiting_registry'],
        ];

        foreach ($expectedStates as $uid => [$expectedLabel, $expectedKey]) {
            $bar = $this->requireBarById($xpath, $uid);
            $payload = json_decode($bar->getAttribute('data-calendar-popover'), true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($payload);
            $this->assertSame($expectedLabel, $payload['clearance_status'] ?? null, "Unexpected clearance_status for {$uid}");
            $this->assertSame($expectedKey, $payload['clearanceStatusKey'] ?? null, "Unexpected clearanceStatusKey for {$uid}");
        }
    }
}
