<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Finance;

use DateTimeImmutable;
use OceanViewFlats\Domain\Reservation\Dashboard\OperationalAlert;

/**
 * Deep read-side domain interface for accrual P&L, 50/50 shared Operational Expense allocation,
 * FONTUR Parafiscal Period evaluation, Dashboard Operational Alerts, and CSV exports.
 */
interface FinancialReportEngineInterface
{
    public function generate(
        FinancialReportFilter $filter,
        ?DateTimeImmutable $now = null
    ): FinancialReportViewData;

    /**
     * Evaluates all contiguous quarterly Parafiscal Periods ('YYYY-Q1' through 'YYYY-Q4')
     * for the given property filter ('all', '1606', '1707').
     *
     * @return list<ParafiscalPeriod>
     */
    public function evaluateParafiscalPeriods(
        string $propertyFilter = 'all',
        ?DateTimeImmutable $now = null
    ): array;

    /**
     * Evaluates a single quarterly Parafiscal Period ('YYYY-Q1' through 'YYYY-Q4')
     * for a specific Property ('1606' or '1707').
     */
    public function evaluateSingleParafiscalPeriod(
        string $periodKey,
        string $propertyId,
        ?DateTimeImmutable $now = null
    ): ParafiscalPeriod;

    /**
     * Builds Dashboard Hub Operational Alerts for all closed, unsettled Parafiscal Periods
     * matching the given property filter ('all', '1606', '1707').
     *
     * @return list<OperationalAlert>
     */
    public function getPendingParafiscalAlerts(
        string $propertyFilter = 'all',
        ?DateTimeImmutable $now = null
    ): array;

    /**
     * Generates a filter-aware UTF-8 BOM CSV document with spreadsheet formula neutralization.
     */
    public function exportCsv(
        FinancialReportFilter $filter,
        FinancialCsvDataset $dataset,
        ?DateTimeImmutable $now = null
    ): CsvExportDocument;
}
