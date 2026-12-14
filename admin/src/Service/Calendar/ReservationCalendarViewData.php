<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Service\Calendar;

/**
 * Immutable top-level view model for the monthly Reservation Calendar on /reservations.
 */
final class ReservationCalendarViewData
{
    /**
     * @param list<CalendarDayHeader> $days
     * @param list<CalendarPropertyTimeline> $properties
     * @param list<int> $availableYears
     * @param list<CalendarParafiscalMilestone> $parafiscalMilestones Privileged-only FONTUR due-date milestones
     */
    public function __construct(
        public readonly string $month,
        public readonly int $year,
        public readonly int $monthNumber,
        public readonly string $monthLabel,
        public readonly string $monthStart,
        public readonly string $monthEnd,
        public readonly int $daysInMonth,
        public readonly string $previousMonth,
        public readonly string $nextMonth,
        public readonly string $todayDate,
        public readonly string $todayMonth,
        public readonly bool $isCurrentMonth,
        public readonly ?int $todayDayIndex,
        public readonly string $propertyFilter,
        public readonly array $days,
        public readonly array $properties,
        public readonly array $availableYears,
        public readonly array $parafiscalMilestones = [],
        public readonly ?CalendarMonthSummary $summary = null
    ) {
    }
}
