<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Domain\Finance;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Database\MigrationRunner;
use OceanViewFlats\Domain\Finance\ExpenseCategory;
use OceanViewFlats\Domain\Finance\FinancialCsvDataset;
use OceanViewFlats\Domain\Finance\FinancialReportEngine;
use OceanViewFlats\Domain\Finance\FinancialReportFilter;
use OceanViewFlats\Domain\Finance\InMemoryOperationalExpenseRepository;
use OceanViewFlats\Domain\Finance\InMemoryParafiscalSettlementRepository;
use OceanViewFlats\Domain\Finance\OperationalExpense;
use OceanViewFlats\Domain\Finance\OperationalExpenseRepositoryInterface;
use OceanViewFlats\Domain\Finance\ParafiscalPeriod;
use OceanViewFlats\Domain\Finance\ParafiscalSettlement;
use OceanViewFlats\Domain\Finance\ParafiscalSettlementRepositoryInterface;
use OceanViewFlats\Domain\Finance\PdoOperationalExpenseRepository;
use OceanViewFlats\Domain\Finance\PdoParafiscalSettlementRepository;
use OceanViewFlats\Domain\Reservation\Dashboard\AlertSeverity;
use OceanViewFlats\Domain\Reservation\Dashboard\AlertType;
use OceanViewFlats\Domain\Reservation\InMemoryMaintenanceBlockSource;
use OceanViewFlats\Domain\Reservation\InMemoryReservationRepository;
use OceanViewFlats\Domain\Reservation\MaintenanceBlock;
use OceanViewFlats\Domain\Reservation\MaintenanceBlockSourceInterface;
use OceanViewFlats\Domain\Reservation\PdoMaintenanceBlockRepository;
use OceanViewFlats\Domain\Reservation\PdoReservationRepository;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Reservation\ReservationRepositoryInterface;
use OceanViewFlats\Domain\Reservation\ReservationStatus;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FinancialReportEngineTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function adapterModeProvider(): array
    {
        return [
            'InMemory adapters' => ['in_memory'],
            'PDO SQLite adapters' => ['pdo'],
        ];
    }

    /**
     * @return array{
     *   resRepo: ReservationRepositoryInterface,
     *   blockSource: MaintenanceBlockSourceInterface,
     *   expRepo: OperationalExpenseRepositoryInterface,
     *   pfsRepo: ParafiscalSettlementRepositoryInterface,
     *   engine: FinancialReportEngine,
     *   addBlock: callable(MaintenanceBlock): void
     * }
     */
    private function createEngineHarness(string $mode): array
    {
        if ($mode === 'pdo') {
            $pdo = new PDO('sqlite::memory:', null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            MigrationRunner::run($pdo, 'memory_db');

            $resRepo = new PdoReservationRepository($pdo);
            $blockRepo = new PdoMaintenanceBlockRepository($pdo);
            $expRepo = new PdoOperationalExpenseRepository($pdo);
            $pfsRepo = new PdoParafiscalSettlementRepository($pdo);

            return [
                'resRepo' => $resRepo,
                'blockSource' => $blockRepo,
                'expRepo' => $expRepo,
                'pfsRepo' => $pfsRepo,
                'engine' => new FinancialReportEngine($resRepo, $blockRepo, $expRepo, null, $pfsRepo),
                'addBlock' => static function (MaintenanceBlock $block) use ($blockRepo): void {
                    $blockRepo->save($block);
                },
            ];
        }

        $resRepo = new InMemoryReservationRepository();
        $blockSource = new InMemoryMaintenanceBlockSource();
        $expRepo = new InMemoryOperationalExpenseRepository();
        $pfsRepo = new InMemoryParafiscalSettlementRepository();

        return [
            'resRepo' => $resRepo,
            'blockSource' => $blockSource,
            'expRepo' => $expRepo,
            'pfsRepo' => $pfsRepo,
            'engine' => new FinancialReportEngine($resRepo, $blockSource, $expRepo, null, $pfsRepo),
            'addBlock' => static function (MaintenanceBlock $block) use ($blockSource): void {
                $blockSource->addBlock($block);
            },
        ];
    }

    #[DataProvider('adapterModeProvider')]
    public function testCrossMonthAccrualProrationVerifiedPolicyRetentionAndUnpaidHoldExclusion(string $mode): void
    {
        $harness = $this->createEngineHarness($mode);
        $resRepo = $harness['resRepo'];
        $engine = $harness['engine'];
        $refClock = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));

        // 1. Cross-month active stay: Sep 28 -> Oct 03 (5 nights total: 3 in Sep, 2 in Oct)
        // Total price: 2,500,000 COP, Refunded: 500,000 COP => Net Contract: 2,000,000 COP
        // In Oct (2/5 = 0.4): Active Stay Revenue = 800,000, Refunded = 200,000, Gross Charged = 1,000,000
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_cross_active',
            propertyId: '1606',
            guestName: 'Camila Restrepo',
            guestEmail: 'camila@example.com',
            guestPhone: '+573001112233',
            checkIn: '2026-09-28',
            checkOut: '2026-10-03',
            totalPrice: 2500000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'web',
            refundedAmount: 500000.0
        ));

        // 2. Cross-month settled cancelled reservation with Policy Retention:
        // Sep 29 -> Oct 03 (4 nights total: 2 in Sep, 2 in Oct)
        // Total price: 1,600,000 COP, Refunded: 800,000 COP => Net Retained: 800,000 COP
        // In Oct (2/4 = 0.5): Policy Retention = 400,000, Refunded = 400,000, Occupied Nights = 0
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_cross_cancelled_settled',
            propertyId: '1707',
            guestName: 'Carlos Mendoza',
            guestEmail: 'carlos@example.com',
            guestPhone: '+573004445566',
            checkIn: '2026-09-29',
            checkOut: '2026-10-03',
            totalPrice: 1600000.0,
            status: ReservationStatus::CANCELLED,
            paymentStatus: 'partially_refunded',
            source: 'web',
            refundedAmount: 800000.0
        ));

        // 3. Unpaid cancelled pending hold (payment_status = 'pending', refunded_amount = 0) -> MUST be excluded!
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_unpaid_cancelled_hold',
            propertyId: '1606',
            guestName: 'Ghost Hold',
            guestEmail: 'ghost@example.com',
            guestPhone: '+573009998877',
            checkIn: '2026-10-10',
            checkOut: '2026-10-15',
            totalPrice: 3500000.0,
            status: ReservationStatus::CANCELLED,
            paymentStatus: 'pending',
            source: 'web',
            refundedAmount: 0.0
        ));

        // 4. Unpaid cancelled rejected hold (payment_status = 'rejected') -> MUST be excluded!
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_rejected_cancelled',
            propertyId: '1707',
            guestName: 'Rejected Hold',
            guestEmail: 'rejected@example.com',
            guestPhone: '+573009998800',
            checkIn: '2026-10-16',
            checkOut: '2026-10-20',
            totalPrice: 2800000.0,
            status: ReservationStatus::CANCELLED,
            paymentStatus: 'rejected',
            source: 'web',
            refundedAmount: 0.0
        ));

        // 5. Unconfirmed pending_payment hold -> MUST be excluded!
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_pending_hold',
            propertyId: '1606',
            guestName: 'Pending Checkout',
            guestEmail: 'pending@example.com',
            guestPhone: '+573001110000',
            checkIn: '2026-10-21',
            checkOut: '2026-10-24',
            totalPrice: 1900000.0,
            status: ReservationStatus::PENDING_PAYMENT,
            paymentStatus: 'pending',
            source: 'web',
            refundedAmount: 0.0
        ));

        // Evaluate October 2026 ('this_month')
        $octReport = $engine->generate(new FinancialReportFilter(period: 'this_month'), $refClock);
        $oct = $octReport->current;

        $this->assertSame('2026-10-01', $oct->periodStart);
        $this->assertSame('2026-11-01', $oct->periodEnd);
        $this->assertSame(800000.0, $oct->activeStayRevenue);
        $this->assertSame(400000.0, $oct->policyRetention);
        $this->assertSame(1200000.0, $oct->grossRevenue);
        $this->assertSame(600000.0, $oct->refundedAmount); // 200k + 400k
        $this->assertSame(1800000.0, $oct->grossCharged);  // 1,000k + 800k
        $this->assertSame(2, $oct->occupiedNights);        // Cancelled reservation contributes 0 occupied nights
        $this->assertSame(2, $oct->pricedOccupiedNights);
        $this->assertSame(1, $oct->activeStaysCount);
        $this->assertSame(1, $oct->cancelledWithRetentionCount);
        // ADR excludes Policy Retention: 800,000 / 2 = 400,000 COP
        $this->assertSame(400000.0, $oct->adr);
        // RevPAR includes Gross Revenue (Active + Policy Retention): 1,200,000 / 62 = 19354.84
        $this->assertSame(62, $oct->availableNights);
        $this->assertSame(round(1200000.0 / 62, 2), $oct->revpar);
        $this->assertCount(2, $oct->attributedReservations);

        // Evaluate September 2026 ('last_month') and verify the complementary 60% / 50% shares reconcile to 100%
        $sepReport = $engine->generate(new FinancialReportFilter(period: 'last_month'), $refClock);
        $sep = $sepReport->current;

        $this->assertSame('2026-09-01', $sep->periodStart);
        $this->assertSame('2026-10-01', $sep->periodEnd);
        $this->assertSame(1200000.0, $sep->activeStayRevenue);
        $this->assertSame(400000.0, $sep->policyRetention);
        $this->assertSame(1600000.0, $sep->grossRevenue);
        $this->assertSame(700000.0, $sep->refundedAmount); // 300k + 400k
        $this->assertSame(3, $sep->occupiedNights);

        // Cross-month reconciliation: Sep + Oct = 100% of contract amounts
        $this->assertSame(2000000.0, $sep->activeStayRevenue + $oct->activeStayRevenue);
        $this->assertSame(800000.0, $sep->policyRetention + $oct->policyRetention);
        $this->assertSame(1300000.0, $sep->refundedAmount + $oct->refundedAmount);
    }

    #[DataProvider('adapterModeProvider')]
    public function testVoidedCancelledReservationContributesZeroAndIsExcludedFromAttributedLedger(string $mode): void
    {
        $harness = $this->createEngineHarness($mode);
        $resRepo = $harness['resRepo'];
        $engine = $harness['engine'];
        $refClock = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));

        // 1. Active confirmed direct stay on 1606 (cleaning surcharge 80,000 COP => taxable base = 2,000,000)
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_active_oct',
            propertyId: '1606',
            guestName: 'Active Direct Guest',
            guestEmail: 'active@example.com',
            guestPhone: '+573001112233',
            checkIn: '2026-10-05',
            checkOut: '2026-10-09',
            totalPrice: 2080000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'web',
            refundedAmount: 0.0
        ));

        // 2. Voided cancelled External Reservation (Airbnb) -> $0 revenue, $0 retention, $0 refunded, $0 parafiscal
        $resRepo->save(Reservation::create(
            reservationUid: 'res-abnb-voided-oct',
            propertyId: '1606',
            guestName: 'Voided Airbnb Guest',
            guestEmail: 'airbnb-void@guest.oceanviewflats.com',
            guestPhone: '+573004445566',
            checkIn: '2026-10-10',
            checkOut: '2026-10-14',
            totalPrice: 1800000.0,
            status: ReservationStatus::CANCELLED,
            paymentStatus: 'voided',
            source: 'airbnb',
            refundedAmount: 0.0
        ));

        // 3. Voided cancelled Manual Reservation -> $0 revenue, $0 retention, $0 refunded, $0 parafiscal
        $resRepo->save(Reservation::create(
            reservationUid: 'res-man-voided-oct',
            propertyId: '1707',
            guestName: 'Voided Manual Guest',
            guestEmail: 'manual-void@example.com',
            guestPhone: '+573007778899',
            checkIn: '2026-10-15',
            checkOut: '2026-10-19',
            totalPrice: 1500000.0,
            status: ReservationStatus::CANCELLED,
            paymentStatus: 'voided',
            source: 'manual_override',
            refundedAmount: 0.0
        ));

        $report = $engine->generate(new FinancialReportFilter(propertyId: 'all', period: 'this_month'), $refClock);
        $slice = $report->current;

        $this->assertSame(2080000.0, $slice->activeStayRevenue);
        $this->assertSame(0.0, $slice->policyRetention);
        $this->assertSame(2080000.0, $slice->grossRevenue);
        $this->assertSame(0.0, $slice->refundedAmount);
        $this->assertSame(2080000.0, $slice->grossCharged);
        $this->assertSame(0, $slice->cancelledWithRetentionCount);
        $this->assertSame(2000000.0, $slice->parafiscalTaxableBase);
        $this->assertSame(5000.0, $slice->parafiscalContribution);
        $this->assertSame(0.0, $report->property1707Slice->grossRevenue);
        $this->assertSame(0.0, $report->property1707Slice->policyRetention);
        $this->assertSame(0.0, $report->property1707Slice->refundedAmount);
        $this->assertSame(0.0, $report->property1707Slice->parafiscalTaxableBase);

        $attributedUids = array_map(
            static fn ($row): string => $row->reservationUid,
            $slice->attributedReservations
        );
        $this->assertSame(['ovf_active_oct'], $attributedUids);
    }

    #[DataProvider('adapterModeProvider')]
    public function testPerNightCapacityDeduplicationCommercialPrecedenceAndZeroAvailableNightsSafety(string $mode): void
    {
        $harness = $this->createEngineHarness($mode);
        $resRepo = $harness['resRepo'];
        $addBlock = $harness['addBlock'];
        $engine = $harness['engine'];
        $refClock = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));

        // Two overlapping maintenance blocks on 1606:
        // Block 1: Oct 10 -> Oct 15 (nights: 10, 11, 12, 13, 14 = 5 nights)
        // Block 2: Oct 12 -> Oct 17 (nights: 12, 13, 14, 15, 16 = 5 nights)
        // Union of blocks = Oct 10..16 (7 distinct nights)
        $addBlock(new MaintenanceBlock(
            propertyId: '1606',
            startDate: '2026-10-10',
            endDate: '2026-10-15',
            reason: 'AC servicing'
        ));
        $addBlock(new MaintenanceBlock(
            propertyId: '1606',
            startDate: '2026-10-12',
            endDate: '2026-10-17',
            reason: 'Painting overlap'
        ));

        // Confirmed owner_stay on 1606 overlapping Oct 15..19 (nights: 15, 16, 17, 18 -> adds 17, 18 = 2 new nights; union = 9 nights: 10..18)
        $resRepo->save(Reservation::create(
            reservationUid: 'res_owner_1606',
            propertyId: '1606',
            guestName: 'Owner Stay',
            guestEmail: 'owner@oceanviewflats.com',
            guestPhone: '+573000000000',
            checkIn: '2026-10-15',
            checkOut: '2026-10-19',
            totalPrice: 0.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'owner_stay'
        ));

        // Commercial confirmed stay on 1606 covering Oct 10 -> Oct 12 (nights: 10, 11)
        // Commercial stay precedence overrides the maintenance block on Oct 10 and Oct 11!
        // So deducted unavailable nights on 1606 = 9 - 2 = 7 nights (Oct 12..18).
        // Available nights on 1606 = 31 - 7 = 24 nights. Occupied nights = 2.
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_comm_precedence',
            propertyId: '1606',
            guestName: 'Commercial Guest',
            guestEmail: 'guest@example.com',
            guestPhone: '+573001234567',
            checkIn: '2026-10-10',
            checkOut: '2026-10-12',
            totalPrice: 1000000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'web'
        ));

        $report1606 = $engine->generate(
            new FinancialReportFilter(propertyId: '1606', period: 'this_month'),
            $refClock
        );
        $slice1606 = $report1606->current;

        $this->assertSame(31, $slice1606->totalCalendarNights);
        $this->assertSame(7, $slice1606->deductedNights);
        $this->assertSame(24, $slice1606->availableNights);
        $this->assertSame(2, $slice1606->occupiedNights);
        $this->assertSame(round((2 / 24) * 100.0, 2), $slice1606->occupancyPct);
        $this->assertGreaterThanOrEqual(0.0, $slice1606->occupancyPct);
        $this->assertLessThanOrEqual(100.0, $slice1606->occupancyPct);

        // Now block all 31 nights of October on Property 1707 and verify Available Nights === 0 handles division-by-zero gracefully
        $addBlock(new MaintenanceBlock(
            propertyId: '1707',
            startDate: '2026-10-01',
            endDate: '2026-11-01',
            reason: 'Full month remodel'
        ));

        $report1707 = $engine->generate(
            new FinancialReportFilter(propertyId: '1707', period: 'this_month'),
            $refClock
        );
        $slice1707 = $report1707->current;

        $this->assertSame(31, $slice1707->totalCalendarNights);
        $this->assertSame(31, $slice1707->deductedNights);
        $this->assertSame(0, $slice1707->availableNights);
        $this->assertSame(0, $slice1707->occupiedNights);
        $this->assertSame(0.0, $slice1707->occupancyPct);
        $this->assertSame(0.0, $slice1707->adr);
        $this->assertSame(0.0, $slice1707->revpar);
    }

    #[DataProvider('adapterModeProvider')]
    public function testZeroCopAirbnbExternalReservationCountsTowardOccupancyExcludesFromAdrAndTriggersWarning(string $mode): void
    {
        $harness = $this->createEngineHarness($mode);
        $resRepo = $harness['resRepo'];
        $engine = $harness['engine'];
        $refClock = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));

        // Priced direct stay: 5 nights @ 500,000 COP/night = 2,500,000 COP
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_priced_1606',
            propertyId: '1606',
            guestName: 'Priced Guest',
            guestEmail: 'priced@example.com',
            guestPhone: '+573001112222',
            checkIn: '2026-10-05',
            checkOut: '2026-10-10',
            totalPrice: 2500000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'web'
        ));

        // Unpriced ($0 COP) Airbnb External Reservation: 4 nights
        $resRepo->save(Reservation::create(
            reservationUid: 'res-abnb-unpriced01',
            propertyId: '1707',
            guestName: 'Sophie Laurent (HM4X9P102)',
            guestEmail: 'sophie@guest.oceanviewflats.com',
            guestPhone: '+33612345678',
            checkIn: '2026-10-22',
            checkOut: '2026-10-26',
            totalPrice: 0.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'airbnb'
        ));

        $report = $engine->generate(new FinancialReportFilter(period: 'this_month'), $refClock);
        $slice = $report->current;

        // Occupied Nights includes both (5 + 4 = 9 nights)
        $this->assertSame(9, $slice->occupiedNights);
        $this->assertSame(round((9 / 62) * 100.0, 2), $slice->occupancyPct);

        // Priced Occupied Nights excludes the $0 Airbnb stay (only 5 nights)
        $this->assertSame(5, $slice->pricedOccupiedNights);
        // ADR = 2,500,000 / 5 = 500,000 COP (not depressed to 2,500,000 / 9)
        $this->assertSame(500000.0, $slice->adr);

        // Warning metadata populated
        $this->assertSame(1, $slice->unpricedAirbnbCount);
        $this->assertSame(['res-abnb-unpriced01'], $slice->unpricedAirbnbUids);
    }

    #[DataProvider('adapterModeProvider')]
    public function testSharedOperationalExpense5050AllocationAndPortfolioReconciliation(string $mode): void
    {
        $harness = $this->createEngineHarness($mode);
        $resRepo = $harness['resRepo'];
        $expRepo = $harness['expRepo'];
        $engine = $harness['engine'];
        $refClock = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));

        // Revenue on 1606: 3,000,000 COP; Revenue on 1707: 2,000,000 COP
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_rev_1606',
            propertyId: '1606',
            guestName: 'Guest 1606',
            guestEmail: 'g1606@example.com',
            guestPhone: '+573001111111',
            checkIn: '2026-10-02',
            checkOut: '2026-10-07',
            totalPrice: 3000000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'web'
        ));
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_rev_1707',
            propertyId: '1707',
            guestName: 'Guest 1707',
            guestEmail: 'g1707@example.com',
            guestPhone: '+573002222222',
            checkIn: '2026-10-10',
            checkOut: '2026-10-14',
            totalPrice: 2000000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'bank_transfer'
        ));

        // Direct 1606 expense: 700,000 COP
        $expRepo->save(new OperationalExpense(
            propertyId: '1606',
            category: ExpenseCategory::HOA_ADMIN,
            title: 'HOA 1606 Oct',
            amount: 700000.0,
            expenseDate: '2026-10-03'
        ));

        // Direct 1707 expense: 500,000 COP
        $expRepo->save(new OperationalExpense(
            propertyId: '1707',
            category: ExpenseCategory::UTILITIES,
            title: 'Utilities 1707 Oct',
            amount: 500000.0,
            expenseDate: '2026-10-05'
        ));

        // Shared portfolio expense: 600,000 COP (allocated 300,000 to 1606 and 300,000 to 1707)
        $expRepo->save(new OperationalExpense(
            propertyId: 'shared',
            category: ExpenseCategory::SUPPLIES,
            title: 'Shared Linens & Coffee Restock',
            amount: 600000.0,
            expenseDate: '2026-10-09'
        ));

        // 1. Portfolio ('all'): 100% of 1606 + 1707 + shared
        $allReport = $engine->generate(new FinancialReportFilter(propertyId: 'all', period: 'this_month'), $refClock);
        $allSlice = $allReport->current;
        $this->assertSame(5000000.0, $allSlice->grossRevenue);
        $this->assertSame(1200000.0, $allSlice->directExpenses);
        $this->assertSame(600000.0, $allSlice->allocatedSharedExpenses);
        $this->assertSame(1800000.0, $allSlice->totalExpenses);
        $this->assertSame(3200000.0, $allSlice->noi);
        $this->assertSame(64.0, $allSlice->noiMarginPct);
        $this->assertSame(36.0, $allSlice->expenseRatioPct);

        // 2. Property 1606: 100% direct (700k) + 50% shared (300k) = 1,000,000 COP
        $r1606 = $engine->generate(new FinancialReportFilter(propertyId: '1606', period: 'this_month'), $refClock)->current;
        $this->assertSame(3000000.0, $r1606->grossRevenue);
        $this->assertSame(700000.0, $r1606->directExpenses);
        $this->assertSame(300000.0, $r1606->allocatedSharedExpenses);
        $this->assertSame(600000.0, $r1606->rawSharedExpenses);
        $this->assertSame(1000000.0, $r1606->totalExpenses);
        $this->assertSame(2000000.0, $r1606->noi);
        $this->assertSame(round((2000000.0 / 3000000.0) * 100.0, 2), $r1606->noiMarginPct);

        // 3. Property 1707: 100% direct (500k) + 50% shared (300k) = 800,000 COP
        $r1707 = $engine->generate(new FinancialReportFilter(propertyId: '1707', period: 'this_month'), $refClock)->current;
        $this->assertSame(2000000.0, $r1707->grossRevenue);
        $this->assertSame(500000.0, $r1707->directExpenses);
        $this->assertSame(300000.0, $r1707->allocatedSharedExpenses);
        $this->assertSame(600000.0, $r1707->rawSharedExpenses);
        $this->assertSame(800000.0, $r1707->totalExpenses);
        $this->assertSame(1200000.0, $r1707->noi);
        $this->assertSame(60.0, $r1707->noiMarginPct);

        // 4. Verify 1606 + 1707 reconciles 100% with Portfolio Total
        $this->assertSame($allSlice->grossRevenue, $r1606->grossRevenue + $r1707->grossRevenue);
        $this->assertSame($allSlice->directExpenses, $r1606->directExpenses + $r1707->directExpenses);
        $this->assertSame($allSlice->allocatedSharedExpenses, $r1606->allocatedSharedExpenses + $r1707->allocatedSharedExpenses);
        $this->assertSame($allSlice->totalExpenses, $r1606->totalExpenses + $r1707->totalExpenses);
        $this->assertSame($allSlice->noi, $r1606->noi + $r1707->noi);
    }

    #[DataProvider('adapterModeProvider')]
    public function testComparativeDeltasPrevPeriodVsYoYAndSingleBookingSourceFiltering(string $mode): void
    {
        $harness = $this->createEngineHarness($mode);
        $resRepo = $harness['resRepo'];
        $expRepo = $harness['expRepo'];
        $engine = $harness['engine'];
        $refClock = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));

        // Current period (Oct 2026): 3,000,000 web + 1,500,000 airbnb = 4,500,000 COP
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_oct26_web',
            propertyId: '1606',
            guestName: 'Oct Web Guest',
            guestEmail: 'octweb@example.com',
            guestPhone: '+573001112233',
            checkIn: '2026-10-05',
            checkOut: '2026-10-10',
            totalPrice: 3000000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'web'
        ));
        $resRepo->save(Reservation::create(
            reservationUid: 'res-abnb-oct26',
            propertyId: '1707',
            guestName: 'Oct Airbnb Guest',
            guestEmail: 'octabnb@guest.oceanviewflats.com',
            guestPhone: '+573004445566',
            checkIn: '2026-10-12',
            checkOut: '2026-10-15',
            totalPrice: 1500000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'airbnb'
        ));
        $expRepo->save(new OperationalExpense(
            propertyId: '1606',
            category: ExpenseCategory::CLEANING,
            title: 'Oct Cleaning',
            amount: 500000.0,
            expenseDate: '2026-10-10'
        ));

        // Previous 31-day period (2026-08-31 to 2026-10-01): 3,000,000 COP revenue
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_sep26_web',
            propertyId: '1606',
            guestName: 'Sep Web Guest',
            guestEmail: 'sepweb@example.com',
            guestPhone: '+573001112233',
            checkIn: '2026-09-10',
            checkOut: '2026-09-16',
            totalPrice: 3000000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'web'
        ));

        // YoY period (Oct 2025): 2,250,000 COP revenue
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_oct25_web',
            propertyId: '1606',
            guestName: 'Oct 2025 Guest',
            guestEmail: 'oct25@example.com',
            guestPhone: '+573001112233',
            checkIn: '2025-10-05',
            checkOut: '2025-10-10',
            totalPrice: 2250000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'web'
        ));

        // Compare against Previous Period
        $prevReport = $engine->generate(
            new FinancialReportFilter(period: 'this_month', compare: 'prev_period'),
            $refClock
        );
        $this->assertSame(1500000.0, $prevReport->deltas['gross_revenue']->deltaAmount);
        $this->assertSame(50.0, $prevReport->deltas['gross_revenue']->deltaPct);

        // Compare against Previous Year (YoY)
        $yoyReport = $engine->generate(
            new FinancialReportFilter(period: 'this_month', compare: 'yoy'),
            $refClock
        );
        $this->assertSame(2250000.0, $yoyReport->deltas['gross_revenue']->deltaAmount);
        $this->assertSame(100.0, $yoyReport->deltas['gross_revenue']->deltaPct);

        // Filter by single Booking Source ('airbnb'):
        // Scopes Gross Revenue (1,500,000), Occupied Nights (3), ADR (500,000), RevPAR (1,500,000 / 62)
        // while keeping Operational Expenses (500,000) and All-Sources NOI (4,000,000) at Portfolio level
        $airbnbReport = $engine->generate(
            new FinancialReportFilter(period: 'this_month', source: 'airbnb'),
            $refClock
        );
        $this->assertTrue($airbnbReport->isSingleChannelFiltered());
        $this->assertSame(1500000.0, $airbnbReport->current->grossRevenue);
        $this->assertSame(3, $airbnbReport->current->occupiedNights);
        $this->assertSame(500000.0, $airbnbReport->current->adr);
        $this->assertSame(4500000.0, $airbnbReport->current->allSourcesGrossRevenue);
        $this->assertSame(500000.0, $airbnbReport->current->totalExpenses);
        $this->assertSame(4000000.0, $airbnbReport->current->allSourcesNoi);
    }

    public function testAllTimePeriodPresetsAndCustomDateWindowsWithReferenceClock(): void
    {
        $harness = $this->createEngineHarness('in_memory');
        $engine = $harness['engine'];
        $refClock = new DateTimeImmutable('2026-10-17 15:30:00', new DateTimeZone('America/Bogota'));

        // this_month -> [2026-10-01, 2026-11-01) (31 days, 62 portfolio nights)
        $thisMonth = $engine->generate(new FinancialReportFilter(period: 'this_month'), $refClock);
        $this->assertSame('2026-10-01', $thisMonth->periodStart);
        $this->assertSame('2026-11-01', $thisMonth->periodEnd);
        $this->assertSame(62, $thisMonth->current->totalCalendarNights);

        // last_month -> [2026-09-01, 2026-10-01) (30 days, 60 portfolio nights)
        $lastMonth = $engine->generate(new FinancialReportFilter(period: 'last_month'), $refClock);
        $this->assertSame('2026-09-01', $lastMonth->periodStart);
        $this->assertSame('2026-10-01', $lastMonth->periodEnd);
        $this->assertSame(60, $lastMonth->current->totalCalendarNights);

        // this_quarter -> Q4 2026 [2026-10-01, 2027-01-01) (92 days, 184 portfolio nights)
        $thisQuarter = $engine->generate(new FinancialReportFilter(period: 'this_quarter'), $refClock);
        $this->assertSame('2026-10-01', $thisQuarter->periodStart);
        $this->assertSame('2027-01-01', $thisQuarter->periodEnd);
        $this->assertSame(184, $thisQuarter->current->totalCalendarNights);
        $this->assertTrue($thisQuarter->isMultiMonth());
        $this->assertCount(3, $thisQuarter->monthlyTrends);

        // ytd -> [2026-01-01, 2026-11-01) (304 days, 608 portfolio nights)
        $ytd = $engine->generate(new FinancialReportFilter(period: 'ytd'), $refClock);
        $this->assertSame('2026-01-01', $ytd->periodStart);
        $this->assertSame('2026-11-01', $ytd->periodEnd);
        $this->assertSame(608, $ytd->current->totalCalendarNights);
        $this->assertCount(10, $ytd->monthlyTrends);

        // last_12_months -> [2025-11-01, 2026-11-01) (365 days, 730 portfolio nights)
        $last12 = $engine->generate(new FinancialReportFilter(period: 'last_12_months'), $refClock);
        $this->assertSame('2025-11-01', $last12->periodStart);
        $this->assertSame('2026-11-01', $last12->periodEnd);
        $this->assertSame(730, $last12->current->totalCalendarNights);
        $this->assertCount(12, $last12->monthlyTrends);

        // last_year -> [2025-01-01, 2026-01-01) (365 days, 730 portfolio nights)
        $lastYear = $engine->generate(new FinancialReportFilter(period: 'last_year'), $refClock);
        $this->assertSame('2025-01-01', $lastYear->periodStart);
        $this->assertSame('2026-01-01', $lastYear->periodEnd);
        $this->assertSame(730, $lastYear->current->totalCalendarNights);

        // custom range -> [2026-10-05, 2026-10-15) (10 days, 20 portfolio nights)
        $custom = $engine->generate(
            new FinancialReportFilter(period: 'custom', dateFrom: '2026-10-05', dateTo: '2026-10-15'),
            $refClock
        );
        $this->assertSame('2026-10-05', $custom->periodStart);
        $this->assertSame('2026-10-15', $custom->periodEnd);
        $this->assertSame(20, $custom->current->totalCalendarNights);
        $this->assertFalse($custom->isMultiMonth());

        // Switching from custom back to an explicit preset via fromQuery ignores stale date_from/date_to
        $presetWithStaleDates = FinancialReportFilter::fromQuery([
            'period' => 'last_month',
            'date_from' => '2026-10-05',
            'date_to' => '2026-10-15',
            'property_id' => 'shared', // unrequested 'shared' falls back to 'all'
        ]);
        $this->assertSame('all', $presetWithStaleDates->propertyId);
        $this->assertSame('last_month', $presetWithStaleDates->period);
        $this->assertSame('', $presetWithStaleDates->dateFrom);
        $this->assertSame('', $presetWithStaleDates->dateTo);
        [$resolvedStart, $resolvedEnd] = $presetWithStaleDates->resolveDateWindow($refClock);
        $this->assertSame('2026-09-01', $resolvedStart);
        $this->assertSame('2026-10-01', $resolvedEnd);
    }

    #[DataProvider('adapterModeProvider')]
    public function testMultiPropertyComparisonMatrixAndMonthlyTrendsReconcileAcrossAllDimensions(string $mode): void
    {
        $harness = $this->createEngineHarness($mode);
        $resRepo = $harness['resRepo'];
        $addBlock = $harness['addBlock'];
        $expRepo = $harness['expRepo'];
        $engine = $harness['engine'];
        $refClock = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));

        // Seed reservations across Q4 2026 (Oct, Nov, Dec) covering all 3 commercial Booking Sources + Policy Retention:
        // 1. Oct 1606 Direct Online: 6 nights, 3,000,000 COP
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_q4_oct_1606_web',
            propertyId: '1606',
            guestName: 'Markus Vance',
            guestEmail: 'markus@example.com',
            guestPhone: '+573001112233',
            checkIn: '2026-10-05',
            checkOut: '2026-10-11',
            totalPrice: 3000000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'web'
        ));
        // 2. Oct-Nov Cross-Month 1707 Direct Manual: Oct 29 -> Nov 03 (5 nights: 3 in Oct, 2 in Nov), 2,500,000 COP
        $resRepo->save(Reservation::create(
            reservationUid: 'res-man-q4-1707',
            propertyId: '1707',
            guestName: 'Lucia Fernandez',
            guestEmail: 'lucia@example.com',
            guestPhone: '+573004445566',
            checkIn: '2026-10-29',
            checkOut: '2026-11-03',
            totalPrice: 2500000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'bank_transfer'
        ));
        // 3. Nov 1606 External OTA Airbnb: 4 nights, 2,200,000 COP
        $resRepo->save(Reservation::create(
            reservationUid: 'res-abnb-q4-1606',
            propertyId: '1606',
            guestName: 'David Miller',
            guestEmail: 'david@guest.oceanviewflats.com',
            guestPhone: '+13055550199',
            checkIn: '2026-11-10',
            checkOut: '2026-11-14',
            totalPrice: 2200000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'airbnb'
        ));
        // 4. Dec 1707 Settled Cancelled Policy Retention: 3 nights scheduled, 1,200,000 total, 600,000 refunded => 600,000 retained
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_q4_dec_1707_ret',
            propertyId: '1707',
            guestName: 'Carlos Mendoza',
            guestEmail: 'carlos@example.com',
            guestPhone: '+573007778899',
            checkIn: '2026-12-15',
            checkOut: '2026-12-18',
            totalPrice: 1200000.0,
            status: ReservationStatus::CANCELLED,
            paymentStatus: 'partially_refunded',
            source: 'web',
            refundedAmount: 600000.0
        ));

        // Maintenance block on 1606 in Oct (2 nights)
        $addBlock(new MaintenanceBlock(
            propertyId: '1606',
            startDate: '2026-10-20',
            endDate: '2026-10-22',
            reason: 'Preventative AC service'
        ));

        // Expenses across categories and months (1606, 1707, and shared):
        $expRepo->save(new OperationalExpense(
            propertyId: '1606',
            category: ExpenseCategory::HOA_ADMIN,
            title: 'HOA 1606 Oct',
            amount: 720000.0,
            expenseDate: '2026-10-02'
        ));
        $expRepo->save(new OperationalExpense(
            propertyId: '1707',
            category: ExpenseCategory::UTILITIES,
            title: 'Utilities 1707 Nov',
            amount: 480000.0,
            expenseDate: '2026-11-05'
        ));
        $expRepo->save(new OperationalExpense(
            propertyId: 'shared',
            category: ExpenseCategory::SUPPLIES,
            title: 'Shared Linens Dec',
            amount: 640000.0,
            expenseDate: '2026-12-08'
        ));

        $report = $engine->generate(
            new FinancialReportFilter(propertyId: 'all', period: 'this_quarter'),
            $refClock
        );

        $this->assertTrue($report->showMultiPropertyMatrix());
        $this->assertTrue($report->isMultiMonth());
        $this->assertCount(3, $report->monthlyTrends);

        $sAll = $report->portfolioSlice;
        $s1606 = $report->property1606Slice;
        $s1707 = $report->property1707Slice;

        // 1. Matrix horizontal reconciliation: Property 1606 + Property 1707 === Portfolio Total
        $this->assertSame($sAll->totalCalendarNights, $s1606->totalCalendarNights + $s1707->totalCalendarNights);
        $this->assertSame($sAll->availableNights, $s1606->availableNights + $s1707->availableNights);
        $this->assertSame($sAll->occupiedNights, $s1606->occupiedNights + $s1707->occupiedNights);
        $this->assertSame(
            $sAll->bySource['direct_online']['active_revenue'],
            $s1606->bySource['direct_online']['active_revenue'] + $s1707->bySource['direct_online']['active_revenue']
        );
        $this->assertSame(
            $sAll->bySource['direct_manual']['active_revenue'],
            $s1606->bySource['direct_manual']['active_revenue'] + $s1707->bySource['direct_manual']['active_revenue']
        );
        $this->assertSame(
            $sAll->bySource['airbnb']['active_revenue'],
            $s1606->bySource['airbnb']['active_revenue'] + $s1707->bySource['airbnb']['active_revenue']
        );
        $this->assertSame($sAll->policyRetention, $s1606->policyRetention + $s1707->policyRetention);
        $this->assertSame($sAll->grossRevenue, $s1606->grossRevenue + $s1707->grossRevenue);
        $this->assertSame($sAll->directExpenses, $s1606->directExpenses + $s1707->directExpenses);
        $this->assertSame($sAll->allocatedSharedExpenses, $s1606->allocatedSharedExpenses + $s1707->allocatedSharedExpenses);
        $this->assertSame($sAll->totalExpenses, $s1606->totalExpenses + $s1707->totalExpenses);
        $this->assertSame($sAll->noi, $s1606->noi + $s1707->noi);

        // 2. Matrix vertical revenue reconciliation: Direct Online + Direct Manual + Airbnb + Policy Retention === Gross Revenue
        foreach ([$sAll, $s1606, $s1707] as $slice) {
            $verticalRevenueSum = round(
                $slice->bySource['direct_online']['active_revenue']
                + $slice->bySource['direct_manual']['active_revenue']
                + $slice->bySource['airbnb']['active_revenue']
                + $slice->policyRetention,
                2
            );
            $this->assertSame($slice->grossRevenue, $verticalRevenueSum);
        }

        // 3. Monthly P&L Trend rows (2026-10, 2026-11, 2026-12) reconcile to Q4 Portfolio Total
        $this->assertSame('2026-10', $report->monthlyTrends[0]->periodLabel);
        $this->assertSame('2026-11', $report->monthlyTrends[1]->periodLabel);
        $this->assertSame('2026-12', $report->monthlyTrends[2]->periodLabel);

        // Oct: 3,000,000 (1606 web) + 1,500,000 (3/5 of 1707 manual) = 4,500,000 rev; 720,000 exp
        $this->assertSame(4500000.0, $report->monthlyTrends[0]->grossRevenue);
        $this->assertSame(720000.0, $report->monthlyTrends[0]->totalExpenses);
        $this->assertSame(3780000.0, $report->monthlyTrends[0]->noi);

        // Nov: 1,000,000 (2/5 of 1707 manual) + 2,200,000 (1606 airbnb) = 3,200,000 rev; 480,000 exp
        $this->assertSame(3200000.0, $report->monthlyTrends[1]->grossRevenue);
        $this->assertSame(480000.0, $report->monthlyTrends[1]->totalExpenses);
        $this->assertSame(2720000.0, $report->monthlyTrends[1]->noi);

        // Dec: 600,000 (1707 policy retention) rev; 640,000 exp => -40,000 NOI
        $this->assertSame(600000.0, $report->monthlyTrends[2]->grossRevenue);
        $this->assertSame(640000.0, $report->monthlyTrends[2]->totalExpenses);
        $this->assertSame(-40000.0, $report->monthlyTrends[2]->noi);

        $sumAvailable = 0;
        $sumOccupied = 0;
        $sumGrossRev = 0.0;
        $sumExpenses = 0.0;
        $sumNoi = 0.0;
        foreach ($report->monthlyTrends as $mSlice) {
            $sumAvailable += $mSlice->availableNights;
            $sumOccupied += $mSlice->occupiedNights;
            $sumGrossRev = round($sumGrossRev + $mSlice->grossRevenue, 2);
            $sumExpenses = round($sumExpenses + $mSlice->totalExpenses, 2);
            $sumNoi = round($sumNoi + $mSlice->noi, 2);
        }

        $this->assertSame($sAll->availableNights, $sumAvailable);
        $this->assertSame($sAll->occupiedNights, $sumOccupied);
        $this->assertSame($sAll->grossRevenue, $sumGrossRev);
        $this->assertSame($sAll->totalExpenses, $sumExpenses);
        $this->assertSame($sAll->noi, $sumNoi);
    }

    #[DataProvider('adapterModeProvider')]
    public function testParafiscalTaxableBaseAndContributionAcrossMultiSourceStraddlingRefundedAndExcludedStays(string $mode): void
    {
        $harness = $this->createEngineHarness($mode);
        $resRepo = $harness['resRepo'];
        $engine = $harness['engine'];
        $refClock = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));

        // 1. Property 1606 (RNT #270413, flat surcharge = 80,000 COP):
        // 1a. Full in-period Direct Online ('web'): Oct 02 -> Oct 06 (4 nights), total 2,080,000 COP
        //     netContract = 2,080,000, surcharge = 80,000 => taxableBase = 2,000,000 COP
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_pf_1606_web_full',
            propertyId: '1606',
            guestName: 'Direct Web 1606',
            guestEmail: 'web1606@example.com',
            guestPhone: '+573001110001',
            checkIn: '2026-10-02',
            checkOut: '2026-10-06',
            totalPrice: 2080000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'web'
        ));

        // 1b. Cross-period straddling Direct Manual ('bank_transfer') on 1606:
        //     Sep 28 -> Oct 03 (5 nights total: 3 in Sep [60%], 2 in Oct [40%])
        //     Total: 1,830,000 COP, Refunded: 250,000 COP => netContract = 1,580,000 COP
        //     Deduct 80,000 surcharge before proration => eligibleContractBase = 1,500,000 COP
        //     In Oct (2/5 = 0.4):
        //       activeStayRevenue = 1,580,000 * 0.4 = 632,000 COP
        //       deductedDirectFees = 80,000 * 0.4 = 32,000 COP
        //       taxableBase = 1,500,000 * 0.4 = 600,000 COP
        $resRepo->save(Reservation::create(
            reservationUid: 'res-man-pf-1606-cross',
            propertyId: '1606',
            guestName: 'Cross Manual 1606',
            guestEmail: 'cross1606@example.com',
            guestPhone: '+573001110002',
            checkIn: '2026-09-28',
            checkOut: '2026-10-03',
            totalPrice: 1830000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'partially_refunded',
            source: 'bank_transfer',
            refundedAmount: 250000.0
        ));

        // 1c. External OTA ('airbnb') on 1606: Oct 12 -> Oct 15 (3 nights), 1,400,200 COP
        //     100% of prorated net host payout included without deducting Direct surcharges!
        $resRepo->save(Reservation::create(
            reservationUid: 'res-abnb-pf-1606',
            propertyId: '1606',
            guestName: 'Airbnb Guest 1606',
            guestEmail: 'abnb1606@guest.oceanviewflats.com',
            guestPhone: '+13055550101',
            checkIn: '2026-10-12',
            checkOut: '2026-10-15',
            totalPrice: 1400200.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'airbnb'
        ));

        // 1d. Non-commercial owner_stay on 1606: Oct 20 -> Oct 23 (3 nights) -> excluded!
        $resRepo->save(Reservation::create(
            reservationUid: 'res-owner-pf-1606',
            propertyId: '1606',
            guestName: 'Owner Stay 1606',
            guestEmail: 'owner@oceanviewflats.com',
            guestPhone: '+573000000000',
            checkIn: '2026-10-20',
            checkOut: '2026-10-23',
            totalPrice: 0.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'owner_stay'
        ));

        // 2. Property 1707 (RNT #268781, flat surcharge = 100,000 COP):
        // 2a. Full in-period Direct Manual ('cash'): Oct 04 -> Oct 08 (4 nights), total 2,500,000 COP
        //     netContract = 2,500,000, surcharge = 100,000 => taxableBase = 2,400,000 COP
        $resRepo->save(Reservation::create(
            reservationUid: 'res-man-pf-1707-full',
            propertyId: '1707',
            guestName: 'Direct Cash 1707',
            guestEmail: 'cash1707@example.com',
            guestPhone: '+573002220001',
            checkIn: '2026-10-04',
            checkOut: '2026-10-08',
            totalPrice: 2500000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'cash'
        ));

        // 2b. Heavily refunded Direct Online ('web') on 1707 where netContract < 100,000 surcharge:
        //     Oct 10 -> Oct 12 (2 nights), totalPrice = 900,000, refundedAmount = 850,000 => netContract = 50,000 COP
        //     max(0, 50,000 - 100,000) = 0 COP taxable base (floored at 0 COP; deductedDirectFees = 50,000 COP)
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_pf_1707_heavy_refund',
            propertyId: '1707',
            guestName: 'Heavily Refunded 1707',
            guestEmail: 'refund1707@example.com',
            guestPhone: '+573002220002',
            checkIn: '2026-10-10',
            checkOut: '2026-10-12',
            totalPrice: 900000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'partially_refunded',
            source: 'web',
            refundedAmount: 850000.0
        ));

        // 2c. External OTA ('airbnb') cross-period on 1707:
        //     Oct 30 -> Nov 03 (4 nights total: 2 in Oct [50%], 2 in Nov [50%]), totalPrice = 1,800,000 COP
        //     In Oct: 900,000 COP (0 surcharge deducted)
        $resRepo->save(Reservation::create(
            reservationUid: 'res-abnb-pf-1707-cross',
            propertyId: '1707',
            guestName: 'Airbnb Cross 1707',
            guestEmail: 'abnb1707@guest.oceanviewflats.com',
            guestPhone: '+13055550202',
            checkIn: '2026-10-30',
            checkOut: '2026-11-03',
            totalPrice: 1800000.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'airbnb'
        ));

        // 2d. Settled Cancelled Reservation with Policy Retention on 1707:
        //     Oct 15 -> Oct 18 (3 nights), totalPrice = 1,500,000, refundedAmount = 900,000 => retained = 600,000 COP
        //     Strictly excluded from Parafiscal Taxable Base!
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_pf_1707_cancelled_ret',
            propertyId: '1707',
            guestName: 'Cancelled Retention 1707',
            guestEmail: 'cancel1707@example.com',
            guestPhone: '+573002220003',
            checkIn: '2026-10-15',
            checkOut: '2026-10-18',
            totalPrice: 1500000.0,
            status: ReservationStatus::CANCELLED,
            paymentStatus: 'partially_refunded',
            source: 'web',
            refundedAmount: 900000.0
        ));

        $octReport = $engine->generate(new FinancialReportFilter(propertyId: 'all', period: 'this_month'), $refClock);
        $s1606 = $octReport->property1606Slice;
        $s1707 = $octReport->property1707Slice;
        $sAll = $octReport->portfolioSlice;

        // Property 1606 in Oct:
        // activeStayRevenue = 2,080,000 + 632,000 + 1,400,200 = 4,112,200 COP
        // parafiscalDeductedFees = 80,000 + 32,000 + 0 = 112,000 COP
        // policyRetention (excluded) = 0 COP
        // parafiscalTaxableBase = 2,000,000 + 600,000 + 1,400,200 = 4,000,200 COP
        // parafiscalContribution = round(4,000,200 * 0.0025, 0) = round(10000.5, 0) = 10,001 COP
        $this->assertSame('270413', $s1606->rntNumber);
        $this->assertSame(4112200.0, $s1606->activeStayRevenue);
        $this->assertSame(112000.0, $s1606->parafiscalDeductedFees);
        $this->assertSame(112000.0, $s1606->deductedDirectFees);
        $this->assertSame(0.0, $s1606->policyRetention);
        $this->assertSame(0.0, $s1606->excludedPolicyRetention);
        $this->assertSame(4000200.0, $s1606->parafiscalTaxableBase);
        $this->assertSame(10001.0, $s1606->parafiscalContribution);

        // Property 1707 in Oct:
        // activeStayRevenue = 2,500,000 + 50,000 + 900,000 = 3,450,000 COP
        // parafiscalDeductedFees = 100,000 + 50,000 (floored at 0 base) + 0 = 150,000 COP
        // policyRetention (excluded) = 600,000 COP
        // parafiscalTaxableBase = 2,400,000 + 0 + 900,000 = 3,300,000 COP
        // parafiscalContribution = round(3,300,000 * 0.0025, 0) = 8,250 COP
        $this->assertSame('268781', $s1707->rntNumber);
        $this->assertSame(3450000.0, $s1707->activeStayRevenue);
        $this->assertSame(150000.0, $s1707->parafiscalDeductedFees);
        $this->assertSame(600000.0, $s1707->policyRetention);
        $this->assertSame(600000.0, $s1707->excludedPolicyRetention);
        $this->assertSame(3300000.0, $s1707->parafiscalTaxableBase);
        $this->assertSame(8250.0, $s1707->parafiscalContribution);

        // Portfolio Total in Oct:
        // activeStayRevenue = 4,112,200 + 3,450,000 = 7,562,200 COP
        // parafiscalDeductedFees = 112,000 + 150,000 = 262,000 COP
        // policyRetention (excluded) = 600,000 COP
        // parafiscalTaxableBase = 4,000,200 + 3,300,000 = 7,300,200 COP
        // parafiscalContribution = round(7,300,200 * 0.0025, 0) = round(18250.5, 0) = 18,251 COP
        $this->assertNull($sAll->rntNumber);
        $this->assertSame(7562200.0, $sAll->activeStayRevenue);
        $this->assertSame(262000.0, $sAll->parafiscalDeductedFees);
        $this->assertSame(600000.0, $sAll->policyRetention);
        $this->assertSame(7300200.0, $sAll->parafiscalTaxableBase);
        $this->assertSame(18251.0, $sAll->parafiscalContribution);

        // Verify cross-period straddling reconciliation with September 2026 ('last_month'):
        // In Sep (3/5 = 0.6 of res-man-pf-1606-cross):
        // activeStayRevenue = 1,580,000 * 0.6 = 948,000 COP
        // parafiscalDeductedFees = 80,000 * 0.6 = 48,000 COP
        // parafiscalTaxableBase = 1,500,000 * 0.6 = 900,000 COP
        // parafiscalContribution = round(900,000 * 0.0025, 0) = 2,250 COP
        $sepReport = $engine->generate(new FinancialReportFilter(propertyId: '1606', period: 'last_month'), $refClock);
        $sep1606 = $sepReport->current;
        $this->assertSame(948000.0, $sep1606->activeStayRevenue);
        $this->assertSame(48000.0, $sep1606->parafiscalDeductedFees);
        $this->assertSame(900000.0, $sep1606->parafiscalTaxableBase);
        $this->assertSame(2250.0, $sep1606->parafiscalContribution);

        // Sep (48,000) + Oct (32,000 from cross stay) = 80,000 full flat surcharge for res-man-pf-1606-cross
        $this->assertSame(80000.0, $sep1606->parafiscalDeductedFees + ($s1606->parafiscalDeductedFees - 80000.0));
    }

    #[DataProvider('adapterModeProvider')]
    public function testParafiscalQuarterlyTimelineHorizonLifecycleStatesAndAlertEscalation(string $mode): void
    {
        $harness = $this->createEngineHarness($mode);
        $resRepo = $harness['resRepo'];
        $expRepo = $harness['expRepo'];
        $pfsRepo = $harness['pfsRepo'];
        $engine = $harness['engine'];

        // 1. When no commercial reservations exist (only owner_stay / cancelled), defaults to Q1 of current year (2026-Q1 -> 2026-Q4)
        $resRepo->save(Reservation::create(
            reservationUid: 'res-owner-2025',
            propertyId: '1606',
            guestName: 'Owner 2025',
            guestEmail: 'owner@oceanviewflats.com',
            guestPhone: '+573000000000',
            checkIn: '2025-05-01',
            checkOut: '2025-05-05',
            totalPrice: 0.0,
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'owner_stay'
        ));

        $refOct17 = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));
        $periodsDefault = $engine->evaluateParafiscalPeriods('all', $refOct17);

        // 4 quarters in 2026 (Q4, Q3, Q2, Q1) * 2 properties (1606, 1707) = 8 rows
        $this->assertCount(8, $periodsDefault);
        $this->assertSame('2026-Q4', $periodsDefault[0]->periodKey);
        $this->assertSame('1606', $periodsDefault[0]->propertyId);
        $this->assertSame(ParafiscalPeriod::STATUS_IN_PROGRESS, $periodsDefault[0]->status);
        $this->assertSame('2026-Q1', $periodsDefault[7]->periodKey);
        $this->assertSame('1707', $periodsDefault[7]->propertyId);

        // 2. Seed an earlier commercial reservation in 2025-Q4: horizon expands to 2025-Q4 through 2026-Q4 (5 quarters * 2 = 10 rows)
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_2025_q4_1606',
            propertyId: '1606',
            guestName: 'Guest Q4 2025',
            guestEmail: 'q4_2025@example.com',
            guestPhone: '+573001112222',
            checkIn: '2025-11-10',
            checkOut: '2025-11-15',
            totalPrice: 2080000.0, // 2,080,000 - 80,000 = 2,000,000 base => 5,000 COP contribution
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'web'
        ));

        // Seed a commercial reservation in 2026-Q3 on 1707:
        $resRepo->save(Reservation::create(
            reservationUid: 'ovf_2026_q3_1707',
            propertyId: '1707',
            guestName: 'Guest Q3 2026',
            guestEmail: 'q3_2026@example.com',
            guestPhone: '+573003334444',
            checkIn: '2026-08-10',
            checkOut: '2026-08-14',
            totalPrice: 4100000.0, // 4,100,000 - 100,000 = 4,000,000 base => 10,000 COP contribution
            status: ReservationStatus::CONFIRMED,
            paymentStatus: 'approved',
            source: 'web'
        ));

        // Mark 2025-Q4 on 1606 as settled (with snapshot 4,000 COP so retroactive change to 5,000 COP triggers variance!)
        $linkedExp = $expRepo->save(new OperationalExpense(
            propertyId: '1606',
            category: ExpenseCategory::TAXES_INSURANCE,
            title: 'Contribución Parafiscal FONTUR 2025-Q4 (RNT #270413)',
            amount: 4000.0,
            expenseDate: '2026-01-20',
            vendorName: 'FONTUR',
            referenceCode: 'FNT-2025Q4'
        ));
        $pfsRepo->save(new ParafiscalSettlement(
            propertyId: '1606',
            periodKey: '2025-Q4',
            periodStart: '2025-10-01',
            periodEnd: '2026-01-01',
            dueDate: '2026-01-30',
            rntNumber: '270413',
            status: ParafiscalSettlement::STATUS_SETTLED,
            settledTaxableBase: 1600000.0,
            settledCalculatedAmount: 4000.0,
            settledAmount: 4000.0,
            paymentDate: '2026-01-20',
            referenceCode: 'FNT-2025Q4',
            operationalExpenseId: $linkedExp->id
        ));

        // Evaluate on 2026-10-17:
        // - 2026-Q4 (due 2027-02-01): in_progress
        // - 2026-Q3 (due 2026-10-29): pending, 12 days until due (> 7 days => WARNING alert)
        // - 2026-Q2 (due 2026-07-29): overdue (< 2026-10-17 => CRITICAL alert)
        // - 2026-Q1 (due 2026-04-30): overdue (CRITICAL alert)
        // - 2025-Q4 on 1606: settled (no alert, hasRecalculationVariance = true, delta = +1000 COP)
        $periods = $engine->evaluateParafiscalPeriods('all', $refOct17);
        $this->assertCount(10, $periods);

        $byKey = [];
        foreach ($periods as $p) {
            $byKey[$p->periodKey . '_' . $p->propertyId] = $p;
        }

        // Check 2026-Q4 (in_progress)
        $this->assertTrue($byKey['2026-Q4_1606']->isInProgress());
        $this->assertNull($byKey['2026-Q4_1606']->toOperationalAlert());

        // Check 2026-Q3 on 1707 on 2026-10-17 (12 days before 2026-10-29 due date -> WARNING)
        $q3_1707 = $byKey['2026-Q3_1707'];
        $this->assertTrue($q3_1707->isPending());
        $this->assertSame('2026-10-29', $q3_1707->dueDate);
        $this->assertSame(12, $q3_1707->daysUntilDue);
        $this->assertSame(4000000.0, $q3_1707->taxableBase);
        $this->assertSame(10000.0, $q3_1707->calculatedContribution);
        $alertWarning = $q3_1707->toOperationalAlert();
        $this->assertNotNull($alertWarning);
        $this->assertSame('parafiscal_2026-Q3_1707', $alertWarning->id);
        $this->assertSame(AlertType::PENDING_PARAFISCAL_SETTLEMENT, $alertWarning->type);
        $this->assertSame(AlertSeverity::WARNING, $alertWarning->severity);

        // Escalation within 7 calendar days of due date (on 2026-10-22, 7 days before 2026-10-29 -> CRITICAL)
        $refOct22 = new DateTimeImmutable('2026-10-22 12:00:00', new DateTimeZone('America/Bogota'));
        $periodsOct22 = $engine->evaluateParafiscalPeriods('1707', $refOct22);
        $q3_1707_oct22 = null;
        foreach ($periodsOct22 as $p) {
            if ($p->periodKey === '2026-Q3') {
                $q3_1707_oct22 = $p;
                break;
            }
        }
        $this->assertNotNull($q3_1707_oct22);
        $this->assertSame(7, $q3_1707_oct22->daysUntilDue);
        $this->assertSame(AlertSeverity::CRITICAL, $q3_1707_oct22->alertSeverity());

        // Check 2026-Q2 (overdue -> CRITICAL)
        $q2_1606 = $byKey['2026-Q2_1606'];
        $this->assertTrue($q2_1606->isOverdue());
        $this->assertSame(AlertSeverity::CRITICAL, $q2_1606->alertSeverity());

        // Check 2025-Q4 on 1606 (settled with variance)
        $q4_2025_1606 = $byKey['2025-Q4_1606'];
        $this->assertTrue($q4_2025_1606->isSettled());
        $this->assertNull($q4_2025_1606->toOperationalAlert());
        $this->assertTrue($q4_2025_1606->hasRecalculationVariance);
        $this->assertSame(1000.0, $q4_2025_1606->recalculationVarianceDelta);
        $this->assertNotNull($q4_2025_1606->linkedExpense);
        $this->assertSame($linkedExp->expenseUid, $q4_2025_1606->linkedExpense->expenseUid);

        // Verify evaluateSingleParafiscalPeriod returns identical metrics, settlement snapshot, and variance
        $singleQ4 = $engine->evaluateSingleParafiscalPeriod('2025-Q4', '1606', $refOct17);
        $this->assertSame('2025-Q4', $singleQ4->periodKey);
        $this->assertSame('1606', $singleQ4->propertyId);
        $this->assertSame('270413', $singleQ4->rntNumber);
        $this->assertSame(2000000.0, $singleQ4->taxableBase);
        $this->assertSame(5000.0, $singleQ4->calculatedContribution);
        $this->assertTrue($singleQ4->isSettled());
        $this->assertTrue($singleQ4->hasRecalculationVariance);
        $this->assertSame(1000.0, $singleQ4->recalculationVarianceDelta);
        $this->assertNotNull($singleQ4->settlement);
        $this->assertSame(4000.0, $singleQ4->settlement->settledAmount);
        $this->assertNotNull($singleQ4->linkedExpense);
        $this->assertSame($linkedExp->expenseUid, $singleQ4->linkedExpense->expenseUid);
    }

    #[DataProvider('adapterModeProvider')]
    public function testCsvExportIncludesUtf8BomSearchFilterAndNeutralizesFormulaInjectionWhilePreservingSignedNumbers(string $mode): void
    {
        $h = $this->createEngineHarness($mode);
        $resRepo = $h['resRepo'];
        $expRepo = $h['expRepo'];
        $engine = $h['engine'];

        $resRepo->save(new Reservation(
            reservationUid: 'ovf_csv_formula',
            propertyId: '1606',
            guestName: '=CMD|\' /C calc\'!A0',
            guestEmail: 'guest@example.com',
            guestPhone: '+573001112233',
            checkIn: '2026-10-05',
            checkOut: '2026-10-08',
            totalPrice: 1200000.0,
            status: ReservationStatus::CONFIRMED,
            source: 'web'
        ));
        $resRepo->save(new Reservation(
            reservationUid: 'res_csv_airbnb',
            propertyId: '1707',
            guestName: 'Sophie Laurent',
            guestEmail: 'sophie@example.com',
            guestPhone: 'N/A',
            checkIn: '2026-10-10',
            checkOut: '2026-10-13',
            totalPrice: 1500000.0,
            status: ReservationStatus::CONFIRMED,
            source: 'airbnb'
        ));

        $expRepo->save(new OperationalExpense(
            propertyId: 'shared',
            category: ExpenseCategory::SUPPLIES,
            title: '@SUM(1+1) Shared Supplies',
            amount: 200000.0,
            expenseDate: '2026-10-07',
            notes: '-12500.50'
        ));

        $now = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));

        $expCsv = $engine->exportCsv(
            FinancialReportFilter::fromQuery(['property_id' => '1606', 'period' => 'this_month']),
            FinancialCsvDataset::OPERATIONAL_EXPENSES,
            $now
        );
        $this->assertSame('operational-expenses-1606-2026-10-01-to-2026-11-01.csv', $expCsv->filename);
        $this->assertSame(1, $expCsv->rowCount);
        $this->assertTrue(str_starts_with($expCsv->content, "\xEF\xBB\xBF"));
        $this->assertStringContainsString("'@SUM(1+1) Shared Supplies", $expCsv->content);
        $this->assertStringContainsString('100000.00', $expCsv->content);
        // Signed negative decimals are preserved without leading apostrophe
        $this->assertStringContainsString(',-12500.50', $expCsv->content);

        $resCsv = $engine->exportCsv(
            FinancialReportFilter::fromQuery(['property_id' => 'all', 'period' => 'this_month', 'search' => 'ovf_csv_formula']),
            FinancialCsvDataset::ATTRIBUTED_RESERVATIONS,
            $now
        );
        $this->assertSame(1, $resCsv->rowCount);
        $this->assertStringContainsString("'=CMD|' /C calc'!A0", $resCsv->content);
        $this->assertStringNotContainsString('Sophie Laurent', $resCsv->content);

        $this->assertSame("'+HYPERLINK()", FinancialReportEngine::neutralizeCsvFormula('+HYPERLINK()'));
        $this->assertSame("'-cmd", FinancialReportEngine::neutralizeCsvFormula('-cmd'));
        $this->assertSame('-12500.00', FinancialReportEngine::neutralizeCsvFormula('-12500.00'));
    }

    public function testFinancialReportFilterNormalizesFourTopLevelTabsAndParafiscalAlias(): void
    {
        $this->assertSame('overview', FinancialReportFilter::fromQuery([])->tab);
        $this->assertSame('overview', (new FinancialReportFilter())->tab);
        $this->assertSame('overview', FinancialReportFilter::fromQuery(['tab' => ''])->tab);
        $this->assertSame('overview', FinancialReportFilter::fromQuery(['tab' => 'unknown_tab'])->tab);
        $this->assertSame('overview', FinancialReportFilter::fromQuery(['tab' => 'overview'])->tab);
        $this->assertSame('expenses', FinancialReportFilter::fromQuery(['tab' => 'expenses'])->tab);
        $this->assertSame('reservations', FinancialReportFilter::fromQuery(['tab' => 'reservations'])->tab);
        $this->assertSame('legal', FinancialReportFilter::fromQuery(['tab' => 'legal'])->tab);
        $this->assertSame('legal', FinancialReportFilter::fromQuery(['tab' => 'parafiscal'])->tab);
        $this->assertSame('legal', FinancialReportFilter::fromQuery(['tab' => '  PARAFISCAL  '])->tab);
    }

    public function testTabSwitchQueryParamsPreserveSharedScopeAndDropIrrelevantFilters(): void
    {
        // Overview with compare=yoy, source=airbnb, custom dates -> switching to Reservations preserves source & dates, drops compare
        $fromOverview = FinancialReportFilter::fromQuery([
            'tab' => 'overview',
            'property_id' => '1606',
            'period' => 'custom',
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-20',
            'compare' => 'yoy',
            'source' => 'airbnb',
            'category' => 'cleaning',
            'search' => 'Marta',
        ]);

        $toReservations = $fromOverview->queryParamsForTab('reservations');
        $this->assertSame([
            'property_id' => '1606',
            'period' => 'custom',
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-20',
            'source' => 'airbnb',
            'tab' => 'reservations',
        ], $toReservations);

        // Overview -> Expenses or Legal drops source, compare, category, search
        $toExpenses = $fromOverview->queryParamsForTab('expenses');
        $this->assertSame([
            'property_id' => '1606',
            'period' => 'custom',
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-20',
            'tab' => 'expenses',
        ], $toExpenses);

        $toLegal = $fromOverview->queryParamsForTab('legal');
        $this->assertSame([
            'property_id' => '1606',
            'period' => 'custom',
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-20',
            'tab' => 'legal',
        ], $toLegal);

        // Reservations with source=direct_online & search -> Overview preserves source, drops search
        $fromReservations = FinancialReportFilter::fromQuery([
            'tab' => 'reservations',
            'property_id' => 'all',
            'period' => 'this_quarter',
            'source' => 'direct_online',
            'search' => 'Markus',
        ]);
        $this->assertSame([
            'property_id' => 'all',
            'period' => 'this_quarter',
            'source' => 'direct_online',
            'tab' => 'overview',
        ], $fromReservations->queryParamsForTab('overview'));

        // Expenses with category & search -> Overview drops category & search
        $fromExpenses = FinancialReportFilter::fromQuery([
            'tab' => 'expenses',
            'property_id' => '1707',
            'period' => 'ytd',
            'category' => 'utilities',
            'search' => 'Air-e',
        ]);
        $this->assertSame([
            'property_id' => '1707',
            'period' => 'ytd',
            'tab' => 'overview',
        ], $fromExpenses->queryParamsForTab('overview'));
    }

    #[DataProvider('adapterModeProvider')]
    public function testOverviewPnlIgnoresLedgerCategoryAndSearchWhileExpensesTabAndCsvHonorThem(string $mode): void
    {
        $harness = $this->createEngineHarness($mode);
        $resRepo = $harness['resRepo'];
        $expRepo = $harness['expRepo'];
        $engine = $harness['engine'];
        $now = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));

        $resRepo->save(new Reservation(
            propertyId: '1606',
            checkIn: '2026-10-05',
            checkOut: '2026-10-10',
            guestName: 'Markus Vance',
            guestEmail: 'markus@example.com',
            guestPhone: '+573001112233',
            totalPrice: 3000000.0,
            status: ReservationStatus::CONFIRMED,
            reservationUid: 'ovf_iso_1606',
            source: 'web',
            paymentStatus: 'approved'
        ));

        $expRepo->save(new OperationalExpense(
            propertyId: '1606',
            category: ExpenseCategory::CLEANING,
            title: 'Turnover Cleaning 1606',
            amount: 200000.0,
            expenseDate: '2026-10-10',
            vendorName: 'Marta Ospina'
        ));
        $expRepo->save(new OperationalExpense(
            propertyId: '1606',
            category: ExpenseCategory::UTILITIES,
            title: 'Utilities Air-e 1606',
            amount: 500000.0,
            expenseDate: '2026-10-12',
            vendorName: 'Air-e'
        ));

        // Overview tab ignores category=cleaning and search=Marta -> totalExpenses = 700,000 COP, NOI = 2,300,000 COP
        $overviewReport = $engine->generate(
            FinancialReportFilter::fromQuery([
                'tab' => 'overview',
                'property_id' => '1606',
                'period' => 'this_month',
                'category' => 'cleaning',
                'search' => 'Marta',
            ]),
            $now
        );
        $this->assertSame(700000.0, $overviewReport->current->totalExpenses);
        $this->assertSame(2300000.0, $overviewReport->current->noi);
        $this->assertCount(2, $overviewReport->current->allocatedExpenses);
        $this->assertSame(500000.0, $overviewReport->current->byCategory['utilities']);
        $this->assertSame(200000.0, $overviewReport->current->byCategory['cleaning']);

        // Operational Expenses tab honors category=cleaning and search=Marta -> totalExpenses = 200,000 COP (1 entry)
        $expensesReport = $engine->generate(
            FinancialReportFilter::fromQuery([
                'tab' => 'expenses',
                'property_id' => '1606',
                'period' => 'this_month',
                'category' => 'cleaning',
                'search' => 'Marta',
            ]),
            $now
        );
        $this->assertSame(200000.0, $expensesReport->current->totalExpenses);
        $this->assertCount(1, $expensesReport->current->allocatedExpenses);
        $this->assertSame('Turnover Cleaning 1606', $expensesReport->current->allocatedExpenses[0]->expense->title);

        // Direct Expenses CSV export honors category=cleaning even when tab is omitted (defaults to overview)
        $expCsv = $engine->exportCsv(
            FinancialReportFilter::fromQuery([
                'property_id' => '1606',
                'period' => 'this_month',
                'category' => 'cleaning',
                'search' => 'Marta',
            ]),
            FinancialCsvDataset::OPERATIONAL_EXPENSES,
            $now
        );
        $this->assertSame(1, $expCsv->rowCount);
        $this->assertStringContainsString('Turnover Cleaning 1606', $expCsv->content);
        $this->assertStringNotContainsString('Utilities Air-e 1606', $expCsv->content);
    }

    #[DataProvider('adapterModeProvider')]
    public function testLiveParafiscalMetricsAlwaysEvaluateAcrossAllCommercialBookingSourcesRegardlessOfSourceFilter(string $mode): void
    {
        $harness = $this->createEngineHarness($mode);
        $resRepo = $harness['resRepo'];
        $engine = $harness['engine'];
        $now = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));

        // Property 1606 (flat surcharge = 80,000 COP):
        // - Direct Online (web): 2,080,000 COP (5n) -> Deducted: 80,000, Taxable Base: 2,000,000
        // - External OTA (airbnb): 1,500,000 COP (3n) -> Deducted: 0, Taxable Base: 1,500,000
        // - Cancelled Settled Policy Retention (web): 1,200,000 total, 700,000 refunded -> 500,000 excluded
        // => All-sources Parafiscal: Active Stay Rev = 3,580,000, Deducted = 80,000, Excluded Retention = 500,000,
        //    Taxable Base = 3,500,000, Contribution (0.25%) = 8,750 COP, Active Stays = 2, Occupied Nights = 8
        $resRepo->save(new Reservation(
            propertyId: '1606',
            checkIn: '2026-10-05',
            checkOut: '2026-10-10',
            guestName: 'Direct Web Guest',
            guestEmail: 'web@example.com',
            guestPhone: '+573001112233',
            totalPrice: 2080000.0,
            status: ReservationStatus::CONFIRMED,
            reservationUid: 'ovf_pf_src_web',
            source: 'web',
            paymentStatus: 'approved'
        ));
        $resRepo->save(new Reservation(
            propertyId: '1606',
            checkIn: '2026-10-12',
            checkOut: '2026-10-15',
            guestName: 'Airbnb Guest',
            guestEmail: 'airbnb@example.com',
            guestPhone: '+33612345678',
            totalPrice: 1500000.0,
            status: ReservationStatus::CONFIRMED,
            reservationUid: 'res-abnb-pf-src',
            source: 'airbnb',
            paymentStatus: 'approved'
        ));
        $resRepo->save(new Reservation(
            propertyId: '1606',
            checkIn: '2026-10-18',
            checkOut: '2026-10-21',
            guestName: 'Cancelled Retention Guest',
            guestEmail: 'ret@example.com',
            guestPhone: '+573004445566',
            totalPrice: 1200000.0,
            status: ReservationStatus::CANCELLED,
            reservationUid: 'ovf_pf_src_ret',
            source: 'web',
            paymentStatus: 'partially_refunded',
            refundedAmount: 700000.0
        ));

        $allSourcesReport = $engine->generate(
            FinancialReportFilter::fromQuery(['property_id' => '1606', 'period' => 'this_month', 'source' => 'all']),
            $now
        );
        $airbnbOnlyReport = $engine->generate(
            FinancialReportFilter::fromQuery(['property_id' => '1606', 'period' => 'this_month', 'source' => 'airbnb']),
            $now
        );

        // Channel-scoped revenue still reflects Airbnb only (1,500,000 COP)
        $this->assertSame(1500000.0, $airbnbOnlyReport->current->grossRevenue);

        // Live Parafiscal assessment MUST remain identical to all-sources statutory figures (ADR 0013)
        foreach ([$allSourcesReport->current, $airbnbOnlyReport->current, $airbnbOnlyReport->property1606Slice] as $slice) {
            $this->assertSame(3580000.0, $slice->parafiscalActiveStayRevenue);
            $this->assertSame(80000.0, $slice->parafiscalDeductedFees);
            $this->assertSame(500000.0, $slice->excludedPolicyRetention);
            $this->assertSame(3500000.0, $slice->parafiscalTaxableBase);
            $this->assertSame(8750.0, $slice->parafiscalContribution);
            $this->assertSame(2, $slice->parafiscalActiveStaysCount);
            $this->assertSame(8, $slice->parafiscalOccupiedNights);
        }
    }

    public function testPendingParafiscalAlertSummaryAndLegalTabDeepLinkUrl(): void
    {
        $harness = $this->createEngineHarness('in_memory');
        $resRepo = $harness['resRepo'];
        $pfsRepo = $harness['pfsRepo'];
        $engine = $harness['engine'];

        // Clock = 2026-10-15 COT:
        // - 2026-Q3 due date is 2026-10-29 (14 days remaining -> WARNING)
        // - 2026-Q2 due date is 2026-07-29 (overdue -> CRITICAL)
        $now = new DateTimeImmutable('2026-10-15 12:00:00', new DateTimeZone('America/Bogota'));

        $resRepo->save(new Reservation(
            propertyId: '1606',
            checkIn: '2026-05-10',
            checkOut: '2026-05-15',
            guestName: 'Q2 Guest',
            guestEmail: 'q2@example.com',
            guestPhone: '+573001112233',
            totalPrice: 4080000.0,
            status: ReservationStatus::CONFIRMED,
            reservationUid: 'ovf_q2_alert_1606',
            source: 'web',
            paymentStatus: 'approved'
        ));
        $resRepo->save(new Reservation(
            propertyId: '1707',
            checkIn: '2026-08-10',
            checkOut: '2026-08-15',
            guestName: 'Q3 Guest',
            guestEmail: 'q3@example.com',
            guestPhone: '+573004445566',
            totalPrice: 2100000.0,
            status: ReservationStatus::CONFIRMED,
            reservationUid: 'ovf_q3_alert_1707',
            source: 'web',
            paymentStatus: 'approved'
        ));

        // Settle Q2 on 1707 so 1707 only has WARNING (Q3 due in 14 days), while 1606 has CRITICAL (Q2 overdue) + WARNING (Q3)
        $pfsRepo->save(new ParafiscalSettlement(
            propertyId: '1707',
            rntNumber: '268781',
            periodKey: '2026-Q2',
            periodStart: '2026-04-01',
            periodEnd: '2026-07-01',
            dueDate: '2026-07-29',
            status: 'settled',
            settledTaxableBase: 0.0,
            settledCalculatedAmount: 0.0,
            settledAmount: 0.0,
            paymentDate: '2026-07-20',
            settlementUid: 'pfs_q2_1707_settled'
        ));

        $report = $engine->generate(
            FinancialReportFilter::fromQuery(['property_id' => 'all', 'period' => 'this_month']),
            $now
        );

        // Portfolio summary sees 3 unsettled closed quarters (1606 Q2 overdue + 1606 Q3 pending + 1707 Q3 pending) => CRITICAL
        $allSummary = $report->getPendingParafiscalAlertSummary('all');
        $this->assertSame(3, $allSummary['count']);
        $this->assertSame(1, $allSummary['overdue_count']);
        $this->assertSame(AlertSeverity::CRITICAL, $allSummary['severity']);
        $this->assertSame(15000.0, $allSummary['total_contribution']);

        // Scoped to Property 1707: only 2026-Q3 pending (14 days out) => WARNING
        $prop1707Summary = $report->getPendingParafiscalAlertSummary('1707');
        $this->assertSame(1, $prop1707Summary['count']);
        $this->assertSame(0, $prop1707Summary['overdue_count']);
        $this->assertSame(AlertSeverity::WARNING, $prop1707Summary['severity']);
        $this->assertSame(5000.0, $prop1707Summary['total_contribution']);

        // OperationalAlert target_url points directly to ?tab=legal#fontur-parafiscal-section
        $alerts = $engine->getPendingParafiscalAlerts('all', $now);
        $this->assertNotEmpty($alerts);
        foreach ($alerts as $alert) {
            $this->assertSame('/financial-report?tab=legal#fontur-parafiscal-section', $alert->actionPayload['target_url'] ?? null);
        }
    }

    #[DataProvider('adapterModeProvider')]
    public function testAttributedReservationsLiveSearchMatchesCsvSemanticsAndLeavesOverviewUnfiltered(string $mode): void
    {
        $harness = $this->createEngineHarness($mode);
        $resRepo = $harness['resRepo'];
        $engine = $harness['engine'];
        $now = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));

        // Seed 4 stays in Oct 2026 across both properties, 3 sources, and 1 cancelled retention:
        $resRepo->save(new Reservation(
            propertyId: '1606',
            checkIn: '2026-10-05',
            checkOut: '2026-10-11',
            guestName: 'Markus Vance',
            guestEmail: 'markus@example.com',
            guestPhone: '+573001112233',
            totalPrice: 2880000.0,
            status: ReservationStatus::CONFIRMED,
            reservationUid: 'ovf_srch_1606',
            source: 'web',
            paymentStatus: 'approved'
        ));
        $resRepo->save(new Reservation(
            propertyId: '1707',
            checkIn: '2026-10-12',
            checkOut: '2026-10-16',
            guestName: 'Sophie Laurent',
            guestEmail: 'sophie@guest.oceanviewflats.com',
            guestPhone: '+336000000',
            totalPrice: 1600000.0,
            status: ReservationStatus::CONFIRMED,
            reservationUid: 'res-abnb-srch-1707',
            source: 'airbnb',
            paymentStatus: 'approved'
        ));
        $resRepo->save(new Reservation(
            propertyId: '1707',
            checkIn: '2026-10-18',
            checkOut: '2026-10-21',
            guestName: 'Carlos Mendoza',
            guestEmail: 'carlos@example.com',
            guestPhone: '+573004445566',
            totalPrice: 1500000.0,
            status: ReservationStatus::CANCELLED,
            reservationUid: 'res-man-srch-ret-1707',
            source: 'bank_transfer',
            paymentStatus: 'partially_refunded',
            refundedAmount: 750000.0
        ));

        // 1. Search by Primary Guest (case-insensitive) on reservations tab
        $guestFilter = FinancialReportFilter::fromQuery([
            'tab' => 'reservations',
            'property_id' => 'all',
            'period' => 'this_month',
            'search' => 'markus',
        ]);
        $guestReport = $engine->generate($guestFilter, $now);
        $this->assertCount(1, $guestReport->current->attributedReservations);
        $this->assertSame('ovf_srch_1606', $guestReport->current->attributedReservations[0]->reservationUid);
        $this->assertSame(2880000.0, $guestReport->current->grossRevenue);
        $this->assertSame(1, $guestReport->current->activeStaysCount);
        $this->assertSame(6, $guestReport->current->occupiedNights);
        $this->assertSame(0.0, $guestReport->current->policyRetention);

        // CSV export matches the exact same single row
        $guestCsv = $engine->exportCsv($guestFilter, FinancialCsvDataset::ATTRIBUTED_RESERVATIONS, $now);
        $this->assertSame(1, $guestCsv->rowCount);
        $this->assertStringContainsString('ovf_srch_1606', $guestCsv->content);
        $this->assertStringNotContainsString('res-abnb-srch-1707', $guestCsv->content);

        // 2. Search by Booking Source label/code ('airbnb') matches Sophie Laurent
        $sourceSearchReport = $engine->generate(
            FinancialReportFilter::fromQuery(['tab' => 'reservations', 'period' => 'this_month', 'search' => 'airbnb']),
            $now
        );
        $this->assertCount(1, $sourceSearchReport->current->attributedReservations);
        $this->assertSame('res-abnb-srch-1707', $sourceSearchReport->current->attributedReservations[0]->reservationUid);
        $this->assertSame(1600000.0, $sourceSearchReport->current->grossRevenue);
        $this->assertSame(4, $sourceSearchReport->current->occupiedNights);

        // 3. Search by Reservation UID matching cancelled Policy Retention stay updates retention summary
        $retSearchReport = $engine->generate(
            FinancialReportFilter::fromQuery(['tab' => 'reservations', 'period' => 'this_month', 'search' => 'res-man-srch-ret-1707']),
            $now
        );
        $this->assertCount(1, $retSearchReport->current->attributedReservations);
        $this->assertSame(750000.0, $retSearchReport->current->grossRevenue);
        $this->assertSame(750000.0, $retSearchReport->current->policyRetention);
        $this->assertSame(0, $retSearchReport->current->activeStaysCount);
        $this->assertSame(0, $retSearchReport->current->occupiedNights);
        $this->assertSame(1, $retSearchReport->current->cancelledWithRetentionCount);

        // 4. Search by Property ('1707') matches both 1707 rows
        $propSearchReport = $engine->generate(
            FinancialReportFilter::fromQuery(['tab' => 'reservations', 'period' => 'this_month', 'search' => '1707']),
            $now
        );
        $this->assertCount(2, $propSearchReport->current->attributedReservations);

        // 5. Search matching zero rows returns empty array and $0 summary metrics
        $emptySearchReport = $engine->generate(
            FinancialReportFilter::fromQuery(['tab' => 'reservations', 'period' => 'this_month', 'search' => 'nonexistent_guest_xyz']),
            $now
        );
        $this->assertCount(0, $emptySearchReport->current->attributedReservations);
        $this->assertSame(0.0, $emptySearchReport->current->grossRevenue);
        $this->assertSame(0, $emptySearchReport->current->activeStaysCount);
        $this->assertSame(0, $emptySearchReport->current->occupiedNights);
        $this->assertSame(0.0, $emptySearchReport->current->policyRetention);

        // 6. Overview tab ignores ?search= so Overview headline Gross Revenue remains all 3 stays (5,230,000 COP)
        $overviewReport = $engine->generate(
            FinancialReportFilter::fromQuery(['tab' => 'overview', 'period' => 'this_month', 'search' => 'markus']),
            $now
        );
        $this->assertCount(3, $overviewReport->current->attributedReservations);
        $this->assertSame(5230000.0, $overviewReport->current->grossRevenue);
    }
}
