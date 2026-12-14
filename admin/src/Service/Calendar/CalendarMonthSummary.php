<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Service\Calendar;

/**
 * Immutable DTO for the Reservation Calendar Month Summary Strip scoped to the visible
 * month and active Property Filter.
 */
final class CalendarMonthSummary
{
    /**
     * @param list<CalendarPropertySummaryMetric> $propertyMetrics
     */
    public function __construct(
        public readonly array $propertyMetrics,
        public readonly int $totalOccupiedNights,
        public readonly int $totalAvailableNights,
        public readonly int $totalDeductedNights,
        public readonly float $portfolioOccupancyPercent,
        public readonly int $totalTurnovers,
        public readonly int $activeWarningsCount,
        public readonly int $reservationWarningsCount,
        public readonly int $channelBlockWarningsCount,
        public readonly int $unonboardedChannelBlocksCount
    ) {
    }
}
