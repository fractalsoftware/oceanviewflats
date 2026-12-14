<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Reservation\Event;

use DateTimeImmutable;
use OceanViewFlats\Domain\Reservation\ActorContext;
use OceanViewFlats\Domain\Reservation\CancellationSettlementAdjustmentResult;
use OceanViewFlats\Domain\Reservation\Reservation;

/**
 * Post-commit domain event published when a Cancellation Settlement Adjustment
 * opts in to notify the Primary Guest with an updated localized Cancellation Notice (ADR 0011).
 */
final class CancellationSettlementAdjustedEvent
{
    public function __construct(
        public readonly Reservation $reservation,
        public readonly ActorContext $actorContext,
        public readonly CancellationSettlementAdjustmentResult $adjustmentResult,
        public readonly DateTimeImmutable $occurredAt = new DateTimeImmutable()
    ) {
    }
}
