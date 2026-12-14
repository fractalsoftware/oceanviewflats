<?php

declare(strict_types=1);

namespace OceanViewFlats\Infrastructure\Reservation\InMemory;

use OceanViewFlats\Domain\Reservation\Event\CancellationSettlementAdjustedEvent;
use OceanViewFlats\Domain\Reservation\Event\DirectHoldCreatedEvent;
use OceanViewFlats\Domain\Reservation\Event\PendingPaymentCreatedEvent;
use OceanViewFlats\Domain\Reservation\Event\ReservationCancelledEvent;
use OceanViewFlats\Domain\Reservation\Event\ReservationConfirmedEvent;
use OceanViewFlats\Domain\Reservation\Port\LifecycleEventPublisherPort;

/**
 * In-memory test adapter for LifecycleEventPublisherPort recording published events.
 */
class InMemoryLifecycleEventPublisherAdapter implements LifecycleEventPublisherPort
{
    /**
     * @var list<ReservationConfirmedEvent>
     */
    private array $confirmedEvents = [];

    /**
     * @var list<ReservationCancelledEvent>
     */
    private array $cancelledEvents = [];

    /**
     * @var list<CancellationSettlementAdjustedEvent>
     */
    private array $settlementAdjustedEvents = [];

    /**
     * @var list<DirectHoldCreatedEvent>
     */
    private array $holdCreatedEvents = [];

    /**
     * @var list<PendingPaymentCreatedEvent>
     */
    private array $pendingPaymentEvents = [];

    /**
     * @inheritDoc
     */
    public function publishConfirmed(ReservationConfirmedEvent $event): void
    {
        $this->confirmedEvents[] = $event;
    }

    /**
     * @inheritDoc
     */
    public function publishCancelled(ReservationCancelledEvent $event): void
    {
        $this->cancelledEvents[] = $event;
    }

    /**
     * @inheritDoc
     */
    public function publishCancellationSettlementAdjusted(CancellationSettlementAdjustedEvent $event): void
    {
        $this->settlementAdjustedEvents[] = $event;
    }

    /**
     * @inheritDoc
     */
    public function publishHoldCreated(DirectHoldCreatedEvent $event): void
    {
        $this->holdCreatedEvents[] = $event;
    }

    /**
     * @inheritDoc
     */
    public function publishPendingPayment(PendingPaymentCreatedEvent $event): void
    {
        $this->pendingPaymentEvents[] = $event;
    }

    /**
     * @return list<ReservationConfirmedEvent>
     */
    public function getConfirmedEvents(): array
    {
        return $this->confirmedEvents;
    }

    /**
     * @return list<ReservationCancelledEvent>
     */
    public function getCancelledEvents(): array
    {
        return $this->cancelledEvents;
    }

    /**
     * @return list<CancellationSettlementAdjustedEvent>
     */
    public function getSettlementAdjustedEvents(): array
    {
        return $this->settlementAdjustedEvents;
    }

    /**
     * @return list<DirectHoldCreatedEvent>
     */
    public function getHoldCreatedEvents(): array
    {
        return $this->holdCreatedEvents;
    }

    /**
     * @return list<PendingPaymentCreatedEvent>
     */
    public function getPendingPaymentEvents(): array
    {
        return $this->pendingPaymentEvents;
    }

    public function hasConfirmed(string $reservationUid): bool
    {
        foreach ($this->confirmedEvents as $event) {
            if ($event->reservation->reservationUid === $reservationUid) {
                return true;
            }
        }
        return false;
    }

    public function hasCancelled(string $reservationUid): bool
    {
        foreach ($this->cancelledEvents as $event) {
            if ($event->reservation->reservationUid === $reservationUid) {
                return true;
            }
        }
        return false;
    }

    public function hasSettlementAdjusted(string $reservationUid): bool
    {
        foreach ($this->settlementAdjustedEvents as $event) {
            if ($event->reservation->reservationUid === $reservationUid) {
                return true;
            }
        }
        return false;
    }

    public function hasHoldCreated(string $reservationUid): bool
    {
        foreach ($this->holdCreatedEvents as $event) {
            if ($event->reservation->reservationUid === $reservationUid) {
                return true;
            }
        }
        return false;
    }

    public function hasPendingPayment(string $reservationUid): bool
    {
        foreach ($this->pendingPaymentEvents as $event) {
            if ($event->reservation->reservationUid === $reservationUid) {
                return true;
            }
        }
        return false;
    }

    public function clear(): void
    {
        $this->confirmedEvents = [];
        $this->cancelledEvents = [];
        $this->settlementAdjustedEvents = [];
        $this->holdCreatedEvents = [];
        $this->pendingPaymentEvents = [];
    }
}
