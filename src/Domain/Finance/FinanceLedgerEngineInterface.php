<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Finance;

use DateTimeImmutable;
use OceanViewFlats\Domain\Reservation\ActorContext;

/**
 * Authoritative write-side finance ledger seam owning Operational Expense CRUD,
 * ADR 0013 bidirectional FONTUR Parafiscal Settlement synchronization, validation,
 * atomic transaction demarcation, and Audit Log recording.
 */
interface FinanceLedgerEngineInterface
{
    public function findExpense(int|string $idOrUid): ?OperationalExpense;

    /**
     * Resolves the commercial Property ('1606' or '1707') associated with a Reservation UID,
     * returning null when the Reservation does not exist.
     */
    public function resolveReservationPropertyId(string $reservationUid): ?string;

    public function createExpense(
        ExpenseInput $input,
        ActorContext $actor,
        string $actorName = 'Admin'
    ): ExpenseMutationResult;

    public function updateExpense(
        int|string $idOrUid,
        ExpenseInput $input,
        ActorContext $actor,
        string $actorName = 'Admin',
        ?DateTimeImmutable $now = null
    ): ExpenseMutationResult;

    public function deleteExpense(
        int|string $idOrUid,
        ActorContext $actor
    ): ExpenseMutationResult;

    public function settleParafiscal(
        ParafiscalSettlementInput $input,
        ActorContext $actor,
        string $actorName = 'Admin',
        ?DateTimeImmutable $now = null
    ): ParafiscalMutationResult;

    public function revertParafiscal(
        string $periodKey,
        string $propertyId,
        ActorContext $actor
    ): ParafiscalMutationResult;
}
