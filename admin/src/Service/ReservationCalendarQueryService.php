<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Service;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Admin\Service\Calendar\CalendarDayHeader;
use OceanViewFlats\Admin\Service\Calendar\CalendarLane;
use OceanViewFlats\Admin\Service\Calendar\CalendarPropertyTimeline;
use OceanViewFlats\Admin\Service\Calendar\CalendarTimelineBar;
use OceanViewFlats\Admin\Service\Calendar\ReservationCalendarViewData;
use OceanViewFlats\Domain\Privacy\PiiRedactionServiceInterface;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Reservation\ReservationRepositoryInterface;

/**
 * Read-side query and layout service for the Admin Console monthly Reservation Calendar.
 *
 * Aggregates Reservations overlapping the visible calendar month (inclusively on departure
 * so stays checking out on the 1st of the month render a morning departure stub), excludes
 * Cancelled Reservations and expired Pending Reservations (ADR 0003), handles Concluded
 * Reservations and Law 1581 PII Redaction (ADR 0009, ADR 0012), and packs bars into
 * non-overlapping half-open Night sub-lanes per Property.
 */
final class ReservationCalendarQueryService
{
    public const BOGOTA_TIMEZONE = 'America/Bogota';

    /** @var list<string> */
    private const MANAGED_PROPERTIES = ['1606', '1707'];

    public function __construct(
        private readonly ReservationRepositoryInterface $reservationRepository,
        private readonly int $standardHoldMinutes = Reservation::DEFAULT_STANDARD_HOLD_MINUTES,
        private readonly int $voucherHoldHours = Reservation::DEFAULT_VOUCHER_HOLD_HOURS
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
        // Reserved for privileged contextual layers (e.g., Parafiscal Period milestones).
        $_ = $isPrivileged;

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

        // 1. Build daily column headers
        $days = [];
        for ($dayIdx = 0; $dayIdx < $daysInMonth; $dayIdx++) {
            $dayDt = $monthStartDt->modify('+' . $dayIdx . ' days');
            $dateStr = $dayDt->format('Y-m-d');
            $isoWeekday = (int) $dayDt->format('N');

            $days[] = new CalendarDayHeader(
                date: $dateStr,
                dayNumber: $dayIdx + 1,
                weekdayShort: $dayDt->format('D'),
                isWeekend: $isoWeekday >= 6,
                isToday: $dateStr === $todayDate,
                isPast: $dateStr < $todayDate
            );
        }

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
        /** @var array<string, array<string, bool>> $checkoutDatesByProperty */
        $checkoutDatesByProperty = [];
        /** @var array<string, array<string, bool>> $checkinDatesByProperty */
        $checkinDatesByProperty = [];

        foreach ($targetProperties as $pid) {
            $barsByProperty[$pid] = [];
            $occupiedNightsByProperty[$pid] = [];
            $checkoutDatesByProperty[$pid] = [];
            $checkinDatesByProperty[$pid] = [];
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

            $bar = $this->buildReservationBar(
                reservation: $reservation,
                monthStart: $monthStart,
                monthEnd: $monthEnd,
                daysInMonth: $daysInMonth,
                referenceNow: $referenceNow
            );
            if ($bar === null) {
                continue;
            }

            $barsByProperty[$pid][] = $bar;

            // Record Check-in Date, Check-out Date, and occupied Nights within visible month
            if ($reservation->checkIn >= $monthStart && $reservation->checkIn <= $monthEnd) {
                $checkinDatesByProperty[$pid][$reservation->checkIn] = true;
            }
            if ($reservation->checkOut >= $monthStart && $reservation->checkOut <= $monthEnd) {
                $checkoutDatesByProperty[$pid][$reservation->checkOut] = true;
            }

            $nightStart = $reservation->checkIn > $monthStart ? $reservation->checkIn : $monthStart;
            $nightEndExclusive = $reservation->checkOut < $nextMonthStart ? $reservation->checkOut : $nextMonthStart;
            if ($nightStart < $nightEndExclusive) {
                $cursor = new DateTimeImmutable($nightStart . ' 00:00:00', $bogotaTz);
                $limit = new DateTimeImmutable($nightEndExclusive . ' 00:00:00', $bogotaTz);
                while ($cursor < $limit) {
                    $occupiedNightsByProperty[$pid][$cursor->format('Y-m-d')] = true;
                    $cursor = $cursor->modify('+1 day');
                }
            }
        }

        // 3. Pack bars into non-overlapping sub-lanes per Property
        $propertyTimelines = [];
        foreach ($targetProperties as $pid) {
            $lanes = $this->packIntoLanes($barsByProperty[$pid]);
            $propertyTimelines[] = new CalendarPropertyTimeline(
                propertyId: $pid,
                propertyLabel: 'Property ' . $pid,
                accentTheme: $pid === '1606' ? 'sky' : 'purple',
                lanes: $lanes,
                occupiedNightsByDate: $occupiedNightsByProperty[$pid],
                checkoutDates: $checkoutDatesByProperty[$pid],
                checkinDates: $checkinDatesByProperty[$pid]
            );
        }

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
            availableYears: $availableYears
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

    private function buildReservationBar(
        Reservation $reservation,
        string $monthStart,
        string $monthEnd,
        int $daysInMonth,
        DateTimeImmutable $referenceNow
    ): ?CalendarTimelineBar {
        $startOffset = $this->daysBetween($monthStart, $reservation->checkIn);
        $endOffset = $this->daysBetween($monthStart, $reservation->checkOut);

        $continuesFromPreviousMonth = ($reservation->checkIn < $monthStart);
        $continuesIntoNextMonth = ($reservation->checkOut > $monthEnd);
        $isCheckoutStubOnly = ($reservation->checkOut === $monthStart);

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

        $nights = max(1, $this->daysBetween($reservation->checkIn, $reservation->checkOut));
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

        $popoverPayload = [
            'type' => CalendarTimelineBar::TYPE_RESERVATION,
            'uid' => $reservation->reservationUid,
            'title' => $label,
            'property' => 'Property ' . $reservation->propertyId,
            'checkIn' => $reservation->checkIn,
            'checkOut' => $reservation->checkOut,
            'nights' => $nights,
            'sourceLabel' => $sourceLabel,
            'sourceGroup' => $sourceGroup,
            'status' => $statusDisplay,
            'statusKey' => $statusKey,
            'totalCop' => number_format($reservation->totalPrice, 0, '.', ','),
            'registryCompleted' => $reservation->registryCompleted,
            'isPiiRedacted' => $isPiiRedacted,
            'isCheckoutStubOnly' => $isCheckoutStubOnly,
            'continuesFromPreviousMonth' => $continuesFromPreviousMonth,
            'continuesIntoNextMonth' => $continuesIntoNextMonth,
        ];

        return new CalendarTimelineBar(
            id: $reservation->reservationUid,
            entityType: CalendarTimelineBar::TYPE_RESERVATION,
            propertyId: $reservation->propertyId,
            startDate: $reservation->checkIn,
            endDate: $reservation->checkOut,
            nights: $nights,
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
            leftPercent: $leftPercent,
            widthPercent: $widthPercent,
            visibleStartDayIndex: $visibleStartDayIndex,
            visibleEndDayIndex: $visibleEndDayIndex,
            continuesFromPreviousMonth: $continuesFromPreviousMonth,
            continuesIntoNextMonth: $continuesIntoNextMonth,
            isCheckoutStubOnly: $isCheckoutStubOnly,
            detailUrl: '/reservations/' . urlencode($reservation->reservationUid),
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

        usort($bars, static function (CalendarTimelineBar $a, CalendarTimelineBar $b): int {
            $startCmp = strcmp($a->startDate, $b->startDate);
            if ($startCmp !== 0) {
                return $startCmp;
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
