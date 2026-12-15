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

    /**
     * Renders the English-only ADR 0012 PII-masked operational host notification HTML
     * with an authenticated Admin Console deep link.
     */
    public function renderHostNotificationHtml(Reservation $reservation, Quote $quote): string;
}
