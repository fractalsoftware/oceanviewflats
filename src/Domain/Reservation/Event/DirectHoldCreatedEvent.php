<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Reservation\Event;

use OceanViewFlats\Domain\Quote\Quote;
use OceanViewFlats\Domain\Reservation\ActorContext;
use OceanViewFlats\Domain\Reservation\Reservation;

/**
 * Domain event emitted when a temporary Direct Reservation Pending Reservation hold is placed.
 */
final class DirectHoldCreatedEvent
{
    public function __construct(
        public readonly Reservation $reservation,
        public readonly Quote $quote,
        public readonly ActorContext $actorContext,
        public readonly bool $sendHoldEmail = true
    ) {
    }
}
