<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Reservation;

/**
 * Immutable dry-run preview DTO for a Cancellation Settlement Adjustment (ADR 0011).
 * Serves as the single authoritative domain source of truth for eligibility, current
 * Policy Retention, verified Mercado Pago refund floor, partial-refund bounds, and
 * Guest Cancellation Notice deliverability.
 */
final class CancellationSettlementAdjustmentPreview
{
    public function __construct(
        public readonly Reservation $reservation,
        public readonly bool $eligible,
        public readonly ?string $ineligibleReason,
        public readonly bool $isSettled,
        public readonly float $totalPriceCop,
        public readonly float $currentRefundedCop,
        public readonly float $currentPolicyRetentionCop,
        public readonly bool $isMercadoPagoBacked,
        public readonly float $verifiedGatewayRefundedCop,
        public readonly bool $isZeroPrice,
        public readonly bool $isPiiRedacted,
        public readonly bool $hasExternalOrPlaceholderEmail,
        public readonly bool $emailNotificationAllowed,
        public readonly ?string $emailDisabledReason,
        public readonly bool $canPartialRefund,
        public readonly int $minPartialCop,
        public readonly int $maxPartialCop,
        public readonly bool $isFullyGatewayRefunded,
        public readonly bool $allModesBlockedByGatewayFloor
    ) {
    }
}
