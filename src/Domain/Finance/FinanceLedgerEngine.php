<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Finance;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Finance\Port\FinancialTransactionPort;
use OceanViewFlats\Domain\Reservation\ActorContext;
use OceanViewFlats\Domain\Reservation\Port\AuditPort;
use OceanViewFlats\Domain\Reservation\ReservationRepositoryInterface;
use Throwable;

/**
 * Deep domain engine enforcing Operational Expense validation, stay-linkage invariants,
 * and ADR 0013 bidirectional synchronization with FONTUR Parafiscal Settlements.
 */
final class FinanceLedgerEngine implements FinanceLedgerEngineInterface
{
    public function __construct(
        private readonly OperationalExpenseRepositoryInterface $expenseRepository,
        private readonly ParafiscalSettlementRepositoryInterface $parafiscalRepository,
        private readonly ReservationRepositoryInterface $reservationRepository,
        private readonly FinancialReportEngineInterface $reportEngine,
        private readonly FinancialTransactionPort $transactionPort,
        private readonly AuditPort $auditPort
    ) {
    }

    public function findExpense(int|string $idOrUid): ?OperationalExpense
    {
        if (is_int($idOrUid)) {
            return $this->expenseRepository->findById($idOrUid);
        }

        $trimmed = trim($idOrUid);
        if ($trimmed === '') {
            return null;
        }

        if (ctype_digit($trimmed)) {
            $found = $this->expenseRepository->findById((int) $trimmed);
            if ($found !== null) {
                return $found;
            }
        }

        return $this->expenseRepository->findByUid($trimmed);
    }

    public function resolveReservationPropertyId(string $reservationUid): ?string
    {
        $trimmed = trim($reservationUid);
        if ($trimmed === '') {
            return null;
        }

        $reservation = $this->reservationRepository->findByUid($trimmed);
        if ($reservation === null || !in_array($reservation->propertyId, ['1606', '1707'], true)) {
            return null;
        }

        return $reservation->propertyId;
    }

    public function createExpense(
        ExpenseInput $input,
        ActorContext $actor,
        string $actorName = 'Admin'
    ): ExpenseMutationResult {
        $validation = $this->validateExpenseInput($input);
        if ($validation['errors'] !== []) {
            return new ExpenseMutationResult(
                status: ExpenseMutationStatus::VALIDATION_FAILED,
                errors: $validation['errors'],
                fieldErrors: $validation['fieldErrors']
            );
        }

        $expense = new OperationalExpense(
            propertyId: $input->propertyId,
            category: $input->category,
            title: $input->title,
            amount: (float) $input->amountRaw,
            expenseDate: $input->expenseDate,
            vendorName: $input->vendorName,
            referenceCode: $input->referenceCode,
            reservationUid: $input->reservationUid,
            notes: $input->notes,
            createdBy: $actor->adminUserId,
            createdByName: self::normalizeActorName($actorName)
        );

        try {
            $saved = $this->transactionPort->transactional(function () use ($expense, $actor): OperationalExpense {
                $persisted = $this->expenseRepository->save($expense);

                $this->auditPort->record(
                    action: 'operational_expense_created',
                    entityType: 'operational_expense',
                    entityId: $persisted->expenseUid,
                    payloadBefore: null,
                    payloadAfter: $persisted->toArray(),
                    actor: $actor
                );

                return $persisted;
            });
        } catch (Throwable $e) {
            error_log('[FinanceLedgerEngine::createExpense] ' . $e->getMessage());
            return new ExpenseMutationResult(
                status: ExpenseMutationStatus::PERSISTENCE_FAILED,
                errors: [self::resolvePersistenceErrorMessage($e)]
            );
        }

        return new ExpenseMutationResult(
            status: ExpenseMutationStatus::SAVED,
            expense: $saved
        );
    }

    public function updateExpense(
        int|string $idOrUid,
        ExpenseInput $input,
        ActorContext $actor,
        string $actorName = 'Admin',
        ?DateTimeImmutable $now = null
    ): ExpenseMutationResult {
        $existing = $this->findExpense($idOrUid);
        if ($existing === null) {
            return new ExpenseMutationResult(status: ExpenseMutationStatus::NOT_FOUND);
        }

        $linkedSettlement = $existing->id !== null
            ? $this->parafiscalRepository->findByOperationalExpenseId($existing->id)
            : null;

        $validation = $this->validateExpenseInput($input, $linkedSettlement);
        if ($validation['errors'] !== []) {
            return new ExpenseMutationResult(
                status: ExpenseMutationStatus::VALIDATION_FAILED,
                existingExpense: $existing,
                errors: $validation['errors'],
                fieldErrors: $validation['fieldErrors']
            );
        }

        $beforePayload = $existing->toArray();
        $updated = new OperationalExpense(
            propertyId: $linkedSettlement !== null ? $linkedSettlement->propertyId : $input->propertyId,
            category: $linkedSettlement !== null ? ExpenseCategory::TAXES_INSURANCE : $input->category,
            title: $input->title,
            amount: (float) $input->amountRaw,
            expenseDate: $input->expenseDate,
            expenseUid: $existing->expenseUid,
            id: $existing->id,
            vendorName: $input->vendorName,
            referenceCode: $input->referenceCode,
            reservationUid: $input->reservationUid,
            notes: $input->notes,
            createdBy: $existing->createdBy,
            createdByName: $existing->createdByName,
            createdAt: $existing->createdAt
        );
        $resolvedActorName = self::normalizeActorName($actorName);

        try {
            $outcome = $this->transactionPort->transactional(function () use (
                $updated,
                $beforePayload,
                $linkedSettlement,
                $actor,
                $resolvedActorName,
                $now
            ): array {
                $savedExpense = $this->expenseRepository->save($updated);

                $this->auditPort->record(
                    action: 'operational_expense_updated',
                    entityType: 'operational_expense',
                    entityId: $savedExpense->expenseUid,
                    payloadBefore: $beforePayload,
                    payloadAfter: $savedExpense->toArray(),
                    actor: $actor
                );

                $savedSettlement = null;
                if ($linkedSettlement !== null) {
                    $beforeSettlementPayload = $linkedSettlement->toArray();
                    $syncedSettlement = new ParafiscalSettlement(
                        propertyId: $linkedSettlement->propertyId,
                        periodKey: $linkedSettlement->periodKey,
                        periodStart: $linkedSettlement->periodStart,
                        periodEnd: $linkedSettlement->periodEnd,
                        dueDate: $linkedSettlement->dueDate,
                        rntNumber: $linkedSettlement->rntNumber,
                        status: $linkedSettlement->status,
                        settledTaxableBase: $linkedSettlement->settledTaxableBase,
                        settledCalculatedAmount: $linkedSettlement->settledCalculatedAmount,
                        settledAmount: round($savedExpense->amount, 0),
                        paymentDate: $savedExpense->expenseDate,
                        referenceCode: $savedExpense->referenceCode,
                        notes: $savedExpense->notes,
                        operationalExpenseId: $savedExpense->id,
                        settledBy: $linkedSettlement->settledBy ?? $actor->adminUserId,
                        settledByName: $linkedSettlement->settledByName ?? $resolvedActorName,
                        settledAt: $linkedSettlement->settledAt ?? self::clockInBogota($now),
                        settlementUid: $linkedSettlement->settlementUid,
                        id: $linkedSettlement->id,
                        createdAt: $linkedSettlement->createdAt
                    );
                    $savedSettlement = $this->parafiscalRepository->save($syncedSettlement);

                    $this->auditPort->record(
                        action: 'parafiscal_updated',
                        entityType: 'parafiscal_settlement',
                        entityId: $savedSettlement->settlementUid,
                        payloadBefore: $beforeSettlementPayload,
                        payloadAfter: $savedSettlement->toArray(),
                        actor: $actor
                    );
                }

                return [
                    'expense' => $savedExpense,
                    'settlement' => $savedSettlement,
                ];
            });
        } catch (Throwable $e) {
            error_log('[FinanceLedgerEngine::updateExpense] ' . $e->getMessage());
            return new ExpenseMutationResult(
                status: ExpenseMutationStatus::PERSISTENCE_FAILED,
                existingExpense: $existing,
                errors: [self::resolvePersistenceErrorMessage($e)]
            );
        }

        return new ExpenseMutationResult(
            status: ExpenseMutationStatus::SAVED,
            expense: $outcome['expense'],
            syncedSettlement: $outcome['settlement']
        );
    }

    public function deleteExpense(
        int|string $idOrUid,
        ActorContext $actor
    ): ExpenseMutationResult {
        $existing = $this->findExpense($idOrUid);
        if ($existing === null || $existing->id === null) {
            return new ExpenseMutationResult(status: ExpenseMutationStatus::NOT_FOUND);
        }

        // Capture linked ParafiscalSettlement prior to deleting OperationalExpense (fk_pfs_expense ON DELETE SET NULL)
        $linkedSettlement = $this->parafiscalRepository->findByOperationalExpenseId($existing->id);
        $beforePayload = $existing->toArray();
        $existingId = $existing->id;

        $revertedSettlement = $this->transactionPort->transactional(function () use (
            $existing,
            $existingId,
            $beforePayload,
            $linkedSettlement,
            $actor
        ): ?ParafiscalSettlement {
            $this->expenseRepository->delete($existingId);

            $this->auditPort->record(
                action: 'operational_expense_deleted',
                entityType: 'operational_expense',
                entityId: $existing->expenseUid,
                payloadBefore: $beforePayload,
                payloadAfter: null,
                actor: $actor
            );

            if ($linkedSettlement !== null) {
                return $this->revertSettlementAndRecordAudit($linkedSettlement, $actor);
            }

            return null;
        });

        return new ExpenseMutationResult(
            status: ExpenseMutationStatus::DELETED,
            expense: $existing,
            syncedSettlement: $revertedSettlement
        );
    }

    public function settleParafiscal(
        ParafiscalSettlementInput $input,
        ActorContext $actor,
        string $actorName = 'Admin',
        ?DateTimeImmutable $now = null
    ): ParafiscalMutationResult {
        $target = ParafiscalTarget::tryParse($input->periodKey, $input->propertyId);
        if ($target === null) {
            return new ParafiscalMutationResult(status: ParafiscalMutationStatus::INVALID_IDENTIFIER);
        }

        $parafiscalPeriod = $this->reportEngine->evaluateSingleParafiscalPeriod(
            $target->periodKey,
            $target->propertyId,
            $now
        );
        $existingSettlement = $parafiscalPeriod->settlement;
        $isEdit = $existingSettlement !== null && $existingSettlement->isSettled();

        $validation = ParafiscalSettlement::validateFields(
            settledAmount: $input->settledAmountRaw,
            paymentDate: $input->paymentDate,
            referenceCode: $input->referenceCode
        );
        if ($validation['errors'] !== []) {
            return new ParafiscalMutationResult(
                status: ParafiscalMutationStatus::VALIDATION_FAILED,
                evaluatedPeriod: $parafiscalPeriod,
                isEdit: $isEdit,
                errors: $validation['errors'],
                fieldErrors: $validation['fieldErrors']
            );
        }

        $settledAmount = round((float) $input->settledAmountRaw, 0);
        $paymentDate = trim($input->paymentDate);
        $referenceCode = trim($input->referenceCode);
        $notes = trim($input->notes);
        $rntNumber = $parafiscalPeriod->rntNumber;
        $resolvedActorName = self::normalizeActorName($actorName);

        $linkedExpenseId = $existingSettlement?->operationalExpenseId;
        $existingLinkedExpense = $linkedExpenseId !== null
            ? $this->expenseRepository->findById($linkedExpenseId)
            : null;

        $outcome = $this->transactionPort->transactional(function () use (
            $settledAmount,
            $existingLinkedExpense,
            $target,
            $paymentDate,
            $referenceCode,
            $notes,
            $actor,
            $resolvedActorName,
            $existingSettlement,
            $parafiscalPeriod,
            $rntNumber,
            $isEdit,
            $now
        ): array {
            $syncedExpense = null;
            $resolvedExpenseId = $existingSettlement?->operationalExpenseId;

            if ($settledAmount >= 1.0) {
                $beforeExpensePayload = $existingLinkedExpense?->toArray();
                $candidateExpense = self::buildFonturOperationalExpense(
                    target: $target,
                    rntNumber: $rntNumber,
                    settledAmount: $settledAmount,
                    paymentDate: $paymentDate,
                    referenceCode: $referenceCode,
                    notes: $notes,
                    actorUserId: $actor->adminUserId,
                    actorName: $resolvedActorName,
                    existing: $existingLinkedExpense
                );
                $syncedExpense = $this->expenseRepository->save($candidateExpense);
                $resolvedExpenseId = $syncedExpense->id;

                $this->auditPort->record(
                    action: $existingLinkedExpense !== null ? 'operational_expense_updated' : 'operational_expense_created',
                    entityType: 'operational_expense',
                    entityId: $syncedExpense->expenseUid,
                    payloadBefore: $beforeExpensePayload,
                    payloadAfter: $syncedExpense->toArray(),
                    actor: $actor
                );
            } else {
                // $0 COP declaración en cero: delete any previously linked OperationalExpense
                if ($existingLinkedExpense !== null && $existingLinkedExpense->id !== null) {
                    $beforeExpensePayload = $existingLinkedExpense->toArray();
                    $this->expenseRepository->delete($existingLinkedExpense->id);

                    $this->auditPort->record(
                        action: 'operational_expense_deleted',
                        entityType: 'operational_expense',
                        entityId: $existingLinkedExpense->expenseUid,
                        payloadBefore: $beforeExpensePayload,
                        payloadAfter: null,
                        actor: $actor
                    );
                }
                $resolvedExpenseId = null;
            }

            $snapshotTaxableBase = ($existingSettlement !== null && $existingSettlement->isSettled() && $existingSettlement->settledTaxableBase !== null)
                ? $existingSettlement->settledTaxableBase
                : $parafiscalPeriod->taxableBase;

            $snapshotCalculatedAmount = ($existingSettlement !== null && $existingSettlement->isSettled() && $existingSettlement->settledCalculatedAmount !== null)
                ? $existingSettlement->settledCalculatedAmount
                : $parafiscalPeriod->calculatedContribution;

            $settledAt = self::clockInBogota($now);
            $beforeSettlementPayload = $existingSettlement?->toArray();

            $settlementEntity = new ParafiscalSettlement(
                propertyId: $target->propertyId,
                periodKey: $target->periodKey,
                periodStart: $parafiscalPeriod->periodStart,
                periodEnd: $parafiscalPeriod->periodEnd,
                dueDate: $parafiscalPeriod->dueDate,
                rntNumber: $rntNumber,
                status: ParafiscalSettlement::STATUS_SETTLED,
                settledTaxableBase: $snapshotTaxableBase,
                settledCalculatedAmount: $snapshotCalculatedAmount,
                settledAmount: $settledAmount,
                paymentDate: $paymentDate,
                referenceCode: $referenceCode !== '' ? $referenceCode : null,
                notes: $notes !== '' ? $notes : null,
                operationalExpenseId: $resolvedExpenseId,
                settledBy: $actor->adminUserId,
                settledByName: $resolvedActorName,
                settledAt: $settledAt,
                settlementUid: $existingSettlement?->settlementUid,
                id: $existingSettlement?->id,
                createdAt: $existingSettlement?->createdAt
            );

            $savedSettlement = $this->parafiscalRepository->save($settlementEntity);

            $this->auditPort->record(
                action: $isEdit ? 'parafiscal_updated' : 'parafiscal_settled',
                entityType: 'parafiscal_settlement',
                entityId: $savedSettlement->settlementUid,
                payloadBefore: $beforeSettlementPayload,
                payloadAfter: $savedSettlement->toArray(),
                actor: $actor
            );

            return [
                'settlement' => $savedSettlement,
                'expense' => $syncedExpense,
            ];
        });

        return new ParafiscalMutationResult(
            status: ParafiscalMutationStatus::SETTLED,
            settlement: $outcome['settlement'],
            syncedExpense: $outcome['expense'],
            evaluatedPeriod: $parafiscalPeriod,
            isEdit: $isEdit,
            isZeroDeclaration: $settledAmount < 1.0
        );
    }

    public function revertParafiscal(
        string $periodKey,
        string $propertyId,
        ActorContext $actor
    ): ParafiscalMutationResult {
        $target = ParafiscalTarget::tryParse($periodKey, $propertyId);
        if ($target === null) {
            return new ParafiscalMutationResult(status: ParafiscalMutationStatus::INVALID_IDENTIFIER);
        }

        $existingSettlement = $this->parafiscalRepository->findByPropertyAndPeriod(
            $target->propertyId,
            $target->periodKey
        );
        if ($existingSettlement === null) {
            return new ParafiscalMutationResult(status: ParafiscalMutationStatus::NOT_FOUND);
        }

        $linkedExpense = $existingSettlement->operationalExpenseId !== null
            ? $this->expenseRepository->findById($existingSettlement->operationalExpenseId)
            : null;

        $reverted = $this->transactionPort->transactional(function () use (
            $existingSettlement,
            $linkedExpense,
            $actor
        ): ParafiscalSettlement {
            if ($linkedExpense !== null && $linkedExpense->id !== null) {
                $beforeExpensePayload = $linkedExpense->toArray();
                $this->expenseRepository->delete($linkedExpense->id);

                $this->auditPort->record(
                    action: 'operational_expense_deleted',
                    entityType: 'operational_expense',
                    entityId: $linkedExpense->expenseUid,
                    payloadBefore: $beforeExpensePayload,
                    payloadAfter: null,
                    actor: $actor
                );
            }

            return $this->revertSettlementAndRecordAudit($existingSettlement, $actor);
        });

        return new ParafiscalMutationResult(
            status: ParafiscalMutationStatus::REVERTED,
            settlement: $reverted
        );
    }

    /**
     * Delegates core field invariants to OperationalExpense::validateFields() and enforces
     * cross-entity Reservation UID ownership and FONTUR Parafiscal link constraints.
     *
     * @return array{errors: list<string>, fieldErrors: array<string, string>}
     */
    private function validateExpenseInput(
        ExpenseInput $input,
        ?ParafiscalSettlement $linkedSettlement = null
    ): array {
        $validation = OperationalExpense::validateFields(
            propertyId: $input->propertyId,
            category: $input->category,
            title: $input->title,
            amount: $input->amountRaw,
            expenseDate: $input->expenseDate,
            reservationUid: $input->reservationUid
        );

        $propertyId = trim($input->propertyId);
        $reservationUid = trim($input->reservationUid);
        if ($reservationUid !== '' && $propertyId !== 'shared') {
            $reservation = $this->reservationRepository->findByUid($reservationUid);
            if ($reservation === null) {
                $msg = sprintf('Reservation UID "%s" was not found in the ledger.', $reservationUid);
                $validation['errors'][] = $msg;
                $validation['fieldErrors']['reservation_uid'] = $msg;
            } elseif (in_array($propertyId, ['1606', '1707'], true) && $reservation->propertyId !== $propertyId) {
                $msg = sprintf(
                    'Reservation "%s" belongs to Property %s, not Property %s.',
                    $reservationUid,
                    $reservation->propertyId,
                    $propertyId
                );
                $validation['errors'][] = $msg;
                $validation['fieldErrors']['reservation_uid'] = $msg;
            }
        }

        if ($linkedSettlement !== null) {
            if ($propertyId !== $linkedSettlement->propertyId) {
                $msg = sprintf(
                    'FONTUR-linked operational expense must remain assigned to Property %s (%s).',
                    $linkedSettlement->propertyId,
                    $linkedSettlement->periodKey
                );
                $validation['errors'][] = $msg;
                $validation['fieldErrors']['property_id'] = $msg;
            }
            if (trim($input->category) !== ExpenseCategory::TAXES_INSURANCE->value) {
                $msg = sprintf(
                    'FONTUR-linked operational expense must retain the "%s" (%s) category.',
                    ExpenseCategory::TAXES_INSURANCE->label(),
                    ExpenseCategory::TAXES_INSURANCE->value
                );
                $validation['errors'][] = $msg;
                $validation['fieldErrors']['category'] = $msg;
            }
            if (
                !isset($validation['fieldErrors']['amount'])
                && round((float) $input->amountRaw, 0) < 1.0
            ) {
                $msg = 'FONTUR-linked operational expense amount must be at least 1 COP (use Parafiscal Revert or 0 COP settlement for a zero declaration).';
                $validation['errors'][] = $msg;
                $validation['fieldErrors']['amount'] = $msg;
            }
        }

        return $validation;
    }

    private static function buildFonturOperationalExpense(
        ParafiscalTarget $target,
        string $rntNumber,
        float $settledAmount,
        string $paymentDate,
        string $referenceCode,
        string $notes,
        ?int $actorUserId,
        string $actorName,
        ?OperationalExpense $existing
    ): OperationalExpense {
        return new OperationalExpense(
            propertyId: $target->propertyId,
            category: ExpenseCategory::TAXES_INSURANCE,
            title: sprintf('Contribución Parafiscal FONTUR %s (RNT #%s)', $target->periodKey, $rntNumber),
            amount: $settledAmount,
            expenseDate: $paymentDate,
            expenseUid: $existing?->expenseUid,
            id: $existing?->id,
            vendorName: 'FONTUR',
            referenceCode: $referenceCode !== '' ? $referenceCode : null,
            reservationUid: null,
            notes: $notes !== '' ? $notes : null,
            createdBy: $existing !== null ? $existing->createdBy : $actorUserId,
            createdByName: $existing !== null ? $existing->createdByName : $actorName,
            createdAt: $existing?->createdAt
        );
    }

    private function revertSettlementAndRecordAudit(
        ParafiscalSettlement $settlement,
        ActorContext $actor
    ): ParafiscalSettlement {
        $beforeSettlementPayload = $settlement->toArray();
        $revertedSettlement = new ParafiscalSettlement(
            propertyId: $settlement->propertyId,
            periodKey: $settlement->periodKey,
            periodStart: $settlement->periodStart,
            periodEnd: $settlement->periodEnd,
            dueDate: $settlement->dueDate,
            rntNumber: $settlement->rntNumber,
            status: ParafiscalSettlement::STATUS_PENDING,
            settledTaxableBase: null,
            settledCalculatedAmount: null,
            settledAmount: null,
            paymentDate: null,
            referenceCode: null,
            notes: null,
            operationalExpenseId: null,
            settledBy: null,
            settledByName: null,
            settledAt: null,
            settlementUid: $settlement->settlementUid,
            id: $settlement->id,
            createdAt: $settlement->createdAt
        );
        $savedReverted = $this->parafiscalRepository->save($revertedSettlement);

        $this->auditPort->record(
            action: 'parafiscal_reverted',
            entityType: 'parafiscal_settlement',
            entityId: $savedReverted->settlementUid,
            payloadBefore: $beforeSettlementPayload,
            payloadAfter: $savedReverted->toArray(),
            actor: $actor
        );

        return $savedReverted;
    }

    private static function clockInBogota(?DateTimeImmutable $now = null): DateTimeImmutable
    {
        $tz = new DateTimeZone('America/Bogota');
        return ($now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
    }

    private static function normalizeActorName(string $actorName): string
    {
        $trimmed = trim($actorName);
        return $trimmed !== '' ? $trimmed : 'Admin';
    }

    private static function resolvePersistenceErrorMessage(Throwable $e): string
    {
        $msg = $e->getMessage();
        if (str_contains($msg, 'no such table') || str_contains($msg, "doesn't exist")) {
            return 'Database table "operational_expenses" is not initialized. Please run "php scripts/migrate.php" on the server and try again.';
        }

        return 'Unable to save operational expense due to a database error. Please try again.';
    }
}
