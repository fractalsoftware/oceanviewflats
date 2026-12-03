<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Finance;

/**
 * Outcome returned by Operational Expense ledger mutations.
 */
final class ExpenseMutationResult
{
    /**
     * @param list<string> $errors
     * @param array<string, string> $fieldErrors
     */
    public function __construct(
        public readonly ExpenseMutationStatus $status,
        public readonly ?OperationalExpense $expense = null,
        public readonly ?ParafiscalSettlement $syncedSettlement = null,
        public readonly ?OperationalExpense $existingExpense = null,
        public readonly array $errors = [],
        public readonly array $fieldErrors = []
    ) {
    }

    /**
     * @phpstan-assert-if-true !null $this->expense
     */
    public function isSuccess(): bool
    {
        return $this->status === ExpenseMutationStatus::SAVED
            || $this->status === ExpenseMutationStatus::DELETED;
    }

    /**
     * @phpstan-assert-if-false !null $this->expense
     */
    public function isNotFound(): bool
    {
        return $this->status === ExpenseMutationStatus::NOT_FOUND;
    }

    public function hasErrors(): bool
    {
        return $this->status === ExpenseMutationStatus::VALIDATION_FAILED
            || $this->status === ExpenseMutationStatus::PERSISTENCE_FAILED;
    }
}
