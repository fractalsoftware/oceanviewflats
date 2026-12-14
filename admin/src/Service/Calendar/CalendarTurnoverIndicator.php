<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Service\Calendar;

/**
 * Immutable DTO representing a same-day Turnover Indicator where a Check-out Date
 * and Check-in Date coincide on the same calendar date for a given Property.
 */
final class CalendarTurnoverIndicator
{
    /**
     * @param list<string> $departingGuests Guest labels checking out on this date (PII-redaction safe)
     * @param list<string> $arrivingGuests Guest labels checking in on this date (PII-redaction safe)
     * @param array<string, mixed> $popoverPayload Serialized CSP-safe hover popover payload
     */
    public function __construct(
        public readonly string $propertyId,
        public readonly string $date,
        public readonly int $dayIndex,
        public readonly float $positionPercent,
        public readonly array $departingGuests,
        public readonly array $arrivingGuests,
        public readonly array $popoverPayload = []
    ) {
    }

    /**
     * Returns the inline CSS positioning string anchoring this indicator directly on the
     * half-day seam between the departing bar's morning edge and arriving bar's afternoon edge.
     */
    public function getInlinePositionStyle(): string
    {
        return sprintf('left: %s%%;', number_format($this->positionPercent, 4, '.', ''));
    }
}
