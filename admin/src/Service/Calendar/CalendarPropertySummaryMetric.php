<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Service\Calendar;

/**
 * Immutable DTO summarizing canonical visible-month occupancy metrics for a single Property
 * in the Reservation Calendar Month Summary Strip.
 *
 * Honors canonical Available Night / Occupied Night semantics:
 * - Occupied Nights count commercial Confirmed and Concluded Reservations only.
 * - Maintenance Blocks and non-commercial Owner Stays are deducted from Available Nights
 *   (with commercial stay precedence when overlapping).
 */
final class CalendarPropertySummaryMetric
{
    public function __construct(
        public readonly string $propertyId,
        public readonly string $propertyLabel,
        public readonly string $accentTheme,
        public readonly int $occupiedNights,
        public readonly int $availableNights,
        public readonly int $deductedNights,
        public readonly int $totalCalendarNights,
        public readonly float $occupancyPercent,
        public readonly int $turnoversCount
    ) {
    }

    public function getBadgeCssClasses(): string
    {
        return $this->accentTheme === 'sky'
            ? 'bg-sky-50 text-sky-900 border-sky-200'
            : 'bg-purple-50 text-purple-900 border-purple-200';
    }

    public function getDotCssClasses(): string
    {
        return $this->accentTheme === 'sky'
            ? 'bg-sky-500'
            : 'bg-purple-500';
    }
}
