<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Service\Calendar;

/**
 * Immutable DTO representing a coalesced contiguous Seasonal Rate Tier band
 * (or default baseline / unpriced-gap span) rendered in the Property rate sub-row
 * of the Reservation Calendar.
 */
final class CalendarRateBand
{
    /**
     * @param array<string, mixed> $popoverPayload
     */
    public function __construct(
        public readonly string $propertyId,
        public readonly ?int $rateTierId,
        public readonly string $seasonName,
        public readonly float $nightlyRateCop,
        public readonly int $minimumStay,
        public readonly bool $isDefaultFallback,
        public readonly string $bandStartDate,
        public readonly string $bandEndDate,
        public readonly string $tierStartDate,
        public readonly string $tierEndDate,
        public readonly int $startDayIndex,
        public readonly int $daySpan,
        public readonly float $leftPercent,
        public readonly float $widthPercent,
        public readonly string $ratesUrl,
        public readonly array $popoverPayload = []
    ) {
    }

    public function getFormattedNightlyRate(): string
    {
        return '$' . number_format($this->nightlyRateCop, 0, '.', ',');
    }

    public function getGridColumnStyle(): string
    {
        return sprintf('grid-column: %d / span %d;', $this->startDayIndex + 1, $this->daySpan);
    }

    public function getBandCssClasses(): string
    {
        if ($this->isDefaultFallback) {
            return 'bg-amber-50 hover:bg-amber-100 text-amber-900 border-r border-amber-200/90 last:border-r-0 ring-1 ring-inset ring-amber-300/60';
        }

        return 'bg-indigo-50/60 hover:bg-indigo-100/80 text-indigo-900 border-r border-indigo-200/80 last:border-r-0';
    }
}
