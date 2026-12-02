<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Payment;

use OceanViewFlats\Domain\Reservation\GatewayRefundException;
use OceanViewFlats\Domain\Reservation\RefundReceipt;

/**
 * Unified hexagonal port contract for the external payment gateway.
 * Defines seams for charging reservations, verifying transaction settlement state,
 * and issuing pre-transaction gateway refunds (ADR 0011).
 */
interface PaymentGatewayInterface
{
    /**
     * Dispatches a payment intent to the external gateway.
     *
     * @param PaymentIntent $intent
     * @return PaymentGatewayResult
     * @throws PaymentGatewayException If gateway communication fails or responds with a critical error
     */
    public function createPayment(PaymentIntent $intent): PaymentGatewayResult;

    /**
     * Fetches authoritative payment details and refund history by external payment ID.
     *
     * @param string $paymentId
     * @return PaymentDetails
     * @throws PaymentGatewayException If the query fails or payment is not found
     */
    public function getPayment(string $paymentId): PaymentDetails;

    /**
     * Dispatches a monetary refund to the external payment gateway.
     * MUST be executed before opening local database transactions (ADR 0011).
     *
     * @param string $paymentId Gateway payment ID
     * @param float $amountCop Refund amount in Settlement Currency (COP); <= 0 issues full refund
     * @param string $idempotencyKey Deterministic idempotency key preventing duplicate refunds
     * @return RefundReceipt
     * @throws GatewayRefundException If the payment gateway rejects or fails to execute the refund
     */
    public function issueRefund(string $paymentId, float $amountCop, string $idempotencyKey): RefundReceipt;
}
