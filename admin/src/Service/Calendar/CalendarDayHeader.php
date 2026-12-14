<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Service\Calendar;

/**
 * Immutable DTO representing a single calendar day column header on the Reservation Calendar.
 */
final class CalendarDayHeader
{
    public function __construct(
        public readonly string $date,
        public readonly int $dayNumber,
        public readonly string $weekdayShort,
        public readonly bool $isWeekend,
        public readonly bool $isToday,
        public readonly bool $isPast,
        public readonly bool $isHoliday = false,
        public readonly ?string $holidayName = null
    ) {
    }
}
