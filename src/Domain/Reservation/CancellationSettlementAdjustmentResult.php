<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Reservation;

/**
 * Result DTO returned upon completing a Cancellation Settlement Adjustment (ADR 0011).
 */
final class CancellationSettlementAdjustmentResult
{
    public function __construct(
        public readonly Reservation $reservation,
        public readonly ?RefundReceipt $refundReceipt = null,
        public readonly float $refundDeltaCop = 0.0,
        public readonly float $newRefundedAmountCop = 0.0,
        public readonly float $newPolicyRetentionCop = 0.0,
        public readonly bool $emailSent = false,
        public readonly ?int $auditLogId = null
    ) {
    }
}
