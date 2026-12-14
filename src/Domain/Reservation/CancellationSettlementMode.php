<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Reservation;

/**
 * Target financial settlement disposition for a Cancellation Settlement Adjustment (ADR 0011).
 */
enum CancellationSettlementMode: string
{
    case FULL_REFUND = 'full_refund';
    case PARTIAL_REFUND = 'partial_refund';
    case POLICY_RETENTION = 'policy_retention';
    case VOID = 'void';

    public function isFullRefund(): bool
    {
        return $this === self::FULL_REFUND;
    }

    public function isPartialRefund(): bool
    {
        return $this === self::PARTIAL_REFUND;
    }

    public function isPolicyRetention(): bool
    {
        return $this === self::POLICY_RETENTION;
    }

    public function isVoid(): bool
    {
        return $this === self::VOID;
    }
}
