<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Finance;

/**
 * Outcome returned by FONTUR Parafiscal Settlement mutations.
 */
final class ParafiscalMutationResult
{
    /**
     * @param list<string> $errors
     * @param array<string, string> $fieldErrors
     */
    public function __construct(
        public readonly ParafiscalMutationStatus $status,
        public readonly ?ParafiscalSettlement $settlement = null,
        public readonly ?OperationalExpense $syncedExpense = null,
        public readonly ?ParafiscalPeriod $evaluatedPeriod = null,
        public readonly bool $isEdit = false,
        public readonly bool $isZeroDeclaration = false,
        public readonly array $errors = [],
        public readonly array $fieldErrors = []
    ) {
    }

    /**
     * @phpstan-assert-if-true !null $this->settlement
     */
    public function isSuccess(): bool
    {
        return $this->status === ParafiscalMutationStatus::SETTLED
            || $this->status === ParafiscalMutationStatus::REVERTED;
    }

    public function isInvalidIdentifier(): bool
    {
        return $this->status === ParafiscalMutationStatus::INVALID_IDENTIFIER;
    }

    public function isNotFound(): bool
    {
        return $this->status === ParafiscalMutationStatus::NOT_FOUND;
    }

    /**
     * @phpstan-assert-if-true !null $this->evaluatedPeriod
     */
    public function hasValidationErrors(): bool
    {
        return $this->status === ParafiscalMutationStatus::VALIDATION_FAILED;
    }
}
