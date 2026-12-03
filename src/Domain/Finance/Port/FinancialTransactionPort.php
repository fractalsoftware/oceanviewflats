<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Finance\Port;

/**
 * Hexagonal port for atomic cross-table financial ledger mutations.
 */
interface FinancialTransactionPort
{
    /**
     * Executes $operation atomically across financial repositories and audit logs.
     * Re-entrant when nested; rolls back all uncommitted mutations if $operation throws.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function transactional(callable $operation): mixed;
}
