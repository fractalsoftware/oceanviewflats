<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Service\Calendar;

/**
 * Immutable DTO representing a single calendar day column header on the Reservation Calendar.
 */
final class CalendarDayHeader
{
    /**
     * @param list<CalendarParafiscalMilestone> $parafiscalMilestones
     */
    public function __construct(
        public readonly string $date,
        public readonly int $dayNumber,
        public readonly string $weekdayShort,
        public readonly bool $isWeekend,
        public readonly bool $isToday,
        public readonly bool $isPast,
        public readonly bool $isHoliday = false,
        public readonly ?string $holidayName = null,
        public readonly array $parafiscalMilestones = []
    ) {
    }

    /**
     * Builds the CSP-safe hover popover payload for a Colombian Statutory Holiday header.
     *
     * @return array<string, mixed>|null
     */
    public function getHolidayPopoverPayload(): ?array
    {
        if (!$this->isHoliday || $this->holidayName === null) {
            return null;
        }

        return [
            'type' => 'holiday',
            'title' => $this->holidayName,
            'status' => 'Colombian Statutory Holiday',
            'statusKey' => 'holiday',
            'date' => $this->date,
            'subtitle' => 'Law 51 of 1983 (Ley Emiliani) — Peak-demand date',
        ];
    }
}
