<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Fulfillment;

use OceanViewFlats\Domain\Quote\Quote;
use OceanViewFlats\Domain\Reservation\Reservation;

/**
 * Renders localized HTML hold-receipt notifications for initial Direct Reservation holds.
 */
interface DirectHoldEmailRendererInterface
{
    public function renderGuestSubject(Reservation $reservation): string;

    public function renderHostSubject(Reservation $reservation): string;

    public function renderHoldEmailHtml(Reservation $reservation, Quote $quote): string;
}
