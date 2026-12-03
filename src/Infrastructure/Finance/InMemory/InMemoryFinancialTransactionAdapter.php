<?php

declare(strict_types=1);

namespace OceanViewFlats\Infrastructure\Finance\InMemory;

use OceanViewFlats\Domain\Finance\Port\FinancialTransactionPort;

/**
 * Lightweight in-memory pass-through adapter for FinancialTransactionPort.
 */
final class InMemoryFinancialTransactionAdapter implements FinancialTransactionPort
{
    public function transactional(callable $operation): mixed
    {
        return $operation();
    }
}
