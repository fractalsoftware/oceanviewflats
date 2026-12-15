<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Domain\Fulfillment;

use DateTimeImmutable;
use OceanViewFlats\Domain\Fulfillment\DirectHoldEmailRenderer;
use OceanViewFlats\Domain\Payment\PaymentGatewayResult;
use OceanViewFlats\Domain\Payment\PendingPaymentEmailRenderer;
use OceanViewFlats\Domain\Quote\Quote;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Reservation\ReservationStatus;
use PHPUnit\Framework\TestCase;

final class DirectHoldAndPendingPaymentHostRendererTest extends TestCase
{
    private function createReservation(string $lang = 'es'): Reservation
    {
        return new Reservation(
            reservationUid: 'ovf_hold_pii_415',
            propertyId: '1707',
            guestName: 'Camila Mendoza',
            guestEmail: 'camila.mendoza@example.co',
            guestPhone: '+57 315 888 9944',
            checkIn: '2026-12-10',
            checkOut: '2026-12-14',
            totalPrice: 2100000.0,
            status: ReservationStatus::PENDING_PAYMENT,
            paymentMethodId: 'pse',
            mercadopagoPaymentId: 'pay_pse_554433',
            paymentStatus: 'pending',
            lang: $lang,
            createdAt: new DateTimeImmutable('2026-10-01 10:00:00'),
            doorCode: '0654321#'
        );
    }

    private function createQuote(): Quote
    {
        return new Quote(
            propertyId: '1707',
            checkIn: '2026-12-10',
            checkOut: '2026-12-14',
            nights: [],
            nightsCount: 4,
            accommodationTotalCop: 2000000.0,
            cleaningFeeCop: 100000.0,
            totalCop: 2100000.0,
            minimumStayRequired: 2,
            isValid: true
        );
    }

    public function testDirectHoldHostNotificationMasksPiiIncludesAdminDeepLinkAndOmitsDoorPin(): void
    {
        $renderer = new DirectHoldEmailRenderer();
        $reservation = $this->createReservation('es');
        $quote = $this->createQuote();

        $html = $renderer->renderHostNotificationHtml($reservation, $quote);

        $this->assertStringContainsString('New Direct Reservation Hold', $html);
        $this->assertStringContainsString('OceanViewFlats 1707', $html);
        $this->assertStringContainsString('ovf_hold_pii_415', $html);
        $this->assertStringContainsString('Camila Mendoza', $html);
        $this->assertStringContainsString('$ 2.100.000 COP', $html);

        // ADR 0012 PII masking
        $this->assertStringContainsString('c****@example.co', $html);
        $this->assertStringContainsString('****9944', $html);
        $this->assertStringNotContainsString('camila.mendoza@example.co', $html);
        $this->assertStringNotContainsString('+57 315 888 9944', $html);
        $this->assertStringNotContainsString('315 888', $html);

        // Authenticated Admin Console deep link
        $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/ovf_hold_pii_415', $html);

        // Plaintext smart-lock PIN must NEVER appear in Direct Hold host notices
        $this->assertStringNotContainsString('0654321#', $html);
    }

    public function testPendingPaymentHostNotificationMasksPiiIncludesAdminDeepLinkAndOmitsDoorPin(): void
    {
        $renderer = new PendingPaymentEmailRenderer();
        $reservation = $this->createReservation('es');
        $quote = $this->createQuote();
        $gatewayResult = new PaymentGatewayResult(
            success: true,
            paymentId: 'pay_pse_554433',
            status: 'pending',
            statusDetail: 'pending_waiting_transfer',
            paymentMethodId: 'pse',
            transactionAmount: 2100000.0,
            externalResourceUrl: 'https://mercadopago.com/pse/redirect/554433',
            barcode: '9876543210',
            verificationCode: 'VRF-5544'
        );

        $subject = $renderer->renderHostSubject($reservation);
        $this->assertSame('PENDING RESERVATION HOLD: Prop 1707 (Camila Mendoza) - [ES]', $subject);

        $html = $renderer->renderHostNotificationHtml($reservation, $quote, $gatewayResult);

        $this->assertStringContainsString('Pending Reservation Hold', $html);
        $this->assertStringContainsString('OceanViewFlats 1707', $html);
        $this->assertStringContainsString('ovf_hold_pii_415', $html);
        $this->assertStringContainsString('Camila Mendoza', $html);
        $this->assertStringContainsString('pay_pse_554433', $html);
        $this->assertStringContainsString('pse', $html);
        $this->assertStringContainsString('$ 2.100.000 COP', $html);

        // ADR 0012 PII masking
        $this->assertStringContainsString('c****@example.co', $html);
        $this->assertStringContainsString('****9944', $html);
        $this->assertStringNotContainsString('camila.mendoza@example.co', $html);
        $this->assertStringNotContainsString('+57 315 888 9944', $html);
        $this->assertStringNotContainsString('315 888', $html);

        // Authenticated Admin Console deep link
        $this->assertStringContainsString('https://admin.oceanviewflats.com/reservations/ovf_hold_pii_415', $html);

        // Plaintext smart-lock PIN must NEVER appear in Pending Payment host notices
        $this->assertStringNotContainsString('0654321#', $html);
    }
}
