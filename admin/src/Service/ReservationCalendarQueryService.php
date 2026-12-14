<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Service;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Admin\Service\Calendar\CalendarDayHeader;
use OceanViewFlats\Admin\Service\Calendar\CalendarLane;
use OceanViewFlats\Admin\Service\Calendar\CalendarMonthSummary;
use OceanViewFlats\Admin\Service\Calendar\CalendarParafiscalMilestone;
use OceanViewFlats\Admin\Service\Calendar\CalendarPropertySummaryMetric;
use OceanViewFlats\Admin\Service\Calendar\CalendarPropertyTimeline;
use OceanViewFlats\Admin\Service\Calendar\CalendarRateBand;
use OceanViewFlats\Admin\Service\Calendar\CalendarTimelineBar;
use OceanViewFlats\Admin\Service\Calendar\CalendarTurnoverIndicator;
use OceanViewFlats\Admin\Service\Calendar\ReservationCalendarViewData;
use OceanViewFlats\Domain\Finance\ColombianStatutoryCalendar;
use OceanViewFlats\Domain\Finance\FinancialReportEngineInterface;
use OceanViewFlats\Domain\Finance\ParafiscalPeriod;
use OceanViewFlats\Domain\Fulfillment\CondominiumClearance;
use OceanViewFlats\Domain\Fulfillment\CondominiumClearanceRepositoryInterface;
use OceanViewFlats\Domain\Privacy\PiiRedactionServiceInterface;
use OceanViewFlats\Domain\Quote\PropertyRatesConfig;
use OceanViewFlats\Domain\Quote\RateRepositoryInterface;
use OceanViewFlats\Domain\Quote\RateTier;
use OceanViewFlats\Domain\Reservation\ChannelBlock;
use OceanViewFlats\Domain\Reservation\Dashboard\AlertType;
use OceanViewFlats\Domain\Reservation\Dashboard\OperationalAlertDismissalRepositoryInterface;
use OceanViewFlats\Domain\Reservation\MaintenanceBlock;
use OceanViewFlats\Domain\Reservation\MaintenanceBlockRepositoryInterface;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Reservation\ReservationLedgerInterface;
use OceanViewFlats\Domain\Reservation\ReservationRepositoryInterface;
use Throwable;

/**
 * Read-side query and layout service for the Admin Console monthly Reservation Calendar.
 *
 * Aggregates Reservations, Maintenance Blocks (ADR 0006), and un-onboarded Channel Blocks
 * (with Channel Block Absorption per ADR 0007) overlapping the visible calendar month
 * (inclusively on departure so stays checking out on the 1st of the month render a morning
 * departure stub), excludes Cancelled Reservations and expired Pending Reservations (ADR 0003),
 * handles Concluded Reservations and Law 1581 PII Redaction (ADR 0009, ADR 0012), flags genuine
 * Reservation conflicts, and packs bars into non-overlapping half-open Night sub-lanes per Property.
 */
final class ReservationCalendarQueryService
{
    public const BOGOTA_TIMEZONE = 'America/Bogota';

    /** @var list<string> */
    private const MANAGED_PROPERTIES = ['1606', '1707'];

    /**
     * Lookahead horizon in calendar days for flagging incomplete Guest Registry Operational Warnings
     * on upcoming Confirmed Reservations, matching DashboardQueryService Heatmap/Day Drawer semantics.
     */
    private const REGISTRY_WARNING_LOOKAHEAD_DAYS = 7;

    public function __construct(
        private readonly ReservationRepositoryInterface $reservationRepository,
        private readonly int $standardHoldMinutes = Reservation::DEFAULT_STANDARD_HOLD_MINUTES,
        private readonly int $voucherHoldHours = Reservation::DEFAULT_VOUCHER_HOLD_HOURS,
        private readonly ?RateRepositoryInterface $rateRepository = null,
        private readonly ?PropertyRatesConfig $ratesConfig = null,
        private readonly ?FinancialReportEngineInterface $financialReportEngine = null,
        private readonly ?MaintenanceBlockRepositoryInterface $maintenanceBlockRepository = null,
        private readonly ?ReservationLedgerInterface $ledger = null,
        private readonly ?CondominiumClearanceRepositoryInterface $clearanceRepository = null,
        private readonly ?OperationalAlertDismissalRepositoryInterface $dismissalRepository = null
    ) {
    }

    /**
     * Builds the immutable monthly Reservation Calendar view model.
     *
     * @param string|null $month Requested YYYY-MM month; defaults to current month in America/Bogota
     * @param string $propertyFilter Canonical Property Filter ('all', '1606', or '1707')
     * @param DateTimeImmutable|null $now Optional deterministic reference clock for testing
     * @param bool $isPrivileged Whether the active Admin User holds a privileged role (admin/superadmin)
     */
    public function getMonthCalendar(
        ?string $month = null,
        string $propertyFilter = 'all',
        ?DateTimeImmutable $now = null,
        bool $isPrivileged = false
    ): ReservationCalendarViewData {
        $bogotaTz = new DateTimeZone(self::BOGOTA_TIMEZONE);
        $referenceNow = $now ?? new DateTimeImmutable('now', $bogotaTz);
        $referenceBogota = $referenceNow->setTimezone($bogotaTz);

        $todayDate = $referenceBogota->format('Y-m-d');
        $todayMonth = $referenceBogota->format('Y-m');
        $todayYear = (int) $referenceBogota->format('Y');

        $normalizedMonth = self::normalizeMonth($month, $todayMonth);
        $normalizedProperty = self::normalizePropertyFilter($propertyFilter);
        $targetProperties = $normalizedProperty === 'all'
            ? self::MANAGED_PROPERTIES
            : [$normalizedProperty];

        $monthStartDt = new DateTimeImmutable($normalizedMonth . '-01 00:00:00', $bogotaTz);
        $daysInMonth = (int) $monthStartDt->format('t');
        $monthStart = $monthStartDt->format('Y-m-d');
        $monthEndDt = $monthStartDt->modify('+' . ($daysInMonth - 1) . ' days');
        $monthEnd = $monthEndDt->format('Y-m-d');
        $nextMonthStart = $monthEndDt->modify('+1 day')->format('Y-m-d');

        $previousMonth = $monthStartDt->modify('-1 month')->format('Y-m');
        $nextMonth = $monthStartDt->modify('+1 month')->format('Y-m');
        $monthLabel = $monthStartDt->format('F Y');
        $year = (int) $monthStartDt->format('Y');
        $monthNumber = (int) $monthStartDt->format('n');
        $isCurrentMonth = ($normalizedMonth === $todayMonth);
        $todayDayIndex = $isCurrentMonth ? ((int) $referenceBogota->format('j') - 1) : null;

        // 1a. Resolve Colombian Statutory Holidays (Law 51 of 1983 / Ley Emiliani) for visible year
        $yearHolidays = ColombianStatutoryCalendar::getHolidaysForYear($year);

        // 1b. Resolve RBAC-gated Parafiscal Period statutory due dates strictly for privileged roles
        /** @var list<CalendarParafiscalMilestone> $parafiscalMilestones */
        $parafiscalMilestones = [];
        /** @var array<string, list<CalendarParafiscalMilestone>> $milestonesByDate */
        $milestonesByDate = [];
        if ($isPrivileged) {
            $parafiscalMilestones = $this->resolveParafiscalMilestonesForMonth(
                year: $year,
                monthStart: $monthStart,
                monthEnd: $monthEnd,
                targetProperties: $targetProperties,
                referenceNow: $referenceNow,
                todayDate: $todayDate
            );
            foreach ($parafiscalMilestones as $milestone) {
                $milestonesByDate[$milestone->dueDate][] = $milestone;
            }
        }

        // 1c. Build daily column headers enriched with holidays and privileged Parafiscal milestones
        $days = [];
        for ($dayIdx = 0; $dayIdx < $daysInMonth; $dayIdx++) {
            $dayDt = $monthStartDt->modify('+' . $dayIdx . ' days');
            $dateStr = $dayDt->format('Y-m-d');
            $isoWeekday = (int) $dayDt->format('N');
            $holidayName = $yearHolidays[$dateStr] ?? null;

            $days[] = new CalendarDayHeader(
                date: $dateStr,
                dayNumber: $dayIdx + 1,
                weekdayShort: $dayDt->format('D'),
                isWeekend: $isoWeekday >= 6,
                isToday: $dateStr === $todayDate,
                isPast: $dateStr < $todayDate,
                isHoliday: $holidayName !== null,
                holidayName: $holidayName,
                parafiscalMilestones: $milestonesByDate[$dateStr] ?? []
            );
        }

        // 1d. Resolve failed Condominium Clearances (ADR 0008) and active alert dismissals
        $registryLookaheadMax = $referenceBogota
            ->modify('+' . self::REGISTRY_WARNING_LOOKAHEAD_DAYS . ' days')
            ->format('Y-m-d');
        $failedClearanceMap = $this->loadFailedClearanceMap();
        $dismissedAlertIds = $this->loadDismissedAlertIds($normalizedProperty);

        // 2. Query reservations overlapping [monthStart, monthEnd] inclusively on Check-out Date
        // PdoReservationRepository::findOverlappingRange uses strict `check_in < :end AND check_out > :start`,
        // so passing [monthStart - 1 day, monthEnd + 1 day] yields `check_in <= monthEnd AND check_out >= monthStart`.
        $queryStart = $monthStartDt->modify('-1 day')->format('Y-m-d');
        $queryEnd = $nextMonthStart;
        $overlappingReservations = $this->reservationRepository->findOverlappingRange(
            $queryStart,
            $queryEnd,
            $normalizedProperty
        );

        /** @var array<string, list<CalendarTimelineBar>> $barsByProperty */
        $barsByProperty = [];
        /** @var array<string, array<string, bool>> $occupiedNightsByProperty */
        $occupiedNightsByProperty = [];
        /** @var array<string, array<string, bool>> $commercialNightsByProperty */
        $commercialNightsByProperty = [];
        /** @var array<string, array<string, bool>> $deductedNightsByProperty */
        $deductedNightsByProperty = [];
        /** @var array<string, array<string, bool>> $checkoutDatesByProperty */
        $checkoutDatesByProperty = [];
        /** @var array<string, array<string, bool>> $checkinDatesByProperty */
        $checkinDatesByProperty = [];
        /** @var array<string, array<string, list<string>>> $checkoutGuestsByProperty */
        $checkoutGuestsByProperty = [];
        /** @var array<string, array<string, list<string>>> $checkinGuestsByProperty */
        $checkinGuestsByProperty = [];
        /** @var array<string, list<array<string, mixed>>> $activeReservationRowsByProperty */
        $activeReservationRowsByProperty = [];

        $reservationWarningsCount = 0;
        $channelBlockWarningsCount = 0;
        $unonboardedChannelBlocksCount = 0;

        foreach ($targetProperties as $pid) {
            $barsByProperty[$pid] = [];
            $occupiedNightsByProperty[$pid] = [];
            $commercialNightsByProperty[$pid] = [];
            $deductedNightsByProperty[$pid] = [];
            $checkoutDatesByProperty[$pid] = [];
            $checkinDatesByProperty[$pid] = [];
            $checkoutGuestsByProperty[$pid] = [];
            $checkinGuestsByProperty[$pid] = [];
            $activeReservationRowsByProperty[$pid] = [];
        }

        foreach ($overlappingReservations as $reservation) {
            $pid = $reservation->propertyId;
            if (!isset($barsByProperty[$pid])) {
                continue;
            }

            // Defensive boundary check in case an injected repository fake uses wider bounds
            if ($reservation->checkIn > $monthEnd || $reservation->checkOut < $monthStart) {
                continue;
            }

            // Exclude Cancelled Reservations from the Reservation Calendar
            if ($reservation->status->isCancelled()) {
                continue;
            }

            // Exclude expired Pending Reservations exceeding Standard or Voucher Hold Window (ADR 0003)
            if (
                $reservation->status->isPending()
                && !$reservation->isHolding($referenceNow, $this->standardHoldMinutes, $this->voucherHoldHours)
            ) {
                continue;
            }

            // Record active non-cancelled Reservation row for Channel Block Absorption (ADR 0007)
            $activeReservationRowsByProperty[$pid][] = [
                'property_id' => $reservation->propertyId,
                'status' => $reservation->status->value,
                'channel_block_uid' => $reservation->channelBlockUid ?? '',
                'check_in' => $reservation->checkIn,
                'check_out' => $reservation->checkOut,
                'source' => $reservation->source,
            ];

            $isConcluded = $reservation->isConcluded($referenceNow);
            $reservationWarnings = $this->evaluateReservationWarnings(
                reservation: $reservation,
                isConcluded: $isConcluded,
                todayDate: $todayDate,
                registryLookaheadMax: $registryLookaheadMax,
                failedClearanceMap: $failedClearanceMap,
                dismissedAlertIds: $dismissedAlertIds
            );

            $clearance = $this->loadClearanceForReservation($reservation->reservationUid);
            [$clearanceStatusLabel, $clearanceStatusKey] = $this->resolveClearanceStatus(
                reservation: $reservation,
                clearance: $clearance,
                failedClearanceMap: $failedClearanceMap
            );

            $bar = $this->buildReservationBar(
                reservation: $reservation,
                monthStart: $monthStart,
                monthEnd: $monthEnd,
                daysInMonth: $daysInMonth,
                referenceNow: $referenceNow,
                warningMessages: $reservationWarnings,
                clearanceStatus: $clearanceStatusLabel,
                clearanceStatusKey: $clearanceStatusKey
            );
            if ($bar === null) {
                continue;
            }

            $barsByProperty[$pid][] = $bar;
            $reservationWarningsCount += count($reservationWarnings);

            // Record Check-in Date, Check-out Date, and occupied Nights within visible month
            if ($reservation->checkIn >= $monthStart && $reservation->checkIn <= $monthEnd) {
                $checkinDatesByProperty[$pid][$reservation->checkIn] = true;
                $checkinGuestsByProperty[$pid][$reservation->checkIn][] = $bar->label;
            }
            if ($reservation->checkOut >= $monthStart && $reservation->checkOut <= $monthEnd) {
                $checkoutDatesByProperty[$pid][$reservation->checkOut] = true;
                $checkoutGuestsByProperty[$pid][$reservation->checkOut][] = $bar->label;
            }

            $this->markOccupiedNights(
                occupiedNights: $occupiedNightsByProperty[$pid],
                startDate: $reservation->checkIn,
                endDate: $reservation->checkOut,
                monthStart: $monthStart,
                nextMonthStart: $nextMonthStart,
                bogotaTz: $bogotaTz
            );

            // Canonical Available Night / Occupied Night accounting (Confirmed/Concluded commercial stays vs Owner Stays)
            if ($reservation->status->isConfirmed()) {
                if (strtolower(trim($reservation->source)) === 'owner_stay') {
                    $this->markOccupiedNights(
                        occupiedNights: $deductedNightsByProperty[$pid],
                        startDate: $reservation->checkIn,
                        endDate: $reservation->checkOut,
                        monthStart: $monthStart,
                        nextMonthStart: $nextMonthStart,
                        bogotaTz: $bogotaTz
                    );
                } else {
                    $this->markOccupiedNights(
                        occupiedNights: $commercialNightsByProperty[$pid],
                        startDate: $reservation->checkIn,
                        endDate: $reservation->checkOut,
                        monthStart: $monthStart,
                        nextMonthStart: $nextMonthStart,
                        bogotaTz: $bogotaTz
                    );
                }
            }
        }

        // 3. Query Maintenance Blocks overlapping [monthStart, monthEnd] (ADR 0006)
        if ($this->maintenanceBlockRepository !== null) {
            $overlappingBlocks = $this->maintenanceBlockRepository->getBlocksForRange(
                $normalizedProperty,
                $queryStart,
                $queryEnd
            );

            foreach ($overlappingBlocks as $block) {
                $pid = $block->propertyId;
                if (!isset($barsByProperty[$pid])) {
                    continue;
                }

                if ($block->startDate > $monthEnd || $block->endDate < $monthStart) {
                    continue;
                }

                $bar = $this->buildMaintenanceBlockBar(
                    block: $block,
                    monthStart: $monthStart,
                    monthEnd: $monthEnd,
                    daysInMonth: $daysInMonth,
                    todayDate: $todayDate,
                    referenceBogota: $referenceBogota
                );
                if ($bar === null) {
                    continue;
                }

                $barsByProperty[$pid][] = $bar;
                $this->markOccupiedNights(
                    occupiedNights: $occupiedNightsByProperty[$pid],
                    startDate: $block->startDate,
                    endDate: $block->endDate,
                    monthStart: $monthStart,
                    nextMonthStart: $nextMonthStart,
                    bogotaTz: $bogotaTz
                );
                $this->markOccupiedNights(
                    occupiedNights: $deductedNightsByProperty[$pid],
                    startDate: $block->startDate,
                    endDate: $block->endDate,
                    monthStart: $monthStart,
                    nextMonthStart: $nextMonthStart,
                    bogotaTz: $bogotaTz
                );
            }
        }

        // 4. Query ephemeral Channel Blocks & apply Channel Block Absorption (ADR 0007)
        if ($this->ledger !== null) {
            foreach ($targetProperties as $pid) {
                try {
                    $channelBlocks = $this->ledger->getChannelBlocks($pid);
                } catch (Throwable) {
                    $channelBlocks = [];
                }

                foreach ($channelBlocks as $channelBlock) {
                    if ($channelBlock->startDate > $monthEnd || $channelBlock->endDate < $monthStart) {
                        continue;
                    }

                    if ($this->isChannelBlockAbsorbed($channelBlock, $activeReservationRowsByProperty[$pid])) {
                        continue;
                    }

                    $channelBlockWarnings = $this->evaluateChannelBlockWarnings(
                        channelBlock: $channelBlock,
                        todayDate: $todayDate,
                        dismissedAlertIds: $dismissedAlertIds
                    );

                    $bar = $this->buildChannelBlockBar(
                        channelBlock: $channelBlock,
                        monthStart: $monthStart,
                        monthEnd: $monthEnd,
                        daysInMonth: $daysInMonth,
                        warningMessages: $channelBlockWarnings
                    );
                    if ($bar === null) {
                        continue;
                    }

                    $barsByProperty[$pid][] = $bar;
                    $unonboardedChannelBlocksCount++;
                    $channelBlockWarningsCount += count($channelBlockWarnings);

                    $this->markOccupiedNights(
                        occupiedNights: $occupiedNightsByProperty[$pid],
                        startDate: $channelBlock->startDate,
                        endDate: $channelBlock->endDate,
                        monthStart: $monthStart,
                        nextMonthStart: $nextMonthStart,
                        bogotaTz: $bogotaTz
                    );
                }
            }
        }

        // 5. Detect genuine Reservation conflicts, pack bars into non-overlapping sub-lanes,
        // resolve Turnover Indicators, Seasonal Rate Tier bands, and Month Summary Strip metrics
        $propertyTimelines = [];
        /** @var list<CalendarPropertySummaryMetric> $propertySummaryMetrics */
        $propertySummaryMetrics = [];
        $totalOccupiedNights = 0;
        $totalAvailableNights = 0;
        $totalDeductedNights = 0;
        $totalTurnovers = 0;

        foreach ($targetProperties as $pid) {
            $barsWithConflicts = $this->applyReservationConflicts($barsByProperty[$pid]);
            $lanes = $this->packIntoLanes($barsWithConflicts);
            $rateBands = $this->buildRateBandsForProperty(
                propertyId: $pid,
                year: $year,
                monthStart: $monthStart,
                monthEnd: $monthEnd,
                days: $days
            );
            [$turnoverDates, $turnovers] = $this->buildTurnoversForProperty(
                propertyId: $pid,
                days: $days,
                checkoutDates: $checkoutDatesByProperty[$pid],
                checkinDates: $checkinDatesByProperty[$pid],
                checkoutGuests: $checkoutGuestsByProperty[$pid],
                checkinGuests: $checkinGuestsByProperty[$pid]
            );

            $accentTheme = $pid === '1606' ? 'sky' : 'purple';
            $propertyLabel = 'Property ' . $pid;

            $propertyMetric = $this->buildPropertySummaryMetric(
                propertyId: $pid,
                propertyLabel: $propertyLabel,
                accentTheme: $accentTheme,
                days: $days,
                commercialNights: $commercialNightsByProperty[$pid],
                deductedNights: $deductedNightsByProperty[$pid],
                turnoversCount: count($turnovers)
            );
            $propertySummaryMetrics[] = $propertyMetric;
            $totalOccupiedNights += $propertyMetric->occupiedNights;
            $totalAvailableNights += $propertyMetric->availableNights;
            $totalDeductedNights += $propertyMetric->deductedNights;
            $totalTurnovers += $propertyMetric->turnoversCount;

            $propertyTimelines[] = new CalendarPropertyTimeline(
                propertyId: $pid,
                propertyLabel: $propertyLabel,
                accentTheme: $accentTheme,
                lanes: $lanes,
                occupiedNightsByDate: $occupiedNightsByProperty[$pid],
                checkoutDates: $checkoutDatesByProperty[$pid],
                checkinDates: $checkinDatesByProperty[$pid],
                rateBands: $rateBands,
                turnoverDates: $turnoverDates,
                turnovers: $turnovers
            );
        }

        $portfolioOccupancyPercent = $totalAvailableNights > 0
            ? round(($totalOccupiedNights / $totalAvailableNights) * 100.0, 1)
            : 0.0;

        $summary = new CalendarMonthSummary(
            propertyMetrics: $propertySummaryMetrics,
            totalOccupiedNights: $totalOccupiedNights,
            totalAvailableNights: $totalAvailableNights,
            totalDeductedNights: $totalDeductedNights,
            portfolioOccupancyPercent: $portfolioOccupancyPercent,
            totalTurnovers: $totalTurnovers,
            activeWarningsCount: $reservationWarningsCount + $channelBlockWarningsCount,
            reservationWarningsCount: $reservationWarningsCount,
            channelBlockWarningsCount: $channelBlockWarningsCount,
            unonboardedChannelBlocksCount: $unonboardedChannelBlocksCount
        );

        $minYear = min($todayYear, $year) - 2;
        $maxYear = max($todayYear, $year) + 2;
        /** @var list<int> $availableYears */
        $availableYears = range($minYear, $maxYear);

        return new ReservationCalendarViewData(
            month: $normalizedMonth,
            year: $year,
            monthNumber: $monthNumber,
            monthLabel: $monthLabel,
            monthStart: $monthStart,
            monthEnd: $monthEnd,
            daysInMonth: $daysInMonth,
            previousMonth: $previousMonth,
            nextMonth: $nextMonth,
            todayDate: $todayDate,
            todayMonth: $todayMonth,
            isCurrentMonth: $isCurrentMonth,
            todayDayIndex: $todayDayIndex,
            propertyFilter: $normalizedProperty,
            days: $days,
            properties: $propertyTimelines,
            availableYears: $availableYears,
            parafiscalMilestones: $parafiscalMilestones,
            summary: $summary
        );
    }

    public static function normalizeMonth(?string $month, string $fallbackMonth): string
    {
        if ($month === null) {
            return $fallbackMonth;
        }

        $trimmed = trim($month);
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $trimmed) === 1) {
            return $trimmed;
        }

        return $fallbackMonth;
    }

    public static function normalizePropertyFilter(string $propertyFilter): string
    {
        $trimmed = trim($propertyFilter);
        return in_array($trimmed, self::MANAGED_PROPERTIES, true) ? $trimmed : 'all';
    }

    /**
     * Normalizes the optional non-destructive Booking Source highlight filter parameter.
     */
    public static function normalizeHighlightSource(mixed $raw): string
    {
        if ($raw === null || !is_scalar($raw)) {
            return 'all';
        }

        return match (strtolower(trim((string) $raw))) {
            'direct', 'web' => CalendarTimelineBar::SOURCE_DIRECT,
            'external', 'airbnb' => CalendarTimelineBar::SOURCE_EXTERNAL,
            'manual', 'bank_transfer', 'cash', 'manual_override' => CalendarTimelineBar::SOURCE_MANUAL,
            'owner', 'owner_stay' => CalendarTimelineBar::SOURCE_OWNER,
            default => 'all',
        };
    }

    /**
     * Normalizes the optional non-destructive Registry Pending highlight filter parameter.
     */
    public static function normalizeHighlightRegistry(mixed $raw): string
    {
        if ($raw === null || !is_scalar($raw)) {
            return 'all';
        }

        return match (strtolower(trim((string) $raw))) {
            'pending', '1', 'true', 'yes', 'on' => 'pending',
            default => 'all',
        };
    }

    /**
     * Parses a boolean contextual layer toggle query parameter (`show_rates`, `show_holidays`).
     */
    public static function parseLayerToggle(mixed $rawValue, bool $default = true): bool
    {
        if ($rawValue === null || !is_scalar($rawValue)) {
            return $default;
        }

        $normalized = strtolower(trim((string) $rawValue));
        if ($normalized === '') {
            return $default;
        }

        if (in_array($normalized, ['0', 'false', 'off', 'no'], true)) {
            return false;
        }

        if (in_array($normalized, ['1', 'true', 'on', 'yes'], true)) {
            return true;
        }

        return $default;
    }

    /**
     * Assembles a canonical `/reservations?view=calendar...` URL preserving active month,
     * Property Filter, contextual layer toggles, and non-destructive Highlight Filters.
     */
    public static function buildCalendarUrl(
        string $month = '',
        string $propertyFilter = 'all',
        bool $showRates = true,
        bool $showHolidays = true,
        string $highlightSource = 'all',
        string $highlightRegistry = 'all'
    ): string {
        $params = ['view' => 'calendar'];
        $trimmedMonth = trim($month);
        if ($trimmedMonth !== '') {
            $params['month'] = $trimmedMonth;
        }
        $normalizedProperty = self::normalizePropertyFilter($propertyFilter);
        if ($normalizedProperty !== 'all') {
            $params['property_id'] = $normalizedProperty;
        }
        if (!$showRates) {
            $params['show_rates'] = '0';
        }
        if (!$showHolidays) {
            $params['show_holidays'] = '0';
        }
        $normalizedSource = self::normalizeHighlightSource($highlightSource);
        if ($normalizedSource !== 'all') {
            $params['highlight_source'] = $normalizedSource;
        }
        $normalizedRegistry = self::normalizeHighlightRegistry($highlightRegistry);
        if ($normalizedRegistry === 'pending') {
            $params['highlight_registry'] = 'pending';
        }

        return '/reservations?' . http_build_query($params);
    }

    /**
     * Computes half-open Night bar geometry with half-day inset Check-in / Check-out edges.
     *
     * @return ?array{
     *     leftPercent: float,
     *     widthPercent: float,
     *     visibleStartDayIndex: int,
     *     visibleEndDayIndex: int,
     *     continuesFromPreviousMonth: bool,
     *     continuesIntoNextMonth: bool,
     *     isCheckoutStubOnly: bool,
     *     nights: int
     * }
     */
    private function computeBarGeometry(
        string $startDate,
        string $endDate,
        string $monthStart,
        string $monthEnd,
        int $daysInMonth
    ): ?array {
        $startOffset = $this->daysBetween($monthStart, $startDate);
        $endOffset = $this->daysBetween($monthStart, $endDate);

        $continuesFromPreviousMonth = ($startDate < $monthStart);
        $continuesIntoNextMonth = ($endDate > $monthEnd);
        $isCheckoutStubOnly = ($endDate === $monthStart);

        // Half-open Night geometry with half-day inset Check-in / Check-out edges:
        // Column i spans [i, i+1), with morning departure [i, i+0.5) and afternoon arrival [i+0.5, i+1).
        $visualStart = max(0.0, $startOffset + 0.5);
        $visualEnd = min((float) $daysInMonth, $endOffset + 0.5);

        if ($visualEnd <= $visualStart) {
            return null;
        }

        $leftPercent = round(($visualStart / $daysInMonth) * 100.0, 4);
        $widthPercent = round((($visualEnd - $visualStart) / $daysInMonth) * 100.0, 4);

        $visibleStartDayIndex = max(0, min($daysInMonth - 1, $startOffset));
        $visibleEndDayIndex = $isCheckoutStubOnly
            ? 0
            : max(0, min($daysInMonth - 1, $endOffset));

        $nights = max(1, $this->daysBetween($startDate, $endDate));

        return [
            'leftPercent' => $leftPercent,
            'widthPercent' => $widthPercent,
            'visibleStartDayIndex' => $visibleStartDayIndex,
            'visibleEndDayIndex' => $visibleEndDayIndex,
            'continuesFromPreviousMonth' => $continuesFromPreviousMonth,
            'continuesIntoNextMonth' => $continuesIntoNextMonth,
            'isCheckoutStubOnly' => $isCheckoutStubOnly,
            'nights' => $nights,
        ];
    }

    /**
     * @param list<string> $warningMessages
     */
    private function buildReservationBar(
        Reservation $reservation,
        string $monthStart,
        string $monthEnd,
        int $daysInMonth,
        DateTimeImmutable $referenceNow,
        array $warningMessages = [],
        string $clearanceStatus = 'Awaiting Guest Registry',
        string $clearanceStatusKey = 'awaiting_registry'
    ): ?CalendarTimelineBar {
        $geometry = $this->computeBarGeometry(
            startDate: $reservation->checkIn,
            endDate: $reservation->checkOut,
            monthStart: $monthStart,
            monthEnd: $monthEnd,
            daysInMonth: $daysInMonth
        );
        if ($geometry === null) {
            return null;
        }

        $isPending = $reservation->status->isPending();
        $isConcluded = $reservation->isConcluded($referenceNow);
        $isPiiRedacted = ($reservation->piiRedactedAt !== null)
            || ($reservation->guestName === PiiRedactionServiceInterface::REDACTED_GUEST_NAME);

        $label = $isPiiRedacted
            ? PiiRedactionServiceInterface::REDACTED_GUEST_NAME
            : (trim($reservation->guestName) !== '' ? trim($reservation->guestName) : 'Guest');

        [$sourceGroup, $sourceLabel] = $this->classifyBookingSource($reservation->source);

        $statusKey = $isPending ? 'pending' : ($isConcluded ? 'concluded' : 'confirmed');
        $statusDisplay = $isPending
            ? ($reservation->isVoucherHold() ? 'Pending (Cash Voucher Hold)' : 'Pending Reservation')
            : ($isConcluded ? 'Concluded Reservation' : 'Confirmed Reservation');

        $hasWarning = $warningMessages !== [];
        $popoverPayload = [
            'type' => CalendarTimelineBar::TYPE_RESERVATION,
            'uid' => $reservation->reservationUid,
            'title' => $label,
            'property' => 'Property ' . $reservation->propertyId,
            'checkIn' => $reservation->checkIn,
            'checkOut' => $reservation->checkOut,
            'nights' => $geometry['nights'],
            'sourceLabel' => $sourceLabel,
            'sourceGroup' => $sourceGroup,
            'status' => $statusDisplay,
            'statusKey' => $statusKey,
            'totalCop' => number_format($reservation->totalPrice, 0, '.', ','),
            'registryCompleted' => $reservation->registryCompleted,
            'clearance_status' => $clearanceStatus,
            'clearanceStatusKey' => $clearanceStatusKey,
            'isPiiRedacted' => $isPiiRedacted,
            'isCheckoutStubOnly' => $geometry['isCheckoutStubOnly'],
            'continuesFromPreviousMonth' => $geometry['continuesFromPreviousMonth'],
            'continuesIntoNextMonth' => $geometry['continuesIntoNextMonth'],
            'hasWarning' => $hasWarning,
        ];
        if ($hasWarning) {
            $popoverPayload['warnings'] = $warningMessages;
        }

        return new CalendarTimelineBar(
            id: $reservation->reservationUid,
            entityType: CalendarTimelineBar::TYPE_RESERVATION,
            propertyId: $reservation->propertyId,
            startDate: $reservation->checkIn,
            endDate: $reservation->checkOut,
            nights: $geometry['nights'],
            label: $label,
            status: $statusKey,
            source: strtolower($reservation->source),
            sourceGroup: $sourceGroup,
            sourceLabel: $sourceLabel,
            isPending: $isPending,
            isConcluded: $isConcluded,
            isPiiRedacted: $isPiiRedacted,
            totalPriceCop: $reservation->totalPrice,
            registryCompleted: $reservation->registryCompleted,
            leftPercent: $geometry['leftPercent'],
            widthPercent: $geometry['widthPercent'],
            visibleStartDayIndex: $geometry['visibleStartDayIndex'],
            visibleEndDayIndex: $geometry['visibleEndDayIndex'],
            continuesFromPreviousMonth: $geometry['continuesFromPreviousMonth'],
            continuesIntoNextMonth: $geometry['continuesIntoNextMonth'],
            isCheckoutStubOnly: $geometry['isCheckoutStubOnly'],
            detailUrl: '/reservations/' . urlencode($reservation->reservationUid),
            hasWarning: $hasWarning,
            warningMessages: $warningMessages,
            popoverPayload: $popoverPayload
        );
    }

    /**
     * Classifies raw Reservation source strings into canonical Booking Source palette groups.
     *
     * @return array{0: string, 1: string} [sourceGroup, humanReadableLabel]
     */
    private function classifyBookingSource(string $rawSource): array
    {
        return match (strtolower(trim($rawSource))) {
            'web' => [CalendarTimelineBar::SOURCE_DIRECT, 'Direct Online'],
            'airbnb' => [CalendarTimelineBar::SOURCE_EXTERNAL, 'External OTA (Airbnb)'],
            'owner_stay' => [CalendarTimelineBar::SOURCE_OWNER, 'Owner Stay'],
            'bank_transfer' => [CalendarTimelineBar::SOURCE_MANUAL, 'Manual (Bank Wire)'],
            'cash' => [CalendarTimelineBar::SOURCE_MANUAL, 'Manual (Cash)'],
            'manual_override' => [CalendarTimelineBar::SOURCE_MANUAL, 'Manual Override'],
            default => [CalendarTimelineBar::SOURCE_MANUAL, 'Manual Reservation'],
        };
    }

    /**
     * Marks all calendar Nights occupied by a half-open [startDate, endDate) interval
     * within the visible month window.
     *
     * @param array<string, bool> $occupiedNights
     */
    private function markOccupiedNights(
        array &$occupiedNights,
        string $startDate,
        string $endDate,
        string $monthStart,
        string $nextMonthStart,
        DateTimeZone $bogotaTz
    ): void {
        $nightStart = $startDate > $monthStart ? $startDate : $monthStart;
        $nightEndExclusive = $endDate < $nextMonthStart ? $endDate : $nextMonthStart;
        if ($nightStart >= $nightEndExclusive) {
            return;
        }

        $cursor = new DateTimeImmutable($nightStart . ' 00:00:00', $bogotaTz);
        $limit = new DateTimeImmutable($nightEndExclusive . ' 00:00:00', $bogotaTz);
        while ($cursor < $limit) {
            $occupiedNights[$cursor->format('Y-m-d')] = true;
            $cursor = $cursor->modify('+1 day');
        }
    }

    /**
     * Checks whether an imported Channel Block is absorbed by any active non-cancelled
     * Reservation on the same Property per ADR 0007 (Channel Block Absorption).
     *
     * @param list<array<string, mixed>> $reservationRows
     */
    private function isChannelBlockAbsorbed(ChannelBlock $channelBlock, array $reservationRows): bool
    {
        foreach ($reservationRows as $row) {
            if ($channelBlock->isAbsorbedByRow($row)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Builds a timeline bar DTO for an authoritative Maintenance Block (ADR 0006).
     */
    private function buildMaintenanceBlockBar(
        MaintenanceBlock $block,
        string $monthStart,
        string $monthEnd,
        int $daysInMonth,
        string $todayDate,
        DateTimeImmutable $referenceBogota
    ): ?CalendarTimelineBar {
        $geometry = $this->computeBarGeometry(
            startDate: $block->startDate,
            endDate: $block->endDate,
            monthStart: $monthStart,
            monthEnd: $monthEnd,
            daysInMonth: $daysInMonth
        );
        if ($geometry === null) {
            return null;
        }

        $isConcluded = $block->isConcluded($referenceBogota);
        $isActive = !$isConcluded && $block->startDate <= $todayDate && $block->endDate > $todayDate;

        $statusKey = $isConcluded ? 'concluded' : ($isActive ? 'active' : 'upcoming');
        $statusDisplay = $isConcluded
            ? 'Concluded'
            : ($isActive ? 'Active Hold' : 'Upcoming Hold');

        $creatorName = trim((string) ($block->createdByName ?? ''));
        if ($creatorName === '') {
            $creatorName = 'Admin';
        }
        $blockId = $block->id !== null ? (string) $block->id : md5($block->propertyId . '_' . $block->startDate . '_' . $block->endDate);
        $detailUrl = $block->id !== null ? '/calendar-blocks/' . $block->id : '/calendar-blocks';

        $popoverPayload = [
            'type' => CalendarTimelineBar::TYPE_MAINTENANCE_BLOCK,
            'id' => $block->id,
            'title' => $block->reason,
            'property' => 'Property ' . $block->propertyId,
            'checkIn' => $block->startDate,
            'checkOut' => $block->endDate,
            'nights' => $geometry['nights'],
            'sourceLabel' => 'Maintenance Block',
            'status' => $statusDisplay,
            'statusKey' => $statusKey,
            'createdByName' => $creatorName,
            'createdAt' => $block->getCreatedAtString(),
            'isConcluded' => $isConcluded,
            'isCheckoutStubOnly' => $geometry['isCheckoutStubOnly'],
            'continuesFromPreviousMonth' => $geometry['continuesFromPreviousMonth'],
            'continuesIntoNextMonth' => $geometry['continuesIntoNextMonth'],
        ];

        return new CalendarTimelineBar(
            id: $blockId,
            entityType: CalendarTimelineBar::TYPE_MAINTENANCE_BLOCK,
            propertyId: $block->propertyId,
            startDate: $block->startDate,
            endDate: $block->endDate,
            nights: $geometry['nights'],
            label: $block->reason,
            status: $statusKey,
            source: 'maintenance',
            sourceGroup: CalendarTimelineBar::SOURCE_MAINTENANCE,
            sourceLabel: 'Maintenance Block',
            isPending: false,
            isConcluded: $isConcluded,
            isPiiRedacted: false,
            totalPriceCop: 0.0,
            registryCompleted: false,
            leftPercent: $geometry['leftPercent'],
            widthPercent: $geometry['widthPercent'],
            visibleStartDayIndex: $geometry['visibleStartDayIndex'],
            visibleEndDayIndex: $geometry['visibleEndDayIndex'],
            continuesFromPreviousMonth: $geometry['continuesFromPreviousMonth'],
            continuesIntoNextMonth: $geometry['continuesIntoNextMonth'],
            isCheckoutStubOnly: $geometry['isCheckoutStubOnly'],
            detailUrl: $detailUrl,
            popoverPayload: $popoverPayload,
            htmxTarget: '#drawer-container'
        );
    }

    /**
     * Builds a timeline bar DTO for an un-onboarded ephemeral Channel Block (ADR 0002 / ADR 0007).
     *
     * @param list<string> $warningMessages
     */
    private function buildChannelBlockBar(
        ChannelBlock $channelBlock,
        string $monthStart,
        string $monthEnd,
        int $daysInMonth,
        array $warningMessages = []
    ): ?CalendarTimelineBar {
        $geometry = $this->computeBarGeometry(
            startDate: $channelBlock->startDate,
            endDate: $channelBlock->endDate,
            monthStart: $monthStart,
            monthEnd: $monthEnd,
            daysInMonth: $daysInMonth
        );
        if ($geometry === null) {
            return null;
        }

        $rawSource = strtolower(trim($channelBlock->source));
        $normalizedSource = $rawSource !== '' ? $rawSource : 'airbnb';
        $channelDisplayName = $normalizedSource === 'airbnb'
            ? 'Airbnb'
            : ucfirst($normalizedSource);
        $sourceLabel = $channelDisplayName . ' Channel Block';
        $label = $channelDisplayName . ' Channel Block';
        $uid = $channelBlock->uid();

        $detailUrl = '/reservations/new?' . http_build_query([
            'property_id' => $channelBlock->propertyId,
            'check_in' => $channelBlock->startDate,
            'check_out' => $channelBlock->endDate,
            'source' => $normalizedSource,
            'channel_block_uid' => $uid,
        ]);

        $hasWarning = $warningMessages !== [];
        $popoverPayload = [
            'type' => CalendarTimelineBar::TYPE_CHANNEL_BLOCK,
            'uid' => $uid,
            'title' => $label,
            'property' => 'Property ' . $channelBlock->propertyId,
            'checkIn' => $channelBlock->startDate,
            'checkOut' => $channelBlock->endDate,
            'nights' => $geometry['nights'],
            'sourceLabel' => $sourceLabel,
            'status' => 'Un-onboarded',
            'statusKey' => 'unonboarded',
            'channelBlockUid' => $uid,
            'isCheckoutStubOnly' => $geometry['isCheckoutStubOnly'],
            'continuesFromPreviousMonth' => $geometry['continuesFromPreviousMonth'],
            'continuesIntoNextMonth' => $geometry['continuesIntoNextMonth'],
            'hasWarning' => $hasWarning,
        ];
        if ($hasWarning) {
            $popoverPayload['warnings'] = $warningMessages;
        }

        return new CalendarTimelineBar(
            id: $uid,
            entityType: CalendarTimelineBar::TYPE_CHANNEL_BLOCK,
            propertyId: $channelBlock->propertyId,
            startDate: $channelBlock->startDate,
            endDate: $channelBlock->endDate,
            nights: $geometry['nights'],
            label: $label,
            status: 'unonboarded',
            source: $normalizedSource,
            sourceGroup: CalendarTimelineBar::SOURCE_CHANNEL_BLOCK,
            sourceLabel: $sourceLabel,
            isPending: false,
            isConcluded: false,
            isPiiRedacted: false,
            totalPriceCop: 0.0,
            registryCompleted: false,
            leftPercent: $geometry['leftPercent'],
            widthPercent: $geometry['widthPercent'],
            visibleStartDayIndex: $geometry['visibleStartDayIndex'],
            visibleEndDayIndex: $geometry['visibleEndDayIndex'],
            continuesFromPreviousMonth: $geometry['continuesFromPreviousMonth'],
            continuesIntoNextMonth: $geometry['continuesIntoNextMonth'],
            isCheckoutStubOnly: $geometry['isCheckoutStubOnly'],
            detailUrl: $detailUrl,
            hasWarning: $hasWarning,
            warningMessages: $warningMessages,
            popoverPayload: $popoverPayload,
            htmxTarget: '#modal-container'
        );
    }

    /**
     * Detects genuine same-Night Reservation conflicts between two Reservations or between
     * a Reservation and an un-onboarded Channel Block.
     *
     * Note: Maintenance Block + Channel Block coexistence (ADR 0006) stacks into separate
     * sub-lanes without triggering a false Reservation conflict indicator.
     *
     * @param list<CalendarTimelineBar> $bars
     * @return list<CalendarTimelineBar>
     */
    private function applyReservationConflicts(array $bars): array
    {
        $count = count($bars);
        if ($count < 2) {
            return $bars;
        }

        /** @var array<int, list<string>> $conflictMessagesByIndex */
        $conflictMessagesByIndex = [];

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $a = $bars[$i];
                $b = $bars[$j];

                // Half-open [startDate, endDate) Night overlap check
                if (!($a->startDate < $b->endDate && $a->endDate > $b->startDate)) {
                    continue;
                }

                if (!$this->isReservationConflictPair($a, $b)) {
                    continue;
                }

                $conflictMessagesByIndex[$i][] = $this->formatConflictMessage($b);
                $conflictMessagesByIndex[$j][] = $this->formatConflictMessage($a);
            }
        }

        if ($conflictMessagesByIndex === []) {
            return $bars;
        }

        $result = [];
        foreach ($bars as $idx => $bar) {
            if (isset($conflictMessagesByIndex[$idx])) {
                $result[] = $bar->withConflict($conflictMessagesByIndex[$idx]);
            } else {
                $result[] = $bar;
            }
        }

        return $result;
    }

    private function isReservationConflictPair(CalendarTimelineBar $a, CalendarTimelineBar $b): bool
    {
        $aIsRes = $a->entityType === CalendarTimelineBar::TYPE_RESERVATION;
        $bIsRes = $b->entityType === CalendarTimelineBar::TYPE_RESERVATION;
        $aIsChannel = $a->entityType === CalendarTimelineBar::TYPE_CHANNEL_BLOCK;
        $bIsChannel = $b->entityType === CalendarTimelineBar::TYPE_CHANNEL_BLOCK;

        return ($aIsRes && $bIsRes)
            || ($aIsRes && $bIsChannel)
            || ($aIsChannel && $bIsRes);
    }

    private function formatConflictMessage(CalendarTimelineBar $other): string
    {
        if ($other->entityType === CalendarTimelineBar::TYPE_CHANNEL_BLOCK) {
            return sprintf(
                'Reservation conflict: overlaps un-onboarded %s (%s → %s).',
                $other->sourceLabel,
                $other->startDate,
                $other->endDate
            );
        }

        return sprintf(
            'Reservation conflict: overlaps Reservation %s (%s → %s).',
            $other->label,
            $other->startDate,
            $other->endDate
        );
    }

    /**
     * Greedily packs timeline bars into the minimum number of non-overlapping horizontal sub-lanes
     * using half-open [startDate, endDate) semantics so same-day Turnovers share a single lane.
     *
     * @param list<CalendarTimelineBar> $bars
     * @return list<CalendarLane>
     */
    private function packIntoLanes(array $bars): array
    {
        if ($bars === []) {
            return [new CalendarLane(0, [])];
        }

        $typePriority = static fn (string $entityType): int => match ($entityType) {
            CalendarTimelineBar::TYPE_RESERVATION => 0,
            CalendarTimelineBar::TYPE_MAINTENANCE_BLOCK => 1,
            CalendarTimelineBar::TYPE_CHANNEL_BLOCK => 2,
            default => 3,
        };

        usort($bars, static function (CalendarTimelineBar $a, CalendarTimelineBar $b) use ($typePriority): int {
            $startCmp = strcmp($a->startDate, $b->startDate);
            if ($startCmp !== 0) {
                return $startCmp;
            }
            $priorityCmp = $typePriority($a->entityType) <=> $typePriority($b->entityType);
            if ($priorityCmp !== 0) {
                return $priorityCmp;
            }
            $endCmp = strcmp($a->endDate, $b->endDate);
            if ($endCmp !== 0) {
                return $endCmp;
            }
            return strcmp($a->id, $b->id);
        });

        /** @var list<list<CalendarTimelineBar>> $laneBuckets */
        $laneBuckets = [];
        /** @var list<string> $laneEndDates */
        $laneEndDates = [];

        foreach ($bars as $bar) {
            $placed = false;
            foreach ($laneEndDates as $laneIdx => $lastEndDate) {
                if ($lastEndDate <= $bar->startDate) {
                    $laneBuckets[$laneIdx][] = $bar;
                    $laneEndDates[$laneIdx] = $bar->endDate;
                    $placed = true;
                    break;
                }
            }

            if (!$placed) {
                $laneBuckets[] = [$bar];
                $laneEndDates[] = $bar->endDate;
            }
        }

        $lanes = [];
        foreach ($laneBuckets as $idx => $laneBars) {
            $lanes[] = new CalendarLane($idx, $laneBars);
        }

        return $lanes;
    }

    /**
     * Resolves and coalesces contiguous daily Seasonal Rate Tier bands (or amber default/unpriced-gap
     * spans) for a single Property across the visible calendar month.
     *
     * @param list<CalendarDayHeader> $days
     * @return list<CalendarRateBand>
     */
    private function buildRateBandsForProperty(
        string $propertyId,
        int $year,
        string $monthStart,
        string $monthEnd,
        array $days
    ): array {
        $daysInMonth = count($days);
        if ($daysInMonth === 0) {
            return [];
        }

        $ratesConfig = $this->ratesConfig ?? PropertyRatesConfig::createDefault();
        $defaultRate = $ratesConfig->getDefaultNightlyRate($propertyId);
        $defaultMinStay = $ratesConfig->getDefaultMinimumStay($propertyId);

        /** @var list<RateTier> $overlappingTiers */
        $overlappingTiers = [];
        if ($this->rateRepository !== null) {
            $yearTiers = $this->rateRepository->getRatesForProperty($propertyId, $year);
            foreach ($yearTiers as $tier) {
                if ($tier->startDate <= $monthEnd && $tier->endDate >= $monthStart) {
                    $overlappingTiers[] = $tier;
                }
            }
        }

        /** @var list<array{startIdx: int, endIdx: int, key: string, tier: ?RateTier}> $runs */
        $runs = [];
        foreach ($days as $dayIdx => $day) {
            $matchedTier = null;
            foreach ($overlappingTiers as $tier) {
                if ($tier->coversDate($day->date)) {
                    $matchedTier = $tier;
                    break;
                }
            }

            $runKey = $matchedTier !== null
                ? ($matchedTier->id !== null
                    ? 'tier:' . $matchedTier->id
                    : sprintf(
                        'tier:%s:%s:%s:%.2f:%d',
                        $matchedTier->seasonName,
                        $matchedTier->startDate,
                        $matchedTier->endDate,
                        $matchedTier->nightlyRateCop,
                        $matchedTier->minimumStay
                    ))
                : 'default';

            $lastIndex = count($runs) - 1;
            if ($lastIndex >= 0 && $runs[$lastIndex]['key'] === $runKey) {
                $runs[$lastIndex]['endIdx'] = $dayIdx;
            } else {
                $runs[] = [
                    'startIdx' => $dayIdx,
                    'endIdx' => $dayIdx,
                    'key' => $runKey,
                    'tier' => $matchedTier,
                ];
            }
        }

        $ratesUrl = '/rates?' . http_build_query([
            'property_id' => $propertyId,
            'year' => $year,
        ]);

        /** @var list<CalendarRateBand> $bands */
        $bands = [];
        foreach ($runs as $run) {
            $startIdx = $run['startIdx'];
            $endIdx = $run['endIdx'];
            $daySpan = ($endIdx - $startIdx) + 1;
            $bandStartDate = $days[$startIdx]->date;
            $bandEndDate = $days[$endIdx]->date;
            $leftPercent = round(($startIdx / $daysInMonth) * 100.0, 4);
            $widthPercent = round(($daySpan / $daysInMonth) * 100.0, 4);

            $tier = $run['tier'];
            if ($tier !== null) {
                $seasonName = trim($tier->seasonName) !== '' ? trim($tier->seasonName) : 'Seasonal Rate Tier';
                $nightlyRate = $tier->nightlyRateCop;
                $minStay = $tier->minimumStay;
                $isDefaultFallback = false;
                $tierStartDate = $tier->startDate;
                $tierEndDate = $tier->endDate;
                $rateTierId = $tier->id;
            } else {
                $seasonName = 'Default Base Rate';
                $nightlyRate = $defaultRate;
                $minStay = $defaultMinStay;
                $isDefaultFallback = true;
                $tierStartDate = $bandStartDate;
                $tierEndDate = $bandEndDate;
                $rateTierId = null;
            }

            $formattedRate = number_format($nightlyRate, 0, '.', ',');
            $popoverPayload = [
                'type' => 'rate_band',
                'title' => $seasonName,
                'property' => 'Property ' . $propertyId,
                'status' => $isDefaultFallback ? 'Default / Unpriced Gap' : 'Seasonal Rate Tier',
                'statusKey' => $isDefaultFallback ? 'rate_gap' : 'rate_tier',
                'nightlyRateCop' => $formattedRate,
                'minimumStay' => $minStay,
                'dateWindowStart' => $tierStartDate,
                'dateWindowEnd' => $tierEndDate,
                'visibleStart' => $bandStartDate,
                'visibleEnd' => $bandEndDate,
                'isDefaultFallback' => $isDefaultFallback,
                'subtitle' => $isDefaultFallback
                    ? 'No Seasonal Rate Tier configured — click to assign pricing in /rates'
                    : 'Click to manage Seasonal Rate Tiers in /rates',
            ];

            $bands[] = new CalendarRateBand(
                propertyId: $propertyId,
                rateTierId: $rateTierId,
                seasonName: $seasonName,
                nightlyRateCop: $nightlyRate,
                minimumStay: $minStay,
                isDefaultFallback: $isDefaultFallback,
                bandStartDate: $bandStartDate,
                bandEndDate: $bandEndDate,
                tierStartDate: $tierStartDate,
                tierEndDate: $tierEndDate,
                startDayIndex: $startIdx,
                daySpan: $daySpan,
                leftPercent: $leftPercent,
                widthPercent: $widthPercent,
                ratesUrl: $ratesUrl,
                popoverPayload: $popoverPayload
            );
        }

        return $bands;
    }

    /**
     * Resolves quarterly FONTUR Parafiscal Period statutory due-date milestones falling within
     * the visible calendar month. Must only be invoked for privileged Admin Users (admin/superadmin).
     *
     * @param list<string> $targetProperties
     * @return list<CalendarParafiscalMilestone>
     */
    private function resolveParafiscalMilestonesForMonth(
        int $year,
        string $monthStart,
        string $monthEnd,
        array $targetProperties,
        DateTimeImmutable $referenceNow,
        string $todayDate
    ): array {
        // Evaluate every candidate Parafiscal Period whose 20th Colombian business day
        // statutory due date can land in the visible calendar month (including months 2, 5, 8, 11
        // when Colombian holidays push the 20th business day into the following month).
        $candidatePeriodKeys = [
            sprintf('%04d-Q4', $year - 1),
            sprintf('%04d-Q1', $year),
            sprintf('%04d-Q2', $year),
            sprintf('%04d-Q3', $year),
            sprintf('%04d-Q4', $year),
        ];

        $ratesConfig = $this->ratesConfig ?? PropertyRatesConfig::createDefault();
        /** @var list<CalendarParafiscalMilestone> $milestones */
        $milestones = [];

        foreach ($candidatePeriodKeys as $candidatePeriodKey) {
            $dueDate = ColombianStatutoryCalendar::calculateQuarterDueDate($candidatePeriodKey);
            if ($dueDate < $monthStart || $dueDate > $monthEnd) {
                continue;
            }

            $qMeta = ColombianStatutoryCalendar::parseQuarterKey($candidatePeriodKey);
            $dayIndex = $this->daysBetween($monthStart, $dueDate);

            /** @var list<array{propertyId: string, rntNumber: string, status: string, statusLabel: string, calculatedContributionCop: string}> $propertyStatuses */
            $propertyStatuses = [];
            foreach ($targetProperties as $pid) {
                if ($this->financialReportEngine !== null) {
                    $period = $this->financialReportEngine->evaluateSingleParafiscalPeriod(
                        periodKey: $candidatePeriodKey,
                        propertyId: $pid,
                        now: $referenceNow
                    );
                    $propertyStatuses[] = [
                        'propertyId' => $pid,
                        'rntNumber' => $period->rntNumber,
                        'status' => $period->status,
                        'statusLabel' => $period->statusBadgeLabel(),
                        'calculatedContributionCop' => number_format(round($period->calculatedContribution), 0, '.', ','),
                    ];
                } else {
                    $fallbackStatus = $todayDate < $qMeta['period_end']
                        ? ParafiscalPeriod::STATUS_IN_PROGRESS
                        : ($todayDate <= $dueDate ? ParafiscalPeriod::STATUS_PENDING : ParafiscalPeriod::STATUS_OVERDUE);
                    $fallbackLabel = match ($fallbackStatus) {
                        ParafiscalPeriod::STATUS_IN_PROGRESS => 'In Progress',
                        ParafiscalPeriod::STATUS_PENDING => 'Pending',
                        default => 'Overdue',
                    };
                    $propertyStatuses[] = [
                        'propertyId' => $pid,
                        'rntNumber' => $ratesConfig->getRntNumber($pid),
                        'status' => $fallbackStatus,
                        'statusLabel' => $fallbackLabel,
                        'calculatedContributionCop' => '0',
                    ];
                }
            }

            $totalCount = count($propertyStatuses);
            $settledCount = 0;
            $anyOverdue = false;
            $anyPending = false;
            foreach ($propertyStatuses as $ps) {
                if ($ps['status'] === ParafiscalPeriod::STATUS_SETTLED) {
                    $settledCount++;
                } elseif ($ps['status'] === ParafiscalPeriod::STATUS_OVERDUE) {
                    $anyOverdue = true;
                } elseif ($ps['status'] === ParafiscalPeriod::STATUS_PENDING) {
                    $anyPending = true;
                }
            }

            $allSettled = ($totalCount > 0 && $settledCount === $totalCount);
            if ($allSettled) {
                $aggregateStatus = CalendarParafiscalMilestone::STATUS_SETTLED;
                $aggregateStatusLabel = 'Settled';
            } elseif ($anyOverdue) {
                $aggregateStatus = CalendarParafiscalMilestone::STATUS_OVERDUE;
                $aggregateStatusLabel = $settledCount > 0
                    ? sprintf('Overdue (%d/%d Settled)', $settledCount, $totalCount)
                    : 'Overdue';
            } elseif ($anyPending) {
                $aggregateStatus = CalendarParafiscalMilestone::STATUS_PENDING;
                $aggregateStatusLabel = $settledCount > 0
                    ? sprintf('Pending (%d/%d Settled)', $settledCount, $totalCount)
                    : 'Pending';
            } else {
                $aggregateStatus = CalendarParafiscalMilestone::STATUS_IN_PROGRESS;
                $aggregateStatusLabel = 'In Progress';
            }

            $propertySummaryLines = [];
            foreach ($propertyStatuses as $ps) {
                $propertySummaryLines[] = sprintf(
                    'Property %s (RNT #%s): %s ($%s COP)',
                    $ps['propertyId'],
                    $ps['rntNumber'],
                    $ps['statusLabel'],
                    $ps['calculatedContributionCop']
                );
            }

            $shortLabel = sprintf('Q%d', $qMeta['quarter']);
            $popoverPayload = [
                'type' => 'parafiscal',
                'title' => 'FONTUR Parafiscal Due Date',
                'periodKey' => $candidatePeriodKey,
                'periodLabel' => $qMeta['label'],
                'dueDate' => $dueDate,
                'status' => $aggregateStatusLabel,
                'statusKey' => $aggregateStatus,
                'isSettled' => $allSettled,
                'propertyStatuses' => $propertySummaryLines,
                'subtitle' => 'Click to review FONTUR Parafiscal Period in Financial Report',
            ];

            $milestones[] = new CalendarParafiscalMilestone(
                periodKey: $candidatePeriodKey,
                periodLabel: $qMeta['label'],
                dueDate: $dueDate,
                dayIndex: $dayIndex,
                status: $aggregateStatus,
                statusLabel: $aggregateStatusLabel,
                isSettled: $allSettled,
                shortLabel: $shortLabel,
                targetUrl: ParafiscalPeriod::DEEP_LINK_URL,
                propertyStatuses: $propertyStatuses,
                popoverPayload: $popoverPayload
            );
        }

        return $milestones;
    }

    /**
     * Loads the persisted Condominium Clearance Sync record for a visible Reservation (ADR 0008).
     */
    private function loadClearanceForReservation(string $reservationUid): ?CondominiumClearance
    {
        if ($this->clearanceRepository === null) {
            return null;
        }

        try {
            return $this->clearanceRepository->findByReservationUid($reservationUid);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Resolves canonical display label and state key for Condominium Clearance Sync in hover popovers.
     *
     * @param array<string, string> $failedClearanceMap
     * @return array{0: string, 1: string} [displayLabel, statusKey]
     */
    private function resolveClearanceStatus(
        Reservation $reservation,
        ?CondominiumClearance $clearance,
        array $failedClearanceMap
    ): array {
        if ($clearance !== null && $clearance->isSynced()) {
            $num = trim((string) ($clearance->clearanceNumber ?? ''));
            return [
                $num !== '' ? sprintf('Synced (#%s)', $num) : 'Synced',
                'synced',
            ];
        }

        if (
            ($clearance !== null && $clearance->isFailed())
            || isset($failedClearanceMap[$reservation->reservationUid])
        ) {
            return ['Failed', 'failed'];
        }

        if ($clearance !== null && $clearance->isPending()) {
            return ['Pending', 'pending'];
        }

        if ($reservation->registryCompleted) {
            return ['Pending', 'pending'];
        }

        return ['Awaiting Guest Registry', 'awaiting_registry'];
    }

    /**
     * Loads failed Condominium Clearance Sync error messages keyed by Reservation UID (ADR 0008).
     *
     * @return array<string, string>
     */
    private function loadFailedClearanceMap(): array
    {
        if ($this->clearanceRepository === null) {
            return [];
        }

        /** @var array<string, string> $map */
        $map = [];
        try {
            foreach ($this->clearanceRepository->findFailedClearances(200) as $clearance) {
                $err = trim((string) ($clearance->errorMessage ?? ''));
                if (mb_strlen($err) > 120) {
                    $err = mb_substr($err, 0, 117) . '...';
                }
                $map[$clearance->reservationUid] = $err;
            }
        } catch (Throwable) {
            return [];
        }

        return $map;
    }

    /**
     * Loads dismissed Operational Alert IDs scoped by the active Property Filter.
     *
     * @return array<string, bool>
     */
    private function loadDismissedAlertIds(string $propertyFilter): array
    {
        if ($this->dismissalRepository === null) {
            return [];
        }

        try {
            return array_fill_keys($this->dismissalRepository->getDismissedAlertIds($propertyFilter), true);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Evaluates active, non-dismissed Operational Alerts on a Confirmed Reservation,
     * mirroring DashboardQueryService operational warning rules (ADR 0001, ADR 0008, ADR 0009).
     *
     * @param array<string, string> $failedClearanceMap
     * @param array<string, bool> $dismissedAlertIds
     * @return list<string>
     */
    private function evaluateReservationWarnings(
        Reservation $reservation,
        bool $isConcluded,
        string $todayDate,
        string $registryLookaheadMax,
        array $failedClearanceMap,
        array $dismissedAlertIds
    ): array {
        if (!$reservation->status->isConfirmed() || $isConcluded || $reservation->checkOut <= $todayDate) {
            return [];
        }

        /** @var list<string> $warnings */
        $warnings = [];
        $uid = $reservation->reservationUid;

        // ADR 0001: Incomplete Guest Registry on in-house or upcoming (<= 7 days) Confirmed Reservation
        if (
            !$reservation->registryCompleted
            && $reservation->checkIn <= $registryLookaheadMax
            && !isset($dismissedAlertIds[AlertType::registryAlertId($uid)])
        ) {
            $warnings[] = 'Incomplete Guest Registry — required before Access Credentials are dispatched.';
        }

        // ADR 0008: Failed Condominium Clearance Sync on active or upcoming Confirmed Reservation
        if (
            isset($failedClearanceMap[$uid])
            && !isset($dismissedAlertIds[AlertType::clearanceAlertId($uid)])
        ) {
            $err = $failedClearanceMap[$uid];
            $warnings[] = $err !== ''
                ? sprintf('Condominium Clearance Sync failed: %s', $err)
                : 'Condominium Clearance Sync failed — manual retry required.';
        }

        return $warnings;
    }

    /**
     * Evaluates active, non-dismissed Operational Warning for an un-onboarded Channel Block (ADR 0007).
     *
     * @param array<string, bool> $dismissedAlertIds
     * @return list<string>
     */
    private function evaluateChannelBlockWarnings(
        ChannelBlock $channelBlock,
        string $todayDate,
        array $dismissedAlertIds
    ): array {
        if ($channelBlock->endDate <= $todayDate) {
            return [];
        }

        if (isset($dismissedAlertIds[AlertType::channelBlockAlertId($channelBlock->uid())])) {
            return [];
        }

        $rawSource = strtolower(trim($channelBlock->source));
        $channelDisplayName = ($rawSource === '' || $rawSource === 'airbnb')
            ? 'Airbnb'
            : ucfirst($rawSource);

        return [
            sprintf(
                'Un-onboarded %s Channel Block — onboard External Reservation to initiate Guest Registry.',
                $channelDisplayName
            ),
        ];
    }

    /**
     * Builds same-day Turnover Indicators for a Property where both a Check-out Date and
     * Check-in Date fall on the same visible calendar date (including day-1 checkouts).
     *
     * @param list<CalendarDayHeader> $days
     * @param array<string, bool> $checkoutDates
     * @param array<string, bool> $checkinDates
     * @param array<string, list<string>> $checkoutGuests
     * @param array<string, list<string>> $checkinGuests
     * @return array{0: array<string, bool>, 1: list<CalendarTurnoverIndicator>}
     */
    private function buildTurnoversForProperty(
        string $propertyId,
        array $days,
        array $checkoutDates,
        array $checkinDates,
        array $checkoutGuests,
        array $checkinGuests
    ): array {
        $daysInMonth = count($days);
        if ($daysInMonth === 0) {
            return [[], []];
        }

        /** @var array<string, bool> $turnoverDates */
        $turnoverDates = [];
        /** @var list<CalendarTurnoverIndicator> $turnovers */
        $turnovers = [];

        foreach ($days as $dayIdx => $day) {
            $dateStr = $day->date;
            if (!isset($checkoutDates[$dateStr], $checkinDates[$dateStr])) {
                continue;
            }

            $turnoverDates[$dateStr] = true;
            $departing = array_values(array_unique($checkoutGuests[$dateStr] ?? []));
            $arriving = array_values(array_unique($checkinGuests[$dateStr] ?? []));
            $positionPercent = round((($dayIdx + 0.5) / $daysInMonth) * 100.0, 4);

            $turnovers[] = new CalendarTurnoverIndicator(
                propertyId: $propertyId,
                date: $dateStr,
                dayIndex: $dayIdx,
                positionPercent: $positionPercent,
                departingGuests: $departing,
                arrivingGuests: $arriving,
                popoverPayload: [
                    'type' => 'turnover',
                    'title' => 'Same-Day Turnover',
                    'property' => 'Property ' . $propertyId,
                    'date' => $dateStr,
                    'status' => 'Turnover',
                    'statusKey' => 'turnover',
                    'departingGuests' => $departing,
                    'arrivingGuests' => $arriving,
                    'subtitle' => 'Same-day Check-out and Check-in — turnaround cleaning and inspection required.',
                ]
            );
        }

        return [$turnoverDates, $turnovers];
    }

    /**
     * Computes canonical Available Night / Occupied Night summary metrics for a single Property
     * across the visible month, matching FinancialReportEngine commercial precedence rules.
     *
     * @param list<CalendarDayHeader> $days
     * @param array<string, bool> $commercialNights
     * @param array<string, bool> $deductedNights
     */
    private function buildPropertySummaryMetric(
        string $propertyId,
        string $propertyLabel,
        string $accentTheme,
        array $days,
        array $commercialNights,
        array $deductedNights,
        int $turnoversCount
    ): CalendarPropertySummaryMetric {
        $totalCalendarNights = count($days);
        $availableNights = 0;
        $occupiedNights = 0;
        $deductedCount = 0;

        foreach ($days as $day) {
            $dateStr = $day->date;
            if (isset($commercialNights[$dateStr])) {
                $availableNights++;
                $occupiedNights++;
            } elseif (isset($deductedNights[$dateStr])) {
                $deductedCount++;
            } else {
                $availableNights++;
            }
        }

        $occupancyPercent = $availableNights > 0
            ? round(($occupiedNights / $availableNights) * 100.0, 1)
            : 0.0;

        return new CalendarPropertySummaryMetric(
            propertyId: $propertyId,
            propertyLabel: $propertyLabel,
            accentTheme: $accentTheme,
            occupiedNights: $occupiedNights,
            availableNights: $availableNights,
            deductedNights: $deductedCount,
            totalCalendarNights: $totalCalendarNights,
            occupancyPercent: $occupancyPercent,
            turnoversCount: $turnoversCount
        );
    }

    /**
     * Computes signed integer calendar days from $fromDate to $toDate (YYYY-MM-DD).
     */
    private function daysBetween(string $fromDate, string $toDate): int
    {
        $utc = new DateTimeZone('UTC');
        $from = new DateTimeImmutable($fromDate . ' 00:00:00', $utc);
        $to = new DateTimeImmutable($toDate . ' 00:00:00', $utc);
        $diff = $from->diff($to);
        $days = (int) $diff->days;

        return $diff->invert === 1 ? -$days : $days;
    }
}
