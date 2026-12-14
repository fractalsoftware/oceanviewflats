<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Reservation;

/**
 * Parameter DTO encapsulating a Cancellation Settlement Adjustment request (ADR 0011).
 */
final class CancellationSettlementAdjustmentRequest
{
    public function __construct(
        public readonly CancellationSettlementMode $targetMode,
        public readonly string $reason,
        public readonly ?float $targetRefundedAmountCop = null,
        public readonly bool $dispatchGatewayRefund = false,
        public readonly ?string $idempotencyKey = null,
        public readonly ?ActorContext $actor = null,
        public readonly bool $sendCancellationEmail = false
    ) {
    }

    public static function fullRefund(
        string $reason,
        ?ActorContext $actor = null,
        bool $dispatchGatewayRefund = false,
        ?string $idempotencyKey = null,
        bool $sendCancellationEmail = false
    ): self {
        return new self(
            targetMode: CancellationSettlementMode::FULL_REFUND,
            reason: $reason,
            targetRefundedAmountCop: null,
            dispatchGatewayRefund: $dispatchGatewayRefund,
            idempotencyKey: $idempotencyKey,
            actor: $actor,
            sendCancellationEmail: $sendCancellationEmail
        );
    }

    public static function partialRefund(
        string $reason,
        float $targetRefundedAmountCop,
        ?ActorContext $actor = null,
        bool $dispatchGatewayRefund = false,
        ?string $idempotencyKey = null,
        bool $sendCancellationEmail = false
    ): self {
        return new self(
            targetMode: CancellationSettlementMode::PARTIAL_REFUND,
            reason: $reason,
            targetRefundedAmountCop: $targetRefundedAmountCop,
            dispatchGatewayRefund: $dispatchGatewayRefund,
            idempotencyKey: $idempotencyKey,
            actor: $actor,
            sendCancellationEmail: $sendCancellationEmail
        );
    }

    public static function policyRetention(
        string $reason,
        ?ActorContext $actor = null,
        bool $sendCancellationEmail = false
    ): self {
        return new self(
            targetMode: CancellationSettlementMode::POLICY_RETENTION,
            reason: $reason,
            targetRefundedAmountCop: null,
            dispatchGatewayRefund: false,
            idempotencyKey: null,
            actor: $actor,
            sendCancellationEmail: $sendCancellationEmail
        );
    }

    public static function void(
        string $reason,
        ?ActorContext $actor = null
    ): self {
        return new self(
            targetMode: CancellationSettlementMode::VOID,
            reason: $reason,
            targetRefundedAmountCop: null,
            dispatchGatewayRefund: false,
            idempotencyKey: null,
            actor: $actor,
            sendCancellationEmail: false
        );
    }

    public static function create(
        CancellationSettlementMode $targetMode,
        string $reason,
        ?float $targetRefundedAmountCop = null,
        bool $dispatchGatewayRefund = false,
        ?string $idempotencyKey = null,
        ?ActorContext $actor = null,
        bool $sendCancellationEmail = false
    ): self {
        return new self(
            targetMode: $targetMode,
            reason: $reason,
            targetRefundedAmountCop: $targetRefundedAmountCop,
            dispatchGatewayRefund: $dispatchGatewayRefund,
            idempotencyKey: $idempotencyKey,
            actor: $actor,
            sendCancellationEmail: $sendCancellationEmail
        );
    }
}
