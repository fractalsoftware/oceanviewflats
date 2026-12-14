<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Reservation;

use OceanViewFlats\Domain\Payment\BookingPaymentRequest;
use OceanViewFlats\Domain\Payment\BookingPaymentResult;
use OceanViewFlats\Domain\Payment\WebhookSettlementResult;

/**
 * Authoritative Reservation Lifecycle Engine domain contract.
 * Encapsulates all lifecycle state invariants, calendar availability,
 * quote computation, direct checkout settlement, webhook reconciliation,
 * channel block absorption, and refund orchestration (ADR 0011).
 */
interface ReservationLifecycleEngineInterface
{
    /**
     * Places a temporary concurrency-safe hold for direct web checkout.
     *
     * @throws ReservationConflictException If requested dates are blocked or held.
     * @throws ReservationValidationException If dates or minimum stay requirements fail.
     */
    public function holdDirect(DirectHoldRequest $request): DirectHoldResult;

    /**
     * Inception seam: confirms direct checkout or records manual/external reservations.
     * Enforces calendar availability, seasonal minimum stay, channel block absorption,
     * authoritative Quote calculation (COP), and access credential allocation.
     *
     * @throws ReservationConflictException If requested dates conflict.
     * @throws ReservationValidationException If draft validation or minimum stay fails.
     * @throws InvalidReservationStateException If state transition is invalid.
     */
    public function confirmOrRecord(ReservationDraft $draft): ReservationResult;

    /**
     * Orchestrates Direct Reservation payment checkout (Instant Settlement or Asynchronous Settlement).
     * Reuses an existing Pending Reservation when reservation_uid is supplied, enforces idempotency,
     * validates calendar availability and authoritative Quote (COP), dispatches payment to the
     * unified payment gateway port, and transitions reservation state atomically.
     */
    public function settleDirectCheckout(BookingPaymentRequest $request): BookingPaymentResult;

    /**
     * Reconciles an asynchronous payment or refund notification from Mercado Pago.
     * Enforces Resurrection Defense, idempotency, settlement currency/amount integrity,
     * and full/partial refund ledger synchronization without raw SQL outside ports.
     */
    public function reconcileWebhookPayment(
        string $paymentId,
        ?ActorContext $actor = null
    ): WebhookSettlementResult;

    /**
     * Side-effect-free dry-run calculating refundable balance, elapsed days, and
     * suggested policy retention for administrative cancellation interfaces.
     *
     * @throws InvalidReservationStateException If reservation is already cancelled or concluded.
     * @throws \InvalidArgumentException If reservation does not exist.
     */
    public function previewCancellation(string $reservationUid): CancellationPreview;

    /**
     * Voids an active reservation, coordinates pre-transaction gateway refunds,
     * updates database state, records audit log, and delivers cancellation notices.
     *
     * @throws InvalidReservationStateException If reservation is already cancelled or concluded.
     * @throws ExcessiveRefundException If refund exceeds refundable balance.
     * @throws GatewayRefundException If external payment refund gateway rejects or fails.
     * @throws \InvalidArgumentException If reservation does not exist.
     */
    public function cancel(string $reservationUid, CancellationRequest $request): CancellationResult;

    /**
     * Side-effect-free dry-run evaluating Cancellation Settlement Adjustment eligibility,
     * current Policy Retention, verified Mercado Pago refund floor, valid partial-refund bounds,
     * and Cancellation Notice deliverability (ADR 0011).
     *
     * @throws ReservationNotFoundException If reservation does not exist.
     */
    public function previewCancellationSettlementAdjustment(
        string $reservationUid
    ): CancellationSettlementAdjustmentPreview;

    /**
     * Reconciles the financial settlement of an existing Cancelled Reservation
     * (full/partial refund, Policy Retention, or unpaid void) without altering
     * terminal stay status, calendar dates, or Access Credentials (ADR 0011).
     *
     * @throws ReservationNotFoundException If reservation does not exist.
     * @throws InvalidReservationStateException If reservation is not an eligible commercial cancelled stay.
     * @throws ReservationValidationException If adjustment inputs, eligibility, or no-op checks fail.
     * @throws ExcessiveRefundException If requested refunded amount exceeds total Quote.
     * @throws GatewayRefundException If external payment refund gateway rejects or fails.
     */
    public function adjustCancellationSettlement(
        string $reservationUid,
        CancellationSettlementAdjustmentRequest $request
    ): CancellationSettlementAdjustmentResult;
}
