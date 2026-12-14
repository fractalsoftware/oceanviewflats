<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Service\Calendar;

/**
 * Immutable DTO representing a single non-overlapping horizontal sub-lane within a Property row.
 */
final class CalendarLane
{
    /**
     * @param list<CalendarTimelineBar> $bars
     */
    public function __construct(
        public readonly int $index,
        public readonly array $bars
    ) {
    }
}
