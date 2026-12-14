<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Http\Response;
use OceanViewFlats\Admin\Repository\AdminCalendarBlockRepository;
use OceanViewFlats\Admin\Service\Calendar\CalendarTimelineBar;
use OceanViewFlats\Admin\Service\ReservationCalendarQueryService;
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
 * Full-kernel in-process HTTP integration tests for Ticket #401:
 * Maintenance Blocks, un-onboarded Channel Blocks, Channel Block Absorption (ADR 0007),
 * dynamic overlap sub-lane stacking, Reservation conflict indicators, ADR 0006 coexistence
 * & concluded immutability, Maintenance Block detail drawer RBAC across all 4 roles,
 * and OOB-safe live-refresh mutations from /reservations.
 */
final class ReservationCalendarBlocksAndSublanesTest extends TestCase
{
    private PDO $pdo;
    private DateTimeImmutable $fixedNow;
    private InMemoryChannelBlockSource $channelBlockSource;
    private PdoReservationRepository $reservationRepo;
    private PdoMaintenanceBlockRepository $maintenanceBlockRepo;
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

        $this->adminSession = [
            'admin_user_id' => 1,
            'admin_user_name' => 'Admin Operator',
            'admin_user_email' => 'admin@oceanviewflats.com',
            'admin_user_role' => 'admin',
            'csrf_token' => 'test-csrf-token-401',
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
            new Request('GET', '/reservations', query: array_merge(['view' => 'calendar', 'month' => '2026-05'], $query), server: $server),
            $session
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function insertReservation(array $overrides): void
    {
        $defaults = [
            'reservation_uid' => 'res-401-' . bin2hex(random_bytes(4)),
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
        string $reason,
        ?int $createdBy = 1
    ): int {
        $repo = new AdminCalendarBlockRepository($this->pdo);
        return $repo->createBlock($propertyId, $startDate, $endDate, $reason, $createdBy);
    }

    private function toDbTimestamp(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }

    public function testMaintenanceBlocksRenderWithHatchedStylingCrossMonthCuesAndPopover(): void
    {
        // Active in-month Maintenance Block on 1606
        $activeId = $this->insertMaintenanceBlock('1606', '2026-05-14', '2026-05-18', 'AC Compressor Replacement');
        // Concluded Maintenance Block ending on May 1 (morning departure stub) on 1707
        $stubId = $this->insertMaintenanceBlock('1707', '2026-04-28', '2026-05-01', 'April Deep Paint');
        // Cross-month upcoming Maintenance Block spanning into June on 1707
        $crossId = $this->insertMaintenanceBlock('1707', '2026-05-29', '2026-06-03', 'Balcony Waterproofing');

        $response = $this->getCalendar();
        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();

        // Active Maintenance Block: hatched styling, reason label, drawer link, popover JSON
        $this->assertStringContainsString('data-block-id="' . $activeId . '"', $html);
        $this->assertStringContainsString('data-entity-type="maintenance_block"', $html);
        $this->assertStringContainsString('calendar-bar-maintenance-hatch', $html);
        $this->assertStringContainsString('AC Compressor Replacement', $html);
        $this->assertStringContainsString('hx-get="/calendar-blocks/' . $activeId . '"', $html);
        $this->assertStringContainsString('hx-target="#drawer-container"', $html);

        // Day-1 stub block carries continues-prev and checkout-stub flags & concluded opacity
        $this->assertStringContainsString('data-block-id="' . $stubId . '"', $html);
        $this->assertMatchesRegularExpression(
            '/data-block-id="' . $stubId . '"[^>]*data-status="concluded"[^>]*data-continues-prev="true"[^>]*data-continues-next="false"[^>]*data-checkout-stub="true"/',
            $html
        );

        // Cross-month block into June carries continues-next="true"
        $this->assertStringContainsString('data-block-id="' . $crossId . '"', $html);
        $this->assertStringContainsString('Balcony Waterproofing', $html);
        $this->assertMatchesRegularExpression(
            '/data-block-id="' . $crossId . '"[^>]*data-continues-prev="false"[^>]*data-continues-next="true"/',
            $html
        );

        // Occupied Nights marked on Property 1606 for May 14..17 (and May 18 release date remains vacant)
        $this->assertMatchesRegularExpression('/data-property-id="1606"\s+data-date="2026-05-14"\s+data-occupied="1"/', $html);
        $this->assertMatchesRegularExpression('/data-property-id="1606"\s+data-date="2026-05-17"\s+data-occupied="1"/', $html);
        $this->assertMatchesRegularExpression('/data-property-id="1606"\s+data-date="2026-05-18"\s+data-occupied="0"/', $html);

        // Legend includes Maintenance Block, Channel Block, and Conflict swatches
        $this->assertStringContainsString('Maintenance Block', $html);
        $this->assertStringContainsString('Channel Block', $html);
        $this->assertStringContainsString('Conflict', $html);
    }

    public function testChannelBlockAbsorptionOmitsAbsorbedBlocksAndRendersUnonboardedBlocks(): void
    {
        // 1. Absorbed by matching External Reservation via channel_block_uid (ADR 0007)
        $absorbedExternal = new ChannelBlock('1606', '2026-05-04', '2026-05-07', 'airbnb');
        $this->channelBlockSource->addBlock($absorbedExternal);
        $this->insertReservation([
            'reservation_uid' => 'res-abnb-absorbed1',
            'property_id' => '1606',
            'guest_name' => 'Onboarded Airbnb Guest',
            'check_in' => '2026-05-04',
            'check_out' => '2026-05-07',
            'source' => 'airbnb',
            'channel_block_uid' => $absorbedExternal->uid(),
            'external_confirmation_code' => 'HMABSORB01',
        ]);

        // 2. Absorbed by matching Direct Reservation covering identical date range
        $absorbedDirect = new ChannelBlock('1606', '2026-05-10', '2026-05-13', 'airbnb');
        $this->channelBlockSource->addBlock($absorbedDirect);
        $this->insertReservation([
            'reservation_uid' => 'ovf_direct_absorb',
            'property_id' => '1606',
            'guest_name' => 'Direct Exact Match',
            'check_in' => '2026-05-10',
            'check_out' => '2026-05-13',
            'source' => 'web',
        ]);

        // 3. Un-onboarded Channel Block with a Cancelled Reservation on same dates -> must NOT be absorbed
        $unonboardedCancelled = new ChannelBlock('1707', '2026-05-18', '2026-05-21', 'airbnb');
        $this->channelBlockSource->addBlock($unonboardedCancelled);
        $this->insertReservation([
            'reservation_uid' => 'res-abnb-cancelled',
            'property_id' => '1707',
            'guest_name' => 'Cancelled Guest',
            'check_in' => '2026-05-18',
            'check_out' => '2026-05-21',
            'source' => 'airbnb',
            'status' => 'cancelled',
            'channel_block_uid' => $unonboardedCancelled->uid(),
        ]);

        // 4. Un-onboarded Channel Block with an EXPIRED Pending Reservation -> must NOT be absorbed
        $unonboardedExpired = new ChannelBlock('1707', '2026-05-23', '2026-05-26', 'airbnb');
        $this->channelBlockSource->addBlock($unonboardedExpired);
        $this->insertReservation([
            'reservation_uid' => 'ovf_expired_pending',
            'property_id' => '1707',
            'guest_name' => 'Expired Hold Guest',
            'check_in' => '2026-05-23',
            'check_out' => '2026-05-26',
            'source' => 'web',
            'status' => 'pending_payment',
            'created_at' => $this->toDbTimestamp($this->fixedNow->modify('-2 hours')),
        ]);

        $response = $this->getCalendar();
        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();

        // Absorbed Channel Blocks must be omitted
        $this->assertStringNotContainsString('data-channel-block-uid="' . $absorbedExternal->uid() . '"', $html);
        $this->assertStringNotContainsString('data-channel-block-uid="' . $absorbedDirect->uid() . '"', $html);

        // Both un-onboarded Channel Blocks render with dashed/hatched orange styling, Onboard cue, and pre-filled modal link
        foreach ([$unonboardedCancelled, $unonboardedExpired] as $cb) {
            $this->assertStringContainsString('data-channel-block-uid="' . $cb->uid() . '"', $html);
            $expectedUrl = '/reservations/new?' . http_build_query([
                'property_id' => $cb->propertyId,
                'check_in' => $cb->startDate,
                'check_out' => $cb->endDate,
                'source' => 'airbnb',
                'channel_block_uid' => $cb->uid(),
            ]);
            $this->assertStringContainsString('hx-get="' . htmlspecialchars($expectedUrl, ENT_QUOTES, 'UTF-8') . '"', $html);
        }

        $this->assertStringContainsString('calendar-bar-channel-hatch', $html);
        $this->assertStringContainsString('border-dashed border-orange-500', $html);
        $this->assertStringContainsString('data-channel-onboard-cue="true"', $html);
        $this->assertStringContainsString('hx-target="#modal-container"', $html);
    }

    public function testSameDayTurnoverRemainsSingleLaneWhileGenuineOverlapsStackIntoSubLanes(): void
    {
        // Property 1606: Back-to-back same-day Check-out (May 10) & Check-in (May 10) + Maintenance Block (May 13..15)
        $this->insertReservation([
            'reservation_uid' => 'res-turn-1',
            'property_id' => '1606',
            'guest_name' => 'Departing Guest',
            'check_in' => '2026-05-07',
            'check_out' => '2026-05-10',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-turn-2',
            'property_id' => '1606',
            'guest_name' => 'Arriving Guest',
            'check_in' => '2026-05-10',
            'check_out' => '2026-05-13',
        ]);
        $this->insertMaintenanceBlock('1606', '2026-05-13', '2026-05-15', 'Quick Touchup');

        // Property 1707: Genuine 2-Night overlap between two Reservations
        $this->insertReservation([
            'reservation_uid' => 'res-overlap-a',
            'property_id' => '1707',
            'guest_name' => 'First Stay',
            'check_in' => '2026-05-10',
            'check_out' => '2026-05-14',
        ]);
        $this->insertReservation([
            'reservation_uid' => 'res-overlap-b',
            'property_id' => '1707',
            'guest_name' => 'Colliding Stay',
            'check_in' => '2026-05-12',
            'check_out' => '2026-05-16',
        ]);

        // Verify via query service DTOs + rendered HTML
        $service = new ReservationCalendarQueryService(
            reservationRepository: $this->reservationRepo,
            maintenanceBlockRepository: $this->maintenanceBlockRepo,
            ledger: $this->ledger
        );
        $calendar = $service->getMonthCalendar('2026-05', 'all', $this->fixedNow);

        $prop1606 = $calendar->properties[0];
        $prop1707 = $calendar->properties[1];

        // 1606 stays on a single lane (0) with 3 sequential bars and zero conflicts
        $this->assertCount(1, $prop1606->lanes);
        $this->assertCount(3, $prop1606->lanes[0]->bars);
        foreach ($prop1606->lanes[0]->bars as $bar) {
            $this->assertFalse($bar->hasConflict);
        }

        // 1707 stacks into 2 lanes and flags BOTH overlapping Reservations with hasConflict = true
        $this->assertCount(2, $prop1707->lanes);
        $this->assertCount(1, $prop1707->lanes[0]->bars);
        $this->assertCount(1, $prop1707->lanes[1]->bars);
        $this->assertTrue($prop1707->lanes[0]->bars[0]->hasConflict);
        $this->assertTrue($prop1707->lanes[1]->bars[0]->hasConflict);

        // Verify rendered HTML renders lane 0 and lane 1 + rose conflict indicators
        $response = $this->getCalendar();
        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();

        $this->assertStringContainsString('data-calendar-lane="1"', $html);
        $this->assertStringContainsString('data-calendar-conflict="true"', $html);
        $this->assertStringContainsString('title="Reservation conflict detected"', $html);
        $this->assertStringContainsString('aria-label="Reservation conflict"', $html);
        $this->assertStringContainsString('Reservation conflict: overlaps Reservation', $html);
        $this->assertStringNotContainsString('Booking conflict', $html);
        $this->assertStringContainsString('ring-rose-500', $html);
        $this->assertMatchesRegularExpression('/data-reservation-uid="res-overlap-a"[^>]*data-has-conflict="1"/', $html);
        $this->assertMatchesRegularExpression('/data-reservation-uid="res-overlap-b"[^>]*data-has-conflict="1"/', $html);
        $this->assertMatchesRegularExpression('/data-reservation-uid="res-turn-1"[^>]*data-has-conflict="0"/', $html);
    }

    public function testReservationChannelBlockCollisionFlagsRoseConflictWhileAdr0006CoexistenceStacksCleanly(): void
    {
        // Property 1606: Direct Reservation colliding partially with un-onboarded Airbnb Channel Block -> CONFLICT
        $this->insertReservation([
            'reservation_uid' => 'ovf_direct_clash',
            'property_id' => '1606',
            'guest_name' => 'Direct Clash Guest',
            'check_in' => '2026-05-05',
            'check_out' => '2026-05-09',
            'source' => 'web',
        ]);
        $clashingCb = new ChannelBlock('1606', '2026-05-07', '2026-05-11', 'airbnb');
        $this->channelBlockSource->addBlock($clashingCb);

        // Property 1707: Maintenance Block + un-onboarded Channel Block on overlapping dates (ADR 0006 coexistence) -> STACK, NO CONFLICT
        $coexistBlockId = $this->insertMaintenanceBlock('1707', '2026-05-18', '2026-05-22', 'Plumbing Upgrade');
        $coexistCb = new ChannelBlock('1707', '2026-05-19', '2026-05-23', 'airbnb');
        $this->channelBlockSource->addBlock($coexistCb);

        $service = new ReservationCalendarQueryService(
            reservationRepository: $this->reservationRepo,
            maintenanceBlockRepository: $this->maintenanceBlockRepo,
            ledger: $this->ledger
        );
        $calendar = $service->getMonthCalendar('2026-05', 'all', $this->fixedNow);

        // Property 1606: 2 stacked lanes, BOTH flagged with hasConflict = true
        $prop1606 = $calendar->properties[0];
        $this->assertCount(2, $prop1606->lanes);
        $this->assertTrue($prop1606->lanes[0]->bars[0]->hasConflict);
        $this->assertTrue($prop1606->lanes[1]->bars[0]->hasConflict);
        $this->assertSame(CalendarTimelineBar::TYPE_RESERVATION, $prop1606->lanes[0]->bars[0]->entityType);
        $this->assertSame(CalendarTimelineBar::TYPE_CHANNEL_BLOCK, $prop1606->lanes[1]->bars[0]->entityType);

        // Property 1707: 2 stacked lanes (neither hidden!), BOTH have hasConflict = false per ADR 0006
        $prop1707 = $calendar->properties[1];
        $this->assertCount(2, $prop1707->lanes);
        $this->assertSame(CalendarTimelineBar::TYPE_MAINTENANCE_BLOCK, $prop1707->lanes[0]->bars[0]->entityType);
        $this->assertSame(CalendarTimelineBar::TYPE_CHANNEL_BLOCK, $prop1707->lanes[1]->bars[0]->entityType);
        $this->assertFalse($prop1707->lanes[0]->bars[0]->hasConflict);
        $this->assertFalse($prop1707->lanes[1]->bars[0]->hasConflict);

        // Verify HTML matches
        $response = $this->getCalendar();
        $html = $response->getBody();

        $this->assertMatchesRegularExpression('/data-reservation-uid="ovf_direct_clash"[^>]*data-has-conflict="1"/', $html);
        $this->assertMatchesRegularExpression('/data-channel-block-uid="' . $clashingCb->uid() . '"[^>]*data-has-conflict="1"/', $html);
        $this->assertMatchesRegularExpression('/data-block-id="' . $coexistBlockId . '"[^>]*data-has-conflict="0"/', $html);
        $this->assertMatchesRegularExpression('/data-channel-block-uid="' . $coexistCb->uid() . '"[^>]*data-has-conflict="0"/', $html);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function roleCapabilityProvider(): array
    {
        return [
            'viewer is read-only' => ['viewer', false],
            'manager can manage' => ['manager', true],
            'admin can manage' => ['admin', true],
            'superadmin can manage' => ['superadmin', true],
        ];
    }

    #[DataProvider('roleCapabilityProvider')]
    public function testChannelBlockOnboardingInteractivityRespectsRbacMatrix(string $role, bool $canManage): void
    {
        $cb = new ChannelBlock('1606', '2026-05-20', '2026-05-23', 'airbnb');
        $this->channelBlockSource->addBlock($cb);

        $response = $this->getCalendar(role: $role);
        $this->assertSame(200, $response->getStatusCode());
        $html = $response->getBody();

        $this->assertStringContainsString('data-channel-block-uid="' . $cb->uid() . '"', $html);
        $this->assertStringContainsString('data-calendar-popover=', $html);

        if ($canManage) {
            $this->assertStringContainsString('data-channel-onboard-cue="true"', $html);
            $this->assertStringContainsString('channel_block_uid=' . $cb->uid(), $html);
            $this->assertStringContainsString('hx-target="#modal-container"', $html);
            $this->assertStringNotContainsString('data-readonly-channel-block="true"', $html);
        } else {
            $this->assertStringContainsString('data-readonly-channel-block="true"', $html);
            $this->assertStringNotContainsString('data-channel-onboard-cue="true"', $html);
            $this->assertStringNotContainsString('channel_block_uid=' . $cb->uid(), $html);
        }
    }

    #[DataProvider('roleCapabilityProvider')]
    public function testMaintenanceBlockDetailDrawerRbacForActiveAndConcludedBlocks(string $role, bool $canManage): void
    {
        $activeId = $this->insertMaintenanceBlock('1606', '2026-05-20', '2026-05-24', 'Electrical Panel Inspection');
        $concludedId = $this->insertMaintenanceBlock('1707', '2026-05-02', '2026-05-05', 'Completed Roof Seal');

        $session = $this->adminSession;
        $session['admin_user_role'] = $role;

        // 1. Active Maintenance Block via primary route GET /calendar-blocks/{id}
        $activeResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: "/calendar-blocks/{$activeId}",
                server: [
                    'HTTP_HX_REQUEST' => 'true',
                    'HTTP_HX_TARGET' => 'drawer-container',
                    'HTTP_HX_CURRENT_URL' => 'https://admin.oceanviewflats.com/reservations?view=calendar&month=2026-05',
                ]
            ),
            $session
        );
        $this->assertSame(200, $activeResp->getStatusCode());
        $activeHtml = $activeResp->getBody();

        $this->assertStringNotContainsString('<!DOCTYPE html>', $activeHtml);
        $this->assertStringContainsString('id="calendar-block-detail-drawer"', $activeHtml);
        $this->assertStringContainsString('Property 1606', $activeHtml);
        $this->assertStringContainsString('2026-05-20', $activeHtml);
        $this->assertStringContainsString('2026-05-24', $activeHtml);
        $this->assertStringContainsString('4 Nights', $activeHtml);
        $this->assertStringContainsString('Electrical Panel Inspection', $activeHtml);
        $this->assertStringContainsString('Created By', $activeHtml);
        $this->assertStringContainsString('Created At', $activeHtml);

        if ($canManage) {
            $this->assertStringContainsString('Release Hold', $activeHtml);
            $this->assertStringContainsString('hx-post="/calendar-blocks/' . $activeId . '/release"', $activeHtml);
            $this->assertStringContainsString('calendar_drawer', $activeHtml);
            $this->assertStringNotContainsString('data-block-locked="true"', $activeHtml);
        } else {
            $this->assertStringContainsString('data-block-readonly="true"', $activeHtml);
            $this->assertStringNotContainsString('Release Hold', $activeHtml);
            $this->assertStringNotContainsString('/release"', $activeHtml);
        }

        // 2. Concluded Maintenance Block via alias route GET /calendar/blocks/{id}
        $concludedResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: "/calendar/blocks/{$concludedId}",
                server: [
                    'HTTP_HX_REQUEST' => 'true',
                    'HTTP_HX_TARGET' => 'drawer-container',
                    'HTTP_HX_CURRENT_URL' => 'https://admin.oceanviewflats.com/reservations?view=calendar&month=2026-05',
                ]
            ),
            $session
        );
        $this->assertSame(200, $concludedResp->getStatusCode());
        $concludedHtml = $concludedResp->getBody();

        $this->assertStringContainsString('Property 1707', $concludedHtml);
        $this->assertStringContainsString('Completed Roof Seal', $concludedHtml);
        $this->assertStringContainsString('3 Nights', $concludedHtml);
        $this->assertStringContainsString('Concluded', $concludedHtml);
        $this->assertStringNotContainsString('Release Hold', $concludedHtml);
        $this->assertStringNotContainsString('/release"', $concludedHtml);

        if ($canManage) {
            $this->assertStringContainsString('data-block-locked="true"', $concludedHtml);
            $this->assertStringContainsString('disabled', $concludedHtml);
            $this->assertStringContainsString('Locked &mdash; Concluded', $concludedHtml);
        } else {
            $this->assertStringContainsString('data-block-readonly="true"', $concludedHtml);
            $this->assertStringNotContainsString('data-block-locked="true"', $concludedHtml);
        }
    }

    public function testMaintenanceBlockDrawerReturns404ForMissingOrInvalidIdAndRedirectsUnauthenticated(): void
    {
        $unauthSession = [];
        $unauthResp = $this->app->handle(new Request('GET', '/calendar-blocks/1'), $unauthSession);
        $this->assertSame(302, $unauthResp->getStatusCode());
        $this->assertSame('/login', $unauthResp->getHeader('Location'));

        $session = $this->adminSession;
        $missingHtmxResp = $this->app->handle(
            new Request('GET', '/calendar-blocks/999999', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(404, $missingHtmxResp->getStatusCode());
        $this->assertStringContainsString('Maintenance Block not found', $missingHtmxResp->getBody());

        $invalidIdResp = $this->app->handle(
            new Request('GET', '/calendar/blocks/not-a-number', server: ['HTTP_HX_REQUEST' => 'true']),
            $session
        );
        $this->assertSame(404, $invalidIdResp->getStatusCode());
    }

    public function testReleaseAndCreateMaintenanceBlockFromCalendarEmitTriggersAndAvoidMissingOobTargets(): void
    {
        $session = $this->adminSession;

        // 1. Create a Maintenance Block from /reservations context -> emits blockSaved and closes #modal-container ONLY
        $createResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/calendar-blocks',
                post: [
                    'csrf_token' => 'test-csrf-token-401',
                    'property_id' => '1606',
                    'start_date' => '2026-05-20',
                    'end_date' => '2026-05-23',
                    'reason' => 'Window Seal Repair',
                    'return_context' => 'calendar',
                ],
                server: [
                    'HTTP_HX_REQUEST' => 'true',
                    'HTTP_HX_CURRENT_URL' => 'https://admin.oceanviewflats.com/reservations?view=calendar&month=2026-05',
                ]
            ),
            $session
        );
        $this->assertSame(200, $createResp->getStatusCode());
        $this->assertSame('blockSaved', $createResp->getHeader('HX-Trigger'));
        $this->assertSame('<div id="modal-container" hx-swap-oob="innerHTML"></div>', $createResp->getBody());
        $this->assertStringNotContainsString('blocks-view-container', $createResp->getBody());
        $this->assertStringNotContainsString('calendar-blocks-header-actions', $createResp->getBody());

        // Confirm block is persisted and appears on refreshed calendar
        $blocks = $this->maintenanceBlockRepo->getBlocks('1606');
        $this->assertCount(1, $blocks);
        $createdBlockId = (int) $blocks[0]->id;

        $calAfterCreate = $this->getCalendar();
        $this->assertStringContainsString('Window Seal Repair', $calAfterCreate->getBody());

        // 2. Viewer is blocked from releasing (HTTP 403)
        $viewerSession = $this->adminSession;
        $viewerSession['admin_user_role'] = 'viewer';
        $viewerReleaseResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: "/calendar-blocks/{$createdBlockId}/release",
                post: [
                    'csrf_token' => 'test-csrf-token-401',
                    'return_context' => 'calendar_drawer',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $viewerSession
        );
        $this->assertSame(403, $viewerReleaseResp->getStatusCode());
        $this->assertNotNull($this->maintenanceBlockRepo->findById($createdBlockId));

        // 3. Manager releases from Maintenance Block drawer -> emits blockReleased and closes #drawer-container ONLY
        $managerSession = $this->adminSession;
        $managerSession['admin_user_role'] = 'manager';
        $releaseResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: "/calendar-blocks/{$createdBlockId}/release",
                post: [
                    'csrf_token' => 'test-csrf-token-401',
                    'return_context' => 'calendar_drawer',
                ],
                server: [
                    'HTTP_HX_REQUEST' => 'true',
                    'HTTP_HX_TARGET' => 'drawer-container',
                    'HTTP_HX_CURRENT_URL' => 'https://admin.oceanviewflats.com/reservations?view=calendar&month=2026-05',
                ]
            ),
            $managerSession
        );
        $this->assertSame(200, $releaseResp->getStatusCode());
        $this->assertSame('blockReleased', $releaseResp->getHeader('HX-Trigger'));
        $this->assertSame('<div id="drawer-container" hx-swap-oob="innerHTML"></div>', $releaseResp->getBody());
        $this->assertStringNotContainsString('blocks-view-container', $releaseResp->getBody());
        $this->assertStringNotContainsString('calendar-blocks-header-actions', $releaseResp->getBody());
        $this->assertNull($this->maintenanceBlockRepo->findById($createdBlockId));

        // Refreshed calendar no longer contains the released Maintenance Block
        $calAfterRelease = $this->getCalendar();
        $this->assertStringNotContainsString('Window Seal Repair', $calAfterRelease->getBody());

        // 4. Concluded block release attempt still rejected with HTTP 422 (ADR 0006 immutability)
        $concludedId = $this->insertMaintenanceBlock('1606', '2026-05-01', '2026-05-03', 'Past Locked Hold');
        $lockedResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: "/calendar-blocks/{$concludedId}/release",
                post: [
                    'csrf_token' => 'test-csrf-token-401',
                    'return_context' => 'calendar_drawer',
                ],
                server: ['HTTP_HX_REQUEST' => 'true']
            ),
            $session
        );
        $this->assertSame(422, $lockedResp->getStatusCode());
        $this->assertNotNull($this->maintenanceBlockRepo->findById($concludedId));
    }

    public function testCreateMaintenanceBlockFromReservationsAutoDetectsCalendarContextViaHxCurrentUrl(): void
    {
        $session = $this->adminSession;
        $newHoldResp = $this->app->handle(
            new Request(
                method: 'GET',
                uri: '/calendar-blocks/new',
                query: ['property_id' => '1707', 'start_date' => '2026-05-24', 'end_date' => '2026-05-26'],
                server: [
                    'HTTP_HX_REQUEST' => 'true',
                    'HTTP_HX_CURRENT_URL' => 'https://admin.oceanviewflats.com/reservations?view=calendar&month=2026-05',
                ]
            ),
            $session
        );
        $this->assertSame(200, $newHoldResp->getStatusCode());
        $this->assertStringContainsString('name="return_context" value="calendar"', $newHoldResp->getBody());

        // Even without explicit return_context POST param, HX-Current-URL on /reservations suppresses /calendar-blocks OOB swaps
        $createResp = $this->app->handle(
            new Request(
                method: 'POST',
                uri: '/calendar-blocks',
                post: [
                    'csrf_token' => 'test-csrf-token-401',
                    'property_id' => '1707',
                    'start_date' => '2026-05-24',
                    'end_date' => '2026-05-26',
                    'reason' => 'Deep Sofa Cleaning',
                ],
                server: [
                    'HTTP_HX_REQUEST' => 'true',
                    'HTTP_HX_CURRENT_URL' => 'https://admin.oceanviewflats.com/reservations?view=calendar&month=2026-05',
                ]
            ),
            $session
        );
        $this->assertSame(200, $createResp->getStatusCode());
        $this->assertSame('blockSaved', $createResp->getHeader('HX-Trigger'));
        $this->assertSame('<div id="modal-container" hx-swap-oob="innerHTML"></div>', $createResp->getBody());
    }
}
