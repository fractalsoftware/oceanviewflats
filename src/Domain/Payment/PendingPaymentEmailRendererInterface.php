<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Payment;

use OceanViewFlats\Domain\Quote\Quote;
use OceanViewFlats\Domain\Reservation\Reservation;

/**
 * Contract for rendering localized HTML emails containing pending payment instructions.
 */
interface PendingPaymentEmailRendererInterface
{
    /**
     * Renders localized HTML email for pending hold notifications sent to the Primary Guest.
     */
    public function renderPendingEmailHtml(
        Reservation $reservation,
        Quote $quote,
        PaymentGatewayResult $gatewayResult
    ): string;

    /**
     * Renders the English-only operational host notification subject for a Pending Reservation hold.
     */
    public function renderHostSubject(Reservation $reservation): string;

    /**
     * Renders the English-only ADR 0012 PII-masked operational host notification HTML
     * with an authenticated Admin Console deep link.
     */
    public function renderHostNotificationHtml(
        Reservation $reservation,
        Quote $quote,
        PaymentGatewayResult $gatewayResult
    ): string;
}
