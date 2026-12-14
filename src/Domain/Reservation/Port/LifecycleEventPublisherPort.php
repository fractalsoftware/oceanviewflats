<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Reservation\Port;

use OceanViewFlats\Domain\Reservation\Event\CancellationSettlementAdjustedEvent;
use OceanViewFlats\Domain\Reservation\Event\DirectHoldCreatedEvent;
use OceanViewFlats\Domain\Reservation\Event\PendingPaymentCreatedEvent;
use OceanViewFlats\Domain\Reservation\Event\ReservationCancelledEvent;
use OceanViewFlats\Domain\Reservation\Event\ReservationConfirmedEvent;

/**
 * Hexagonal port for publishing reservation lifecycle domain events.
 */
interface LifecycleEventPublisherPort
{
    /**
     * Publishes a reservation confirmed domain event.
     */
    public function publishConfirmed(ReservationConfirmedEvent $event): void;

    /**
     * Publishes a reservation cancelled domain event.
     */
    public function publishCancelled(ReservationCancelledEvent $event): void;

    /**
     * Publishes a post-commit cancellation settlement adjustment event
     * for optional localized guest Cancellation Notice dispatch.
     */
    public function publishCancellationSettlementAdjusted(CancellationSettlementAdjustedEvent $event): void;

    /**
     * Publishes a direct hold created domain event (step 1 checkout hold receipt).
     */
    public function publishHoldCreated(DirectHoldCreatedEvent $event): void;

    /**
     * Publishes a pending payment created domain event (Cash Voucher / PSE instructions).
     */
    public function publishPendingPayment(PendingPaymentCreatedEvent $event): void;
}
