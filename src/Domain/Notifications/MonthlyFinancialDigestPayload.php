<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use OceanViewFlats\Domain\Finance\FinancialMetricComparison;
use OceanViewFlats\Domain\Finance\FinancialReportSlice;
use OceanViewFlats\Domain\Finance\ParafiscalPeriod;

/**
 * Immutable evaluated Monthly Financial Digest payload (ADR 0017).
 *
 * Covers the just-closed calendar month (`last_month` in America/Bogota) with
 * portfolio-wide and per-Property (`1606`, `1707`) KPI slices, Month-over-Month
 * deltas (`prev_period`), Expense Category and Booking Source splits, unpriced
 * External Reservation flags, and evaluated quarterly FONTUR Parafiscal Periods.
 */
final class MonthlyFinancialDigestPayload
{
    /**
     * @param array<string, FinancialMetricComparison> $portfolioDeltas
     * @param array<string, FinancialMetricComparison> $property1606Deltas
     * @param array<string, FinancialMetricComparison> $property1707Deltas
     * @param list<ParafiscalPeriod> $parafiscalPeriods
     */
    public function __construct(
        public readonly string $periodKey,
        public readonly string $periodLabel,
        public readonly string $periodStart,
        public readonly string $periodEnd,
        public readonly string $comparisonStart,
        public readonly string $comparisonEnd,
        public readonly string $comparisonLabel,
        public readonly string $digestDate,
        public readonly string $recipientName,
        public readonly string $recipientRole,
        public readonly FinancialReportSlice $portfolioSlice,
        public readonly FinancialReportSlice $property1606Slice,
        public readonly FinancialReportSlice $property1707Slice,
        public readonly array $portfolioDeltas,
        public readonly array $property1606Deltas,
        public readonly array $property1707Deltas,
        public readonly array $parafiscalPeriods,
        public readonly bool $isTestPreview = false
    ) {
    }

    /**
     * Returns all closed unsettled ('pending' or 'overdue') Parafiscal Periods.
     *
     * @return list<ParafiscalPeriod>
     */
    public function unsettledClosedParafiscalPeriods(): array
    {
        return array_values(array_filter(
            $this->parafiscalPeriods,
            static fn (ParafiscalPeriod $p): bool => $p->isClosedUnsettled()
        ));
    }

    /**
     * Returns all current in-progress Parafiscal Periods.
     *
     * @return list<ParafiscalPeriod>
     */
    public function inProgressParafiscalPeriods(): array
    {
        return array_values(array_filter(
            $this->parafiscalPeriods,
            static fn (ParafiscalPeriod $p): bool => $p->isInProgress()
        ));
    }

    /**
     * Returns all settled Parafiscal Periods exhibiting recalculation variance against
     * their recorded settlement snapshot.
     *
     * @return list<ParafiscalPeriod>
     */
    public function recalculationVariancePeriods(): array
    {
        return array_values(array_filter(
            $this->parafiscalPeriods,
            static fn (ParafiscalPeriod $p): bool => $p->isSettled() && $p->hasRecalculationVariance
        ));
    }

    /**
     * Returns all settled Parafiscal Periods without recalculation variance.
     *
     * @return list<ParafiscalPeriod>
     */
    public function compliantSettledParafiscalPeriods(): array
    {
        return array_values(array_filter(
            $this->parafiscalPeriods,
            static fn (ParafiscalPeriod $p): bool => $p->isSettled() && !$p->hasRecalculationVariance
        ));
    }

    public function overdueParafiscalCount(): int
    {
        $count = 0;
        foreach ($this->parafiscalPeriods as $period) {
            if ($period->isOverdue()) {
                $count++;
            }
        }

        return $count;
    }

    public function totalUnpricedAirbnbCount(): int
    {
        return $this->portfolioSlice->unpricedAirbnbCount;
    }

    /**
     * @return list<string>
     */
    public function unpricedAirbnbUids(): array
    {
        return $this->portfolioSlice->unpricedAirbnbUids;
    }

    public function hasParafiscalActionRequired(): bool
    {
        return $this->unsettledClosedParafiscalPeriods() !== []
            || $this->recalculationVariancePeriods() !== [];
    }
}
