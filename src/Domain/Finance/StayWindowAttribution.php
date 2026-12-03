<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Finance;

/**
 * Typed accrual attribution of a Reservation across a half-open reporting window [startDate, endDate).
 */
final class StayWindowAttribution
{
    /**
     * @param list<string> $inPeriodDates
     */
    public function __construct(
        public readonly StayWindowDisposition $disposition,
        public readonly BookingSourceGroup $channelGroup,
        public readonly int $totalNights,
        public readonly int $inPeriodNights,
        public readonly array $inPeriodDates,
        public readonly float $factor,
        public readonly float $netContract,
        public readonly float $proratedCharged,
        public readonly float $proratedRefunded,
        public readonly float $proratedNet,
        public readonly float $parafiscalEligibleBase
    ) {
    }
}
