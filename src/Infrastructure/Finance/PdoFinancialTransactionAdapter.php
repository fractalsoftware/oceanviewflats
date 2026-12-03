<?php

declare(strict_types=1);

namespace OceanViewFlats\Infrastructure\Finance;

use OceanViewFlats\Domain\Finance\Port\FinancialTransactionPort;
use PDO;
use Throwable;

/**
 * PDO transaction adapter ensuring atomic commits and rollbacks across
 * operational_expenses, parafiscal_settlements, and admin_audit_logs.
 */
final class PdoFinancialTransactionAdapter implements FinancialTransactionPort
{
    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    public function transactional(callable $operation): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $operation();
        }

        $this->pdo->beginTransaction();
        try {
            $result = $operation();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            try {
                $this->pdo->rollBack();
            } catch (Throwable) {
                // Ignore secondary rollback failure if implicit commit occurred
            }
            throw $e;
        }
    }
}
