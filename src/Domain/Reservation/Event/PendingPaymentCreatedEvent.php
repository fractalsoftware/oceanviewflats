<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Reservation\Event;

use OceanViewFlats\Domain\Payment\PaymentGatewayResult;
use OceanViewFlats\Domain\Quote\Quote;
use OceanViewFlats\Domain\Reservation\ActorContext;
use OceanViewFlats\Domain\Reservation\Reservation;

/**
 * Domain event emitted when an Asynchronous Settlement checkout (Cash Voucher / PSE)
 * enters Pending Reservation state awaiting out-of-band payment clearing.
 */
final class PendingPaymentCreatedEvent
{
    public function __construct(
        public readonly Reservation $reservation,
        public readonly Quote $quote,
        public readonly PaymentGatewayResult $gatewayResult,
        public readonly ActorContext $actorContext
    ) {
    }
}
