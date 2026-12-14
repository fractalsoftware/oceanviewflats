<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Service\Calendar;

/**
 * Immutable DTO representing a single Property's monthly horizontal timeline row
 * and its packed non-overlapping sub-lanes on the Reservation Calendar.
 */
final class CalendarPropertyTimeline
{
    /**
     * @param list<CalendarLane> $lanes
     * @param array<string, bool> $occupiedNightsByDate Map of YYYY-MM-DD => true for occupied Nights
     * @param array<string, bool> $checkoutDates Map of YYYY-MM-DD => true for Check-out Dates
     * @param array<string, bool> $checkinDates Map of YYYY-MM-DD => true for Check-in Dates
     * @param list<CalendarRateBand> $rateBands Coalesced Seasonal Rate Tier bands for the visible month
     * @param array<string, bool> $turnoverDates Map of YYYY-MM-DD => true for same-day Turnovers
     * @param list<CalendarTurnoverIndicator> $turnovers Ordered same-day Turnover Indicators
     */
    public function __construct(
        public readonly string $propertyId,
        public readonly string $propertyLabel,
        public readonly string $accentTheme,
        public readonly array $lanes,
        public readonly array $occupiedNightsByDate = [],
        public readonly array $checkoutDates = [],
        public readonly array $checkinDates = [],
        public readonly array $rateBands = [],
        public readonly array $turnoverDates = [],
        public readonly array $turnovers = []
    ) {
    }

    public function getBadgeCssClasses(): string
    {
        return $this->accentTheme === 'sky'
            ? 'bg-sky-50 text-sky-800 border-sky-200'
            : 'bg-purple-50 text-purple-800 border-purple-200';
    }

    public function getDotCssClasses(): string
    {
        return $this->accentTheme === 'sky'
            ? 'bg-sky-500'
            : 'bg-purple-500';
    }
}
