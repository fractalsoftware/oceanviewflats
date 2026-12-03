<?php

declare(strict_types=1);

namespace OceanViewFlats\Tests\Unit\Domain\Finance;

use DateTimeImmutable;
use DateTimeZone;
use OceanViewFlats\Domain\Database\MigrationRunner;
use OceanViewFlats\Domain\Finance\ExpenseCategory;
use OceanViewFlats\Domain\Finance\ExpenseInput;
use OceanViewFlats\Domain\Finance\ExpenseMutationStatus;
use OceanViewFlats\Domain\Finance\FinanceLedgerEngine;
use OceanViewFlats\Domain\Finance\FinancialReportEngine;
use OceanViewFlats\Domain\Finance\InMemoryOperationalExpenseRepository;
use OceanViewFlats\Domain\Finance\InMemoryParafiscalSettlementRepository;
use OceanViewFlats\Domain\Finance\OperationalExpenseRepositoryInterface;
use OceanViewFlats\Domain\Finance\ParafiscalMutationStatus;
use OceanViewFlats\Domain\Finance\ParafiscalSettlement;
use OceanViewFlats\Domain\Finance\ParafiscalSettlementInput;
use OceanViewFlats\Domain\Finance\ParafiscalSettlementRepositoryInterface;
use OceanViewFlats\Domain\Finance\PdoOperationalExpenseRepository;
use OceanViewFlats\Domain\Finance\PdoParafiscalSettlementRepository;
use OceanViewFlats\Domain\Reservation\ActorContext;
use OceanViewFlats\Domain\Reservation\InMemoryMaintenanceBlockSource;
use OceanViewFlats\Domain\Reservation\InMemoryReservationRepository;
use OceanViewFlats\Domain\Reservation\PdoMaintenanceBlockRepository;
use OceanViewFlats\Domain\Reservation\PdoReservationRepository;
use OceanViewFlats\Domain\Reservation\Port\AuditPort;
use OceanViewFlats\Domain\Reservation\Reservation;
use OceanViewFlats\Domain\Reservation\ReservationRepositoryInterface;
use OceanViewFlats\Domain\Reservation\ReservationStatus;
use OceanViewFlats\Infrastructure\Finance\InMemory\InMemoryFinancialTransactionAdapter;
use OceanViewFlats\Infrastructure\Finance\PdoFinancialTransactionAdapter;
use OceanViewFlats\Infrastructure\Reservation\InMemory\InMemoryAuditAdapter;
use OceanViewFlats\Infrastructure\Reservation\PdoAuditAdapter;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FinanceLedgerEngineTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function adapterModeProvider(): array
    {
        return [
            'InMemory adapters' => ['in_memory'],
            'PDO SQLite adapters' => ['pdo'],
        ];
    }

    /**
     * @return array{
     *     resRepo: ReservationRepositoryInterface,
     *     expRepo: OperationalExpenseRepositoryInterface,
     *     pfsRepo: ParafiscalSettlementRepositoryInterface,
     *     reportEngine: FinancialReportEngine,
     *     ledgerEngine: FinanceLedgerEngine,
     *     listAuditRecords: callable(?string, ?string): list<array{action: string, entityType: string, entityId: string, payloadBefore: array<string, mixed>|null, payloadAfter: array<string, mixed>|null, adminUserId: ?int}>,
     *     pdo: ?PDO
     * }
     */
    private function createLedgerHarness(
        string $mode,
        ?ParafiscalSettlementRepositoryInterface $overridePfsRepo = null,
        ?AuditPort $overrideAuditPort = null
    ): array {
        if ($mode === 'pdo') {
            $pdo = new PDO('sqlite::memory:', null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('PRAGMA foreign_keys = ON;');
            MigrationRunner::run($pdo, 'memory_db');

            $pdo->exec("
                INSERT INTO admin_users (id, email, password_hash, name, role, is_active)
                VALUES (1, 'admin@oceanviewflats.com', 'hash', 'Manuel Admin', 'admin', 1);
            ");

            $resRepo = new PdoReservationRepository($pdo);
            $blockRepo = new PdoMaintenanceBlockRepository($pdo);
            $expRepo = new PdoOperationalExpenseRepository($pdo);
            $pfsRepo = $overridePfsRepo ?? new PdoParafiscalSettlementRepository($pdo);
            $auditPort = $overrideAuditPort ?? new PdoAuditAdapter($pdo, strict: true);
            $txPort = new PdoFinancialTransactionAdapter($pdo);
            $reportEngine = new FinancialReportEngine($resRepo, $blockRepo, $expRepo, null, $pfsRepo);
            $ledgerEngine = new FinanceLedgerEngine($expRepo, $pfsRepo, $resRepo, $reportEngine, $txPort, $auditPort);

            $listAuditRecords = static function (?string $entityType = null, ?string $entityId = null) use ($pdo): array {
                $conditions = [];
                $params = [];
                if ($entityType !== null) {
                    $conditions[] = 'entity_type = :entity_type';
                    $params['entity_type'] = $entityType;
                }
                if ($entityId !== null) {
                    $conditions[] = 'entity_id = :entity_id';
                    $params['entity_id'] = $entityId;
                }
                $where = $conditions !== [] ? ('WHERE ' . implode(' AND ', $conditions)) : '';
                $stmt = $pdo->prepare("SELECT action, entity_type, entity_id, payload_before, payload_after, admin_user_id FROM admin_audit_logs {$where} ORDER BY id ASC");
                $stmt->execute($params);
                /** @var list<array<string, mixed>> $rows */
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $out = [];
                foreach ($rows as $r) {
                    /** @var array<string, mixed>|null $before */
                    $before = is_string($r['payload_before'] ?? null) ? json_decode($r['payload_before'], true) : null;
                    /** @var array<string, mixed>|null $after */
                    $after = is_string($r['payload_after'] ?? null) ? json_decode($r['payload_after'], true) : null;
                    $out[] = [
                        'action' => (string) $r['action'],
                        'entityType' => (string) $r['entity_type'],
                        'entityId' => (string) $r['entity_id'],
                        'payloadBefore' => $before,
                        'payloadAfter' => $after,
                        'adminUserId' => isset($r['admin_user_id']) ? (int) $r['admin_user_id'] : null,
                    ];
                }
                return $out;
            };

            return [
                'resRepo' => $resRepo,
                'expRepo' => $expRepo,
                'pfsRepo' => $pfsRepo,
                'reportEngine' => $reportEngine,
                'ledgerEngine' => $ledgerEngine,
                'listAuditRecords' => $listAuditRecords,
                'pdo' => $pdo,
            ];
        }

        $resRepo = new InMemoryReservationRepository();
        $blockSource = new InMemoryMaintenanceBlockSource();
        $expRepo = new InMemoryOperationalExpenseRepository();
        $pfsRepo = $overridePfsRepo ?? new InMemoryParafiscalSettlementRepository();
        $inMemoryAudit = new InMemoryAuditAdapter();
        $auditPort = $overrideAuditPort ?? $inMemoryAudit;
        $txPort = new InMemoryFinancialTransactionAdapter();
        $reportEngine = new FinancialReportEngine($resRepo, $blockSource, $expRepo, null, $pfsRepo);
        $ledgerEngine = new FinanceLedgerEngine($expRepo, $pfsRepo, $resRepo, $reportEngine, $txPort, $auditPort);

        $listAuditRecords = static function (?string $entityType = null, ?string $entityId = null) use ($inMemoryAudit): array {
            $out = [];
            foreach ($inMemoryAudit->getRecords() as $rec) {
                if ($entityType !== null && $rec['entityType'] !== $entityType) {
                    continue;
                }
                if ($entityId !== null && $rec['entityId'] !== $entityId) {
                    continue;
                }
                $out[] = [
                    'action' => $rec['action'],
                    'entityType' => $rec['entityType'],
                    'entityId' => $rec['entityId'],
                    'payloadBefore' => $rec['payloadBefore'],
                    'payloadAfter' => $rec['payloadAfter'],
                    'adminUserId' => $rec['actor']?->adminUserId,
                ];
            }
            return $out;
        };

        return [
            'resRepo' => $resRepo,
            'expRepo' => $expRepo,
            'pfsRepo' => $pfsRepo,
            'reportEngine' => $reportEngine,
            'ledgerEngine' => $ledgerEngine,
            'listAuditRecords' => $listAuditRecords,
            'pdo' => null,
        ];
    }

    #[DataProvider('adapterModeProvider')]
    public function testOperationalExpenseCrudStayLinkageValidationAndAuditLogs(string $mode): void
    {
        $h = $this->createLedgerHarness($mode);
        $ledger = $h['ledgerEngine'];
        $resRepo = $h['resRepo'];
        $listAudit = $h['listAuditRecords'];

        $resRepo->save(new Reservation(
            reservationUid: 'ovf_1707_stay',
            propertyId: '1707',
            guestName: 'Elena Rostova',
            guestEmail: 'elena@example.com',
            guestPhone: '+573004445566',
            checkIn: '2026-10-02',
            checkOut: '2026-10-08',
            totalPrice: 3120000.0,
            status: ReservationStatus::CONFIRMED,
            source: 'web'
        ));

        $now = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));
        $actor = ActorContext::admin(1, '190.10.20.30', 'PHPUnit');

        $this->assertSame('1707', $ledger->resolveReservationPropertyId('ovf_1707_stay'));
        $this->assertNull($ledger->resolveReservationPropertyId('ovf_missing_stay'));

        // 1. Validation invariants: shared Property + stay link, missing stay, Property mismatch
        $sharedInvalid = $ledger->createExpense(new ExpenseInput(
            propertyId: 'shared',
            category: 'cleaning',
            title: 'Shared Turnover',
            amountRaw: '150000',
            expenseDate: '2026-10-12',
            reservationUid: 'ovf_1707_stay'
        ), $actor, 'Manuel Admin');
        $this->assertSame(ExpenseMutationStatus::VALIDATION_FAILED, $sharedInvalid->status);
        $this->assertArrayHasKey('reservation_uid', $sharedInvalid->fieldErrors);
        $this->assertArrayHasKey('property_id', $sharedInvalid->fieldErrors);

        $mismatchInvalid = $ledger->createExpense(new ExpenseInput(
            propertyId: '1606',
            category: 'cleaning',
            title: 'Wrong Property Turnover',
            amountRaw: '150000',
            expenseDate: '2026-10-12',
            reservationUid: 'ovf_1707_stay'
        ), $actor, 'Manuel Admin');
        $this->assertSame(ExpenseMutationStatus::VALIDATION_FAILED, $mismatchInvalid->status);
        $this->assertStringContainsString('belongs to Property 1707, not Property 1606', $mismatchInvalid->fieldErrors['reservation_uid']);

        // 2. Create valid Operational Expense
        $created = $ledger->createExpense(new ExpenseInput(
            propertyId: '1707',
            category: ExpenseCategory::CLEANING->value,
            title: 'Checkout Cleaning 1707',
            amountRaw: '180000',
            expenseDate: '2026-10-08',
            vendorName: 'Marta Ospina',
            referenceCode: 'CLN-1707',
            reservationUid: 'ovf_1707_stay',
            notes: 'Deep clean'
        ), $actor, 'Manuel Admin');
        $this->assertTrue($created->isSuccess());
        $saved = $created->expense;
        $this->assertSame(180000.0, $saved->amount);
        $this->assertSame('Manuel Admin', $saved->createdByName);

        // 3. Update and Delete + verify all 3 Audit Log records
        $updated = $ledger->updateExpense($saved->expenseUid, new ExpenseInput(
            propertyId: '1707',
            category: ExpenseCategory::CLEANING->value,
            title: 'Checkout Cleaning 1707 (Adjusted)',
            amountRaw: '195000',
            expenseDate: '2026-10-09',
            vendorName: 'Marta Ospina',
            referenceCode: 'CLN-1707-B',
            reservationUid: 'ovf_1707_stay',
            notes: 'Added linen wash'
        ), $actor, 'Manuel Admin', $now);
        $this->assertTrue($updated->isSuccess());

        $deleted = $ledger->deleteExpense((int) $saved->id, $actor);
        $this->assertSame(ExpenseMutationStatus::DELETED, $deleted->status);
        $this->assertNull($ledger->findExpense($saved->expenseUid));

        $logs = $listAudit('operational_expense', $saved->expenseUid);
        $this->assertCount(3, $logs);
        $this->assertSame('operational_expense_created', $logs[0]['action']);
        $this->assertNull($logs[0]['payloadBefore']);
        $this->assertSame('operational_expense_updated', $logs[1]['action']);
        $this->assertEquals(180000.0, $logs[1]['payloadBefore']['amount'] ?? null);
        $this->assertEquals(195000.0, $logs[1]['payloadAfter']['amount'] ?? null);
        $this->assertSame('operational_expense_deleted', $logs[2]['action']);
        $this->assertNull($logs[2]['payloadAfter']);
    }

    #[DataProvider('adapterModeProvider')]
    public function testAdr0013BidirectionalSynchronizationSnapshotImmutabilitySubPesoGuardZeroDeclarationAndRevert(string $mode): void
    {
        $h = $this->createLedgerHarness($mode);
        $ledger = $h['ledgerEngine'];
        $report = $h['reportEngine'];
        $resRepo = $h['resRepo'];
        $expRepo = $h['expRepo'];
        $pfsRepo = $h['pfsRepo'];
        $listAudit = $h['listAuditRecords'];

        // Seed Q3 2026 direct stay on 1606: 4,080,000 COP - 80,000 cleaning surcharge = 4,000,000 base => 10,000 COP contribution
        $resRepo->save(new Reservation(
            reservationUid: 'ovf_q3_1606',
            propertyId: '1606',
            guestName: 'Markus Vance',
            guestEmail: 'markus@example.com',
            guestPhone: '+573001112233',
            checkIn: '2026-08-10',
            checkOut: '2026-08-15',
            totalPrice: 4080000.0,
            status: ReservationStatus::CONFIRMED,
            source: 'web'
        ));
        $pfsRepo->save(new ParafiscalSettlement('1606', '2026-Q1', '2026-01-01', '2026-04-01', '2026-04-30', status: 'settled', settledAmount: 0.0, paymentDate: '2026-04-10'));
        $pfsRepo->save(new ParafiscalSettlement('1606', '2026-Q2', '2026-04-01', '2026-07-01', '2026-07-29', status: 'settled', settledAmount: 0.0, paymentDate: '2026-07-10'));

        $now = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));
        $actor = ActorContext::admin(1, '190.10.20.30', 'PHPUnit');

        $this->assertCount(1, $report->getPendingParafiscalAlerts('1606', $now));

        // 1. Initial settlement (>= 1 COP) creates 1-to-1 taxes_insurance OperationalExpense & clears alert
        $settled = $ledger->settleParafiscal(new ParafiscalSettlementInput(
            periodKey: '2026-Q3',
            propertyId: '1606',
            settledAmountRaw: '10000',
            paymentDate: '2026-10-17',
            referenceCode: 'FNT-Q3-001',
            notes: 'On-time filing'
        ), $actor, 'Manuel Admin', $now);

        $this->assertTrue($settled->isSuccess());
        $this->assertFalse($settled->isZeroDeclaration);
        $this->assertNotNull($settled->syncedExpense);
        $linkedExpId = $settled->syncedExpense->id;
        $this->assertNotNull($linkedExpId);
        $this->assertSame($linkedExpId, $settled->settlement->operationalExpenseId);
        $this->assertSame(ExpenseCategory::TAXES_INSURANCE, $settled->syncedExpense->category);
        $this->assertSame('FONTUR', $settled->syncedExpense->vendorName);
        $this->assertSame('Contribución Parafiscal FONTUR 2026-Q3 (RNT #270413)', $settled->syncedExpense->title);
        $this->assertEmpty($report->getPendingParafiscalAlerts('1606', $now));

        // 2. Add retroactive Airbnb stay in 2026-Q3 (+2,000,000 COP => +5,000 COP live contribution),
        //    then edit settlement (10,500 COP): original snapshot (4,000,000 / 10,000) MUST remain immutable!
        $resRepo->save(new Reservation(
            reservationUid: 'res_q3_abnb_late',
            propertyId: '1606',
            guestName: 'Late Synced Guest',
            guestEmail: 'late@example.com',
            guestPhone: 'N/A',
            checkIn: '2026-09-01',
            checkOut: '2026-09-05',
            totalPrice: 2000000.0,
            status: ReservationStatus::CONFIRMED,
            source: 'airbnb'
        ));

        $edited = $ledger->settleParafiscal(new ParafiscalSettlementInput(
            periodKey: '2026-Q3',
            propertyId: '1606',
            settledAmountRaw: '10500',
            paymentDate: '2026-10-18',
            referenceCode: 'FNT-Q3-001-ADJ',
            notes: 'Adjusted with interest'
        ), $actor, 'Manuel Admin', $now);

        $this->assertTrue($edited->isSuccess());
        $this->assertTrue($edited->isEdit);
        $this->assertSame(4000000.0, $edited->settlement->settledTaxableBase);
        $this->assertSame(10000.0, $edited->settlement->settledCalculatedAmount);
        $this->assertSame(10500.0, $edited->settlement->settledAmount);
        $this->assertSame($linkedExpId, $edited->settlement->operationalExpenseId);

        $periodAfterEdit = $report->evaluateSingleParafiscalPeriod('2026-Q3', '1606', $now);
        $this->assertTrue($periodAfterEdit->hasRecalculationVariance);
        $this->assertSame(5000.0, $periodAfterEdit->recalculationVarianceDelta);

        // 3. Reverse sync on updateExpense: forbids changing Property, ExpenseCategory, or sub-peso (< 1 COP) amount
        $lockedAttempt = $ledger->updateExpense($linkedExpId, new ExpenseInput(
            propertyId: '1707',
            category: ExpenseCategory::OTHER->value,
            title: 'Attempted Reassignment',
            amountRaw: '0.40',
            expenseDate: '2026-10-18'
        ), $actor, 'Manuel Admin', $now);
        $this->assertSame(ExpenseMutationStatus::VALIDATION_FAILED, $lockedAttempt->status);
        $this->assertArrayHasKey('property_id', $lockedAttempt->fieldErrors);
        $this->assertArrayHasKey('category', $lockedAttempt->fieldErrors);
        $this->assertArrayHasKey('amount', $lockedAttempt->fieldErrors);

        $reverseSynced = $ledger->updateExpense($linkedExpId, new ExpenseInput(
            propertyId: '1606',
            category: ExpenseCategory::TAXES_INSURANCE->value,
            title: 'Contribución Parafiscal FONTUR 2026-Q3 (RNT #270413)',
            amountRaw: '11200.40',
            expenseDate: '2026-10-20',
            vendorName: 'FONTUR',
            referenceCode: 'FNT-REV-SYNC',
            notes: 'Updated from expense ledger'
        ), $actor, 'Manuel Admin', $now);
        $this->assertTrue($reverseSynced->isSuccess());
        $reloadedPfs = $pfsRepo->findByPropertyAndPeriod('1606', '2026-Q3');
        $this->assertNotNull($reloadedPfs);
        $this->assertSame(11200.0, $reloadedPfs->settledAmount);
        $this->assertSame('2026-10-20', $reloadedPfs->paymentDate);
        $this->assertSame('FNT-REV-SYNC', $reloadedPfs->referenceCode);
        $this->assertSame('Updated from expense ledger', $reloadedPfs->notes);

        // 4. Reverse sync on deleteExpense: deletes OperationalExpense AND reverts ParafiscalSettlement to pending
        $deletedLinked = $ledger->deleteExpense($linkedExpId, $actor);
        $this->assertSame(ExpenseMutationStatus::DELETED, $deletedLinked->status);
        $this->assertNull($expRepo->findById($linkedExpId));
        $revertedViaDelete = $pfsRepo->findByPropertyAndPeriod('1606', '2026-Q3');
        $this->assertNotNull($revertedViaDelete);
        $this->assertSame(ParafiscalSettlement::STATUS_PENDING, $revertedViaDelete->status);
        $this->assertNull($revertedViaDelete->operationalExpenseId);
        $this->assertNull($revertedViaDelete->settledAmount);
        $this->assertCount(1, $report->getPendingParafiscalAlerts('1606', $now));

        // 5. Re-settle with >0 COP, then switch to $0 COP declaración en cero: deletes linked OperationalExpense
        $resettled = $ledger->settleParafiscal(new ParafiscalSettlementInput(
            periodKey: '2026-Q3',
            propertyId: '1606',
            settledAmountRaw: '15000',
            paymentDate: '2026-10-21'
        ), $actor, 'Manuel Admin', $now);
        $this->assertNotNull($resettled->syncedExpense);
        $secondExpId = (int) $resettled->syncedExpense->id;

        $zeroDecl = $ledger->settleParafiscal(new ParafiscalSettlementInput(
            periodKey: '2026-Q3',
            propertyId: '1606',
            settledAmountRaw: '0',
            paymentDate: '2026-10-22',
            referenceCode: 'FNT-ZERO'
        ), $actor, 'Manuel Admin', $now);
        $this->assertTrue($zeroDecl->isSuccess());
        $this->assertTrue($zeroDecl->isZeroDeclaration);
        $this->assertNull($zeroDecl->settlement->operationalExpenseId);
        $this->assertNull($expRepo->findById($secondExpId));

        // 6. Explicit revertParafiscal resets settled zero declaration back to pending
        $explicitRevert = $ledger->revertParafiscal('2026-Q3', '1606', $actor);
        $this->assertSame(ParafiscalMutationStatus::REVERTED, $explicitRevert->status);
        $this->assertTrue($explicitRevert->isSuccess());
        $this->assertSame(ParafiscalSettlement::STATUS_PENDING, $explicitRevert->settlement->status);

        $pfsLogs = $listAudit('parafiscal_settlement', $settled->settlement->settlementUid);
        $actions = array_column($pfsLogs, 'action');
        $this->assertContains('parafiscal_settled', $actions);
        $this->assertContains('parafiscal_updated', $actions);
        $this->assertContains('parafiscal_reverted', $actions);
    }

    public function testPdoTransactionRollbackRevertsExpenseAndAuditWhenSettlementOrAuditFails(): void
    {
        $failingPfsRepo = new class implements ParafiscalSettlementRepositoryInterface {
            public function findById(int $id): ?ParafiscalSettlement
            {
                return null;
            }

            public function findByUid(string $settlementUid): ?ParafiscalSettlement
            {
                return null;
            }

            public function findByPropertyAndPeriod(string $propertyId, string $periodKey): ?ParafiscalSettlement
            {
                return null;
            }

            public function findByOperationalExpenseId(int $operationalExpenseId): ?ParafiscalSettlement
            {
                return null;
            }

            public function listAll(string $propertyId = 'all'): array
            {
                return [];
            }

            public function save(ParafiscalSettlement $settlement): ParafiscalSettlement
            {
                throw new RuntimeException('Simulated settlement write failure');
            }

            public function delete(int $id): bool
            {
                return false;
            }
        };

        $h = $this->createLedgerHarness('pdo', $failingPfsRepo);
        $ledger = $h['ledgerEngine'];
        $expRepo = $h['expRepo'];
        $listAudit = $h['listAuditRecords'];
        $pdo = $h['pdo'];
        $this->assertNotNull($pdo);

        $actor = ActorContext::admin(1, '127.0.0.1', 'PHPUnit');
        $now = new DateTimeImmutable('2026-10-17 12:00:00', new DateTimeZone('America/Bogota'));

        try {
            $ledger->settleParafiscal(new ParafiscalSettlementInput(
                periodKey: '2026-Q3',
                propertyId: '1606',
                settledAmountRaw: '12500',
                paymentDate: '2026-10-17',
                referenceCode: 'FNT-ATOMIC-FAIL'
            ), $actor, 'Manuel Admin', $now);
            $this->fail('Expected RuntimeException to propagate after atomic rollback.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated settlement write failure', $e->getMessage());
        }

        $this->assertFalse($pdo->inTransaction());
        $this->assertCount(0, $expRepo->listForPeriod('2026-01-01', '2027-01-01', 'all'));
        $this->assertCount(0, $listAudit(null, null));

        // Also verify strict PdoAuditAdapter failure rolls back operational_expenses & parafiscal_settlements!
        $hAuditFail = $this->createLedgerHarness('pdo');
        $pdoAuditFail = $hAuditFail['pdo'];
        $this->assertNotNull($pdoAuditFail);
        $pdoAuditFail->exec('DROP TABLE admin_audit_logs;');

        try {
            $hAuditFail['ledgerEngine']->settleParafiscal(new ParafiscalSettlementInput(
                periodKey: '2026-Q3',
                propertyId: '1606',
                settledAmountRaw: '12500',
                paymentDate: '2026-10-17'
            ), $actor, 'Manuel Admin', $now);
            $this->fail('Expected PDOException to propagate when strict AuditPort write fails.');
        } catch (\Throwable) {
            // Expected rollback
        }

        $this->assertFalse($pdoAuditFail->inTransaction());
        $this->assertCount(0, $hAuditFail['expRepo']->listForPeriod('2026-01-01', '2027-01-01', 'all'));
        $this->assertCount(0, $hAuditFail['pfsRepo']->listAll('all'));
    }
}
