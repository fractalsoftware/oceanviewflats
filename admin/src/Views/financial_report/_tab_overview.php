<?php
/**
 * Financial Report Tab 1: Overview (Executive P&L, Hospitality KPIs, Multi-Property Matrix,
 * Dimensional Breakdowns, and Monthly P&L Trend Table).
 *
 * @var \OceanViewFlats\Domain\Finance\FinancialReportViewData $report
 * @var \OceanViewFlats\Domain\Finance\FinancialReportSlice $slice
 * @var \OceanViewFlats\Domain\Finance\FinancialReportFilter $filterModel
 * @var array<string, string> $filters
 * @var array{count: int, overdue_count: int, severity: ?\OceanViewFlats\Domain\Reservation\Dashboard\AlertSeverity, total_contribution: float} $pendingParafiscalAlert
 * @var string $unpricedAirbnbBannerHtml
 * @var string $channelNoticeBannerHtml
 */

use OceanViewFlats\Admin\Views\FinancialCurrencyFormatter;
use OceanViewFlats\Domain\Finance\BookingSourceGroup;
use OceanViewFlats\Domain\Finance\ExpenseCategory;
use OceanViewFlats\Domain\Reservation\Dashboard\AlertSeverity;

$propertyFilter = (string) ($filters['property_id'] ?? 'all');
$periodLabel = (string) ($filters['period_label'] ?? $slice->periodLabel);

$grossRevDelta = $report->deltas['gross_revenue'] ?? null;
$expDelta = $report->deltas['total_expenses'] ?? null;
$noiDelta = $report->deltas['noi'] ?? null;
$occDelta = $report->deltas['occupancy_pct'] ?? null;
$adrDelta = $report->deltas['adr'] ?? null;
$revparDelta = $report->deltas['revpar'] ?? null;

$isChannelScoped = $report->isSingleChannelFiltered();
$displayedNoi = $isChannelScoped ? $slice->allSourcesNoi : $slice->noi;
$displayedNoiMarginPct = $isChannelScoped ? $slice->allSourcesNoiMarginPct : $slice->noiMarginPct;
$displayedExpenseRatioPct = $isChannelScoped ? $slice->allSourcesExpenseRatioPct : $slice->expenseRatioPct;

$pendingAlertCount = $pendingParafiscalAlert['count'];
$pendingAlertSeverity = $pendingParafiscalAlert['severity'];
$pendingAlertOverdue = $pendingParafiscalAlert['overdue_count'];
$pendingAlertTotal = $pendingParafiscalAlert['total_contribution'];
$legalTabUrl = '/financial-report?' . http_build_query($filterModel->queryParamsForTab('legal'));
?>

<?php if ($pendingAlertCount > 0 && $pendingAlertSeverity !== null):
    $isCriticalAlert = ($pendingAlertSeverity === AlertSeverity::CRITICAL);
    $stripClasses = $isCriticalAlert
        ? 'bg-rose-50 border-rose-200 text-rose-900'
        : 'bg-amber-50 border-amber-200 text-amber-900';
    $stripBadgeClasses = $isCriticalAlert ? 'bg-rose-600 text-white' : 'bg-amber-500 text-white';
    $stripCtaClasses = $isCriticalAlert
        ? 'bg-rose-600 hover:bg-rose-700 text-white'
        : 'bg-amber-600 hover:bg-amber-700 text-white';
    $stripSeverityAttr = $isCriticalAlert ? 'critical' : 'warning';
?>
    <div id="overview-parafiscal-alert-banner"
         data-alert-severity="<?= htmlspecialchars($stripSeverityAttr, ENT_QUOTES, 'UTF-8') ?>"
         class="rounded-xl border <?= $stripClasses ?> px-4 py-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 text-xs">
        <div class="flex items-center flex-wrap gap-2">
            <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase <?= $stripBadgeClasses ?> shrink-0">
                <?= $isCriticalAlert ? 'CRITICAL' : 'WARNING' ?>
            </span>
            <span class="font-bold">
                <?= $pendingAlertCount ?> unsettled closed FONTUR Parafiscal <?= $pendingAlertCount === 1 ? 'declaration' : 'declarations' ?><?= $pendingAlertOverdue > 0 ? sprintf(' (%d overdue)', $pendingAlertOverdue) : '' ?>
            </span>
            <span class="tabular-nums opacity-90">
                &middot; Assessed Total: <strong><?= FinancialCurrencyFormatter::formatCop($pendingAlertTotal) ?></strong>
            </span>
        </div>
        <a href="<?= htmlspecialchars($legalTabUrl, ENT_QUOTES, 'UTF-8') ?>"
           hx-get="<?= htmlspecialchars($legalTabUrl, ENT_QUOTES, 'UTF-8') ?>"
           hx-target="#financial-report-content"
           hx-swap="outerHTML"
           hx-push-url="true"
           class="inline-flex items-center px-3 py-1.5 rounded-lg text-[11px] font-semibold shadow-2xs transition shrink-0 cursor-pointer <?= $stripCtaClasses ?>">
            Review &amp; Settle in Legal Contributions &rarr;
        </a>
    </div>
<?php endif; ?>

<?= $unpricedAirbnbBannerHtml ?>
<?= $channelNoticeBannerHtml ?>

<!-- ROW 1: 3 PRIMARY P&L HERO CARDS -->
<div id="pnl-hero-cards" class="grid grid-cols-1 lg:grid-cols-3 gap-4">
    <!-- Card 1: Gross Revenue (Realized) -->
    <div id="card-gross-revenue" class="bg-white rounded-xl border border-gray-200 p-5 shadow-2xs">
        <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-bold uppercase tracking-wider text-gray-500">Gross Revenue (Realized)</span>
            <?php if ($grossRevDelta !== null): ?>
                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold <?= htmlspecialchars($grossRevDelta->badgeClass(), ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars($grossRevDelta->formatPercentageText(), ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($grossRevDelta->formatCopDeltaText(), ENT_QUOTES, 'UTF-8') ?>)
                </span>
            <?php endif; ?>
        </div>
        <div class="text-2xl font-extrabold text-gray-900 mt-2 tabular-nums">
            <?= FinancialCurrencyFormatter::formatCop($slice->grossRevenue) ?>
        </div>
        <div class="mt-3 pt-3 border-t border-gray-100 grid grid-cols-3 gap-2 text-[11px]">
            <div>
                <span class="text-gray-400 block">Active Stays</span>
                <span class="font-semibold text-gray-800 tabular-nums"><?= FinancialCurrencyFormatter::formatCopCompact($slice->activeStayRevenue) ?></span>
            </div>
            <div>
                <span class="text-gray-400 block">Policy Retention</span>
                <span class="font-semibold text-amber-700 tabular-nums"><?= FinancialCurrencyFormatter::formatCopCompact($slice->policyRetention) ?></span>
            </div>
            <div>
                <span class="text-gray-400 block">Refunded</span>
                <span class="font-semibold text-rose-600 tabular-nums"><?= FinancialCurrencyFormatter::formatCopCompact($slice->refundedAmount) ?></span>
            </div>
        </div>
    </div>

    <!-- Card 2: Operational Expenses -->
    <div id="card-operational-expenses" class="bg-white rounded-xl border border-gray-200 p-5 shadow-2xs">
        <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-bold uppercase tracking-wider text-gray-500">Operational Expenses</span>
            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold bg-gray-100 text-gray-700">
                Expense Ratio: <?= number_format($displayedExpenseRatioPct, 1) ?>%
            </span>
        </div>
        <div class="text-2xl font-extrabold text-gray-900 mt-2 tabular-nums">
            <?= FinancialCurrencyFormatter::formatCop($slice->totalExpenses) ?>
        </div>
        <div class="mt-1 flex items-center justify-between text-[11px]">
            <?php if ($isChannelScoped): ?>
                <span class="text-indigo-700 font-medium">All Sources (Property/Portfolio Level)</span>
            <?php else: ?>
                <span class="text-gray-400"><?= htmlspecialchars($periodLabel, ENT_QUOTES, 'UTF-8') ?></span>
            <?php endif; ?>
            <?php if ($expDelta !== null): ?>
                <span class="font-semibold <?= htmlspecialchars($expDelta->badgeClass(), ENT_QUOTES, 'UTF-8') ?> px-1.5 py-0.5 rounded">
                    <?= htmlspecialchars($expDelta->formatPercentageText(), ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($expDelta->formatCopDeltaText(), ENT_QUOTES, 'UTF-8') ?>)
                </span>
            <?php endif; ?>
        </div>
        <div class="mt-2.5 pt-2.5 border-t border-gray-100 grid grid-cols-2 gap-2 text-[11px]">
            <div>
                <span class="text-gray-400 block">Direct Property Expenses</span>
                <span class="font-semibold text-gray-800 tabular-nums"><?= FinancialCurrencyFormatter::formatCopCompact($slice->directExpenses) ?></span>
            </div>
            <div>
                <span class="text-gray-400 block">
                    <?= in_array($propertyFilter, ['1606', '1707'], true) ? 'Allocated Shared Expenses (50%)' : 'Shared Pool (100%)' ?>
                </span>
                <span class="font-semibold text-amber-700 tabular-nums"><?= FinancialCurrencyFormatter::formatCopCompact($slice->allocatedSharedExpenses) ?></span>
                <?php if (in_array($propertyFilter, ['1606', '1707'], true) && $slice->rawSharedExpenses > 0.0): ?>
                    <span class="text-[10px] text-gray-400 block">50% of <?= FinancialCurrencyFormatter::formatCopCompact($slice->rawSharedExpenses) ?></span>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Card 3: Net Operating Income (NOI) -->
    <div id="card-noi" class="bg-white rounded-xl border <?= $displayedNoi >= 0.0 ? 'border-emerald-200' : 'border-rose-200' ?> p-5 shadow-2xs">
        <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-bold uppercase tracking-wider text-gray-500">Net Operating Income (NOI)</span>
            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold <?= $displayedNoi >= 0.0 ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800' ?>">
                NOI Margin: <?= number_format($displayedNoiMarginPct, 1) ?>%
            </span>
        </div>
        <div class="text-2xl font-extrabold <?= $displayedNoi >= 0.0 ? 'text-emerald-700' : 'text-rose-700' ?> mt-2 tabular-nums">
            <?= FinancialCurrencyFormatter::formatCop($displayedNoi) ?>
        </div>
        <?php if ($isChannelScoped): ?>
            <div class="text-[11px] text-indigo-700 font-medium mt-1">
                Evaluated across All Sources (Gross Rev <?= FinancialCurrencyFormatter::formatCopCompact($slice->allSourcesGrossRevenue) ?> &minus; Operational Expenses)
            </div>
        <?php endif; ?>
        <div class="mt-3 pt-3 border-t border-gray-100 flex items-center justify-between gap-2 text-[11px] text-gray-500">
            <span>Gross Revenue &minus; Operational Expenses</span>
            <?php if ($noiDelta !== null): ?>
                <span class="font-semibold px-2 py-0.5 rounded-full <?= htmlspecialchars($noiDelta->badgeClass(), ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars($noiDelta->formatPercentageText(), ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($noiDelta->formatCopDeltaText(), ENT_QUOTES, 'UTF-8') ?>)
                </span>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ROW 2: 4 HOSPITALITY KPI CARDS -->
<div id="hospitality-kpi-cards" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
    <!-- KPI 1: Occupancy % -->
    <div id="card-occupancy" class="bg-white rounded-xl border border-gray-200 p-4 shadow-2xs">
        <div class="flex items-center justify-between gap-1">
            <span class="text-[11px] font-bold uppercase tracking-wider text-gray-400">Occupancy Rate</span>
            <?php if ($occDelta !== null): ?>
                <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold <?= htmlspecialchars($occDelta->badgeClass(), ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars($occDelta->formatPointsDeltaText(), ENT_QUOTES, 'UTF-8') ?>
                </span>
            <?php endif; ?>
        </div>
        <div class="text-xl font-extrabold text-gray-900 mt-1 tabular-nums">
            <?= number_format($slice->occupancyPct, 1) ?>%
        </div>
        <div class="text-[11px] text-gray-500 mt-1">
            <?= $slice->occupiedNights ?> Occupied / <?= $slice->availableNights ?> Available Nights (<?= $slice->deductedNights ?> Maint/Owner deducted)
        </div>
    </div>

    <!-- KPI 2: Average Daily Rate (ADR) -->
    <div id="card-adr" class="bg-white rounded-xl border border-gray-200 p-4 shadow-2xs">
        <div class="flex items-center justify-between gap-1">
            <span class="text-[11px] font-bold uppercase tracking-wider text-gray-400">Average Daily Rate (ADR)</span>
            <?php if ($slice->unpricedAirbnbCount > 0): ?>
                <span class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-bold">
                    <?= $slice->unpricedAirbnbCount ?> Unpriced OTA
                </span>
            <?php elseif ($adrDelta !== null): ?>
                <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold <?= htmlspecialchars($adrDelta->badgeClass(), ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars($adrDelta->formatPercentageText(), ENT_QUOTES, 'UTF-8') ?>
                </span>
            <?php endif; ?>
        </div>
        <div class="text-xl font-extrabold text-gray-900 mt-1 tabular-nums">
            <?= FinancialCurrencyFormatter::formatCop($slice->adr) ?>
        </div>
        <div class="text-[11px] text-gray-500 mt-1">
            Across <?= $slice->pricedOccupiedNights ?> priced Occupied Nights (excl. retention)
        </div>
    </div>

    <!-- KPI 3: RevPAR -->
    <div id="card-revpar" class="bg-white rounded-xl border border-gray-200 p-4 shadow-2xs">
        <div class="flex items-center justify-between gap-1">
            <span class="text-[11px] font-bold uppercase tracking-wider text-gray-400">RevPAR</span>
            <?php if ($revparDelta !== null): ?>
                <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold <?= htmlspecialchars($revparDelta->badgeClass(), ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars($revparDelta->formatPercentageText(), ENT_QUOTES, 'UTF-8') ?>
                </span>
            <?php endif; ?>
        </div>
        <div class="text-xl font-extrabold text-gray-900 mt-1 tabular-nums">
            <?= FinancialCurrencyFormatter::formatCop($slice->revpar) ?>
        </div>
        <div class="text-[11px] text-gray-500 mt-1">
            Gross Revenue &divide; <?= $slice->availableNights ?> Available Nights
        </div>
    </div>

    <!-- KPI 4: Stays & Cancellations -->
    <div id="card-stays-cancellations" class="bg-white rounded-xl border border-gray-200 p-4 shadow-2xs">
        <div class="flex items-center justify-between gap-1">
            <span class="text-[11px] font-bold uppercase tracking-wider text-gray-400">Stays &amp; Cancellations</span>
            <?php if ($slice->activeStaysCount > 0): ?>
                <span class="px-1.5 py-0.5 rounded bg-indigo-50 text-indigo-700 text-[10px] font-semibold">
                    Avg <?= number_format($slice->averageStayLengthNights, 1) ?>n
                </span>
            <?php endif; ?>
        </div>
        <div class="text-xl font-extrabold text-gray-900 mt-1 tabular-nums">
            <?= $slice->activeStaysCount ?> Active <?= $slice->activeStaysCount === 1 ? 'Stay' : 'Stays' ?>
        </div>
        <div class="text-[11px] text-gray-500 mt-1">
            <?= $slice->cancelledWithRetentionCount ?> Settled <?= $slice->cancelledWithRetentionCount === 1 ? 'Cancellation' : 'Cancellations' ?> (<?= FinancialCurrencyFormatter::formatCopCompact($slice->policyRetention) ?> retained)
        </div>
    </div>
</div>

<!-- MULTI-PROPERTY COMPARISON MATRIX (Rendered when Property Filter = All Properties) -->
<?php if ($report->showMultiPropertyMatrix()):
    $sAll = $report->portfolioSlice;
    $s1606 = $report->property1606Slice;
    $s1707 = $report->property1707Slice;

    $sAllNoi = $isChannelScoped ? $sAll->allSourcesNoi : $sAll->noi;
    $sAllNoiMargin = $isChannelScoped ? $sAll->allSourcesNoiMarginPct : $sAll->noiMarginPct;
    $s1606Noi = $isChannelScoped ? $s1606->allSourcesNoi : $s1606->noi;
    $s1606NoiMargin = $isChannelScoped ? $s1606->allSourcesNoiMarginPct : $s1606->noiMarginPct;
    $s1707Noi = $isChannelScoped ? $s1707->allSourcesNoi : $s1707->noi;
    $s1707NoiMargin = $isChannelScoped ? $s1707->allSourcesNoiMarginPct : $s1707->noiMarginPct;
?>
    <div id="multi-property-comparison-matrix" class="bg-white rounded-xl border border-gray-200 shadow-2xs overflow-hidden">
        <div class="px-5 py-4 bg-gray-50 border-b border-gray-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
                <h2 class="text-sm font-bold text-gray-900">
                    Multi-Property Financial &amp; Hospitality Matrix (<?= htmlspecialchars($periodLabel, ENT_QUOTES, 'UTF-8') ?>)
                </h2>
                <p class="text-xs text-gray-500">
                    Side-by-side P&amp;L and KPI comparison across Portfolio Total, Property 1606, and Property 1707 (including 50/50 shared expense allocation).
                </p>
            </div>
            <span class="inline-flex items-center px-2.5 py-1 rounded-full text-[11px] font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200">
                1606 + 1707 = Portfolio Total
            </span>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-xs tabular-nums">
                <thead class="bg-gray-100/80 text-[11px] font-bold uppercase text-gray-600">
                    <tr>
                        <th scope="col" class="px-5 py-3 text-left">Metric / Line Item</th>
                        <th scope="col" class="px-5 py-3 text-right bg-indigo-50/50 text-indigo-900">Portfolio Total (All)</th>
                        <th scope="col" class="px-5 py-3 text-right">Property 1606</th>
                        <th scope="col" class="px-5 py-3 text-right">Property 1707</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 bg-white">
                    <!-- Section 1: Hospitality Capacity & Yield KPIs -->
                    <tr class="bg-gray-50/50 font-semibold text-gray-500 text-[11px] uppercase">
                        <td colspan="4" class="px-5 py-1.5">Hospitality Capacity &amp; Yield KPIs</td>
                    </tr>
                    <tr data-matrix-row="available-nights">
                        <td class="px-5 py-2.5 text-gray-700">Available Nights (vs. Total Calendar Nights)</td>
                        <td class="px-5 py-2.5 text-right font-semibold bg-indigo-50/20"><?= $sAll->availableNights ?> / <?= $sAll->totalCalendarNights ?> nights</td>
                        <td class="px-5 py-2.5 text-right"><?= $s1606->availableNights ?> / <?= $s1606->totalCalendarNights ?> nights</td>
                        <td class="px-5 py-2.5 text-right"><?= $s1707->availableNights ?> / <?= $s1707->totalCalendarNights ?> nights</td>
                    </tr>
                    <tr data-matrix-row="occupied-nights">
                        <td class="px-5 py-2.5 text-gray-700">Occupied Nights &amp; Occupancy %</td>
                        <td class="px-5 py-2.5 text-right font-bold bg-indigo-50/20"><?= $sAll->occupiedNights ?>n (<?= number_format($sAll->occupancyPct, 1) ?>%)</td>
                        <td class="px-5 py-2.5 text-right font-semibold"><?= $s1606->occupiedNights ?>n (<?= number_format($s1606->occupancyPct, 1) ?>%)</td>
                        <td class="px-5 py-2.5 text-right font-semibold"><?= $s1707->occupiedNights ?>n (<?= number_format($s1707->occupancyPct, 1) ?>%)</td>
                    </tr>
                    <tr data-matrix-row="adr">
                        <td class="px-5 py-2.5 text-gray-700">Average Daily Rate (ADR &mdash; Priced Nights)</td>
                        <td class="px-5 py-2.5 text-right font-semibold bg-indigo-50/20"><?= FinancialCurrencyFormatter::formatCop($sAll->adr) ?></td>
                        <td class="px-5 py-2.5 text-right"><?= FinancialCurrencyFormatter::formatCop($s1606->adr) ?></td>
                        <td class="px-5 py-2.5 text-right"><?= FinancialCurrencyFormatter::formatCop($s1707->adr) ?></td>
                    </tr>
                    <tr data-matrix-row="revpar">
                        <td class="px-5 py-2.5 text-gray-700">RevPAR (Gross Revenue &divide; Available Nights)</td>
                        <td class="px-5 py-2.5 text-right font-semibold bg-indigo-50/20"><?= FinancialCurrencyFormatter::formatCop($sAll->revpar) ?></td>
                        <td class="px-5 py-2.5 text-right"><?= FinancialCurrencyFormatter::formatCop($s1606->revpar) ?></td>
                        <td class="px-5 py-2.5 text-right"><?= FinancialCurrencyFormatter::formatCop($s1707->revpar) ?></td>
                    </tr>

                    <!-- Section 2: Revenue Breakdown by Booking Source -->
                    <tr class="bg-gray-50/50 font-semibold text-gray-500 text-[11px] uppercase">
                        <td colspan="4" class="px-5 py-1.5">Revenue Breakdown by Booking Source</td>
                    </tr>
                    <tr data-matrix-row="source-direct-online">
                        <td class="px-5 py-2.5 text-gray-700">Direct Online (web)</td>
                        <td class="px-5 py-2.5 text-right bg-indigo-50/20"><?= FinancialCurrencyFormatter::formatCop((float) ($sAll->bySource['direct_online']['active_revenue'] ?? 0.0)) ?></td>
                        <td class="px-5 py-2.5 text-right"><?= FinancialCurrencyFormatter::formatCop((float) ($s1606->bySource['direct_online']['active_revenue'] ?? 0.0)) ?></td>
                        <td class="px-5 py-2.5 text-right"><?= FinancialCurrencyFormatter::formatCop((float) ($s1707->bySource['direct_online']['active_revenue'] ?? 0.0)) ?></td>
                    </tr>
                    <tr data-matrix-row="source-direct-manual">
                        <td class="px-5 py-2.5 text-gray-700">Direct Manual (bank_transfer / cash / manual)</td>
                        <td class="px-5 py-2.5 text-right bg-indigo-50/20"><?= FinancialCurrencyFormatter::formatCop((float) ($sAll->bySource['direct_manual']['active_revenue'] ?? 0.0)) ?></td>
                        <td class="px-5 py-2.5 text-right"><?= FinancialCurrencyFormatter::formatCop((float) ($s1606->bySource['direct_manual']['active_revenue'] ?? 0.0)) ?></td>
                        <td class="px-5 py-2.5 text-right"><?= FinancialCurrencyFormatter::formatCop((float) ($s1707->bySource['direct_manual']['active_revenue'] ?? 0.0)) ?></td>
                    </tr>
                    <tr data-matrix-row="source-airbnb">
                        <td class="px-5 py-2.5 text-gray-700">External OTA — Airbnb</td>
                        <td class="px-5 py-2.5 text-right bg-indigo-50/20"><?= FinancialCurrencyFormatter::formatCop((float) ($sAll->bySource['airbnb']['active_revenue'] ?? 0.0)) ?></td>
                        <td class="px-5 py-2.5 text-right"><?= FinancialCurrencyFormatter::formatCop((float) ($s1606->bySource['airbnb']['active_revenue'] ?? 0.0)) ?></td>
                        <td class="px-5 py-2.5 text-right"><?= FinancialCurrencyFormatter::formatCop((float) ($s1707->bySource['airbnb']['active_revenue'] ?? 0.0)) ?></td>
                    </tr>
                    <tr data-matrix-row="policy-retention">
                        <td class="px-5 py-2.5 text-amber-800">Policy Retention (Settled Cancellations)</td>
                        <td class="px-5 py-2.5 text-right text-amber-800 bg-indigo-50/20"><?= FinancialCurrencyFormatter::formatCop($sAll->policyRetention) ?></td>
                        <td class="px-5 py-2.5 text-right text-amber-800"><?= FinancialCurrencyFormatter::formatCop($s1606->policyRetention) ?></td>
                        <td class="px-5 py-2.5 text-right text-amber-800"><?= FinancialCurrencyFormatter::formatCop($s1707->policyRetention) ?></td>
                    </tr>
                    <tr data-matrix-row="gross-revenue" class="bg-gray-50 font-bold text-gray-900">
                        <td class="px-5 py-3">Gross Revenue</td>
                        <td class="px-5 py-3 text-right bg-indigo-50/40"><?= FinancialCurrencyFormatter::formatCop($sAll->grossRevenue) ?></td>
                        <td class="px-5 py-3 text-right"><?= FinancialCurrencyFormatter::formatCop($s1606->grossRevenue) ?></td>
                        <td class="px-5 py-3 text-right"><?= FinancialCurrencyFormatter::formatCop($s1707->grossRevenue) ?></td>
                    </tr>

                    <!-- Section 3: Operational Expenses & Net Operating Income -->
                    <tr class="bg-gray-50/50 font-semibold text-gray-500 text-[11px] uppercase">
                        <td colspan="4" class="px-5 py-1.5">Operational Expenses &amp; Net Operating Income</td>
                    </tr>
                    <tr data-matrix-row="direct-expenses">
                        <td class="px-5 py-2.5 text-gray-700">Direct Property Operational Expenses (100%)</td>
                        <td class="px-5 py-2.5 text-right bg-indigo-50/20"><?= FinancialCurrencyFormatter::formatCop($sAll->directExpenses) ?></td>
                        <td class="px-5 py-2.5 text-right"><?= FinancialCurrencyFormatter::formatCop($s1606->directExpenses) ?></td>
                        <td class="px-5 py-2.5 text-right"><?= FinancialCurrencyFormatter::formatCop($s1707->directExpenses) ?></td>
                    </tr>
                    <tr data-matrix-row="shared-expenses">
                        <td class="px-5 py-2.5 text-amber-800">Shared Portfolio Expenses (Allocated 50/50 per Property)</td>
                        <td class="px-5 py-2.5 text-right text-amber-800 bg-indigo-50/20"><?= FinancialCurrencyFormatter::formatCop($sAll->allocatedSharedExpenses) ?> (100%)</td>
                        <td class="px-5 py-2.5 text-right text-amber-800"><?= FinancialCurrencyFormatter::formatCop($s1606->allocatedSharedExpenses) ?> (50%)</td>
                        <td class="px-5 py-2.5 text-right text-amber-800"><?= FinancialCurrencyFormatter::formatCop($s1707->allocatedSharedExpenses) ?> (50%)</td>
                    </tr>
                    <tr data-matrix-row="total-expenses" class="font-bold text-rose-700">
                        <td class="px-5 py-2.5">Total Operational Expenses</td>
                        <td class="px-5 py-2.5 text-right bg-indigo-50/20">- <?= FinancialCurrencyFormatter::formatCop($sAll->totalExpenses) ?></td>
                        <td class="px-5 py-2.5 text-right">- <?= FinancialCurrencyFormatter::formatCop($s1606->totalExpenses) ?></td>
                        <td class="px-5 py-2.5 text-right">- <?= FinancialCurrencyFormatter::formatCop($s1707->totalExpenses) ?></td>
                    </tr>
                    <tr data-matrix-row="noi" class="bg-emerald-50/80 font-extrabold text-emerald-900 text-sm">
                        <td class="px-5 py-3.5">Net Operating Income (NOI &amp; Margin %)</td>
                        <td class="px-5 py-3.5 text-right"><?= FinancialCurrencyFormatter::formatCop($sAllNoi) ?> (<?= number_format($sAllNoiMargin, 1) ?>%)</td>
                        <td class="px-5 py-3.5 text-right"><?= FinancialCurrencyFormatter::formatCop($s1606Noi) ?> (<?= number_format($s1606NoiMargin, 1) ?>%)</td>
                        <td class="px-5 py-3.5 text-right"><?= FinancialCurrencyFormatter::formatCop($s1707Noi) ?> (<?= number_format($s1707NoiMargin, 1) ?>%)</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<!-- ROW 3: DIMENSIONAL BREAKDOWNS (Booking Source & Expense Category) -->
<div id="dimensional-breakdowns" class="grid grid-cols-1 lg:grid-cols-2 gap-4">
    <!-- Gross Revenue by Booking Source -->
    <div id="booking-source-breakdown-panel" class="bg-white rounded-xl border border-gray-200 p-5 shadow-2xs space-y-3">
        <div class="flex items-center justify-between">
            <h3 class="text-xs font-bold uppercase tracking-wider text-gray-700">Gross Revenue by Booking Source</h3>
            <span class="text-[11px] text-gray-500">Total: <?= FinancialCurrencyFormatter::formatCop($slice->grossRevenue) ?></span>
        </div>
        <div class="space-y-3.5 pt-1">
            <?php foreach (BookingSourceGroup::commercialCases() as $srcGroup):
                $srcItem = $slice->bySource[$srcGroup->value] ?? ['revenue' => 0.0, 'nights' => 0, 'count' => 0];
                $srcRev = (float) $srcItem['revenue'];
                $srcNights = (int) $srcItem['nights'];
                $srcPct = $slice->grossRevenue > 0.0
                    ? ($srcRev / $slice->grossRevenue) * 100.0
                    : 0.0;
            ?>
                <div data-booking-source-row="<?= htmlspecialchars($srcGroup->value, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="flex justify-between items-baseline text-xs mb-1 gap-2">
                        <span class="font-medium text-gray-700">
                            <?= htmlspecialchars($srcGroup->label(), ENT_QUOTES, 'UTF-8') ?>
                            <span class="text-gray-400 font-normal">(<?= $srcNights ?> <?= $srcNights === 1 ? 'night' : 'nights' ?>)</span>
                        </span>
                        <span class="font-bold text-gray-900 tabular-nums">
                            <?= FinancialCurrencyFormatter::formatCop($srcRev) ?> (<?= number_format($srcPct, 1) ?>%)
                        </span>
                    </div>
                    <div class="w-full h-2 bg-gray-100 rounded-full overflow-hidden">
                        <div class="h-full <?= htmlspecialchars($srcGroup->barClass(), ENT_QUOTES, 'UTF-8') ?>" style="width: <?= $srcRev > 0.0 ? max(3, (int) round($srcPct)) : 0 ?>%"></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Operational Expenses by Category (Sorted Descending Across 8 Canonical Categories) -->
    <div id="expense-category-breakdown-panel" class="bg-white rounded-xl border border-gray-200 p-5 shadow-2xs space-y-2.5">
        <div class="flex items-center justify-between">
            <h3 class="text-xs font-bold uppercase tracking-wider text-gray-700">Operational Expenses by Expense Category</h3>
            <span class="text-[11px] text-gray-500"><?= count($slice->allocatedExpenses) ?> recorded <?= count($slice->allocatedExpenses) === 1 ? 'entry' : 'entries' ?> &middot; <?= FinancialCurrencyFormatter::formatCop($slice->totalExpenses) ?></span>
        </div>
        <?php
        $sortedCategories = [];
        foreach (ExpenseCategory::cases() as $catCase) {
            $sortedCategories[$catCase->value] = (float) ($slice->byCategory[$catCase->value] ?? 0.0);
        }
        arsort($sortedCategories);
        ?>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
            <?php foreach ($sortedCategories as $catKey => $catAmount):
                $catEnum = ExpenseCategory::from($catKey);
                $pct = $slice->totalExpenses > 0.0 ? ($catAmount / $slice->totalExpenses) * 100.0 : 0.0;
            ?>
                <div data-expense-category-row="<?= htmlspecialchars($catEnum->value, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="flex justify-between items-baseline text-[11px] mb-0.5 gap-2">
                        <span class="font-medium <?= $catAmount > 0.0 ? 'text-gray-700' : 'text-gray-400' ?>"><?= htmlspecialchars($catEnum->label(), ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="font-bold <?= $catAmount > 0.0 ? 'text-gray-900' : 'text-gray-400' ?> tabular-nums"><?= FinancialCurrencyFormatter::formatCop($catAmount) ?> (<?= number_format($pct, 1) ?>%)</span>
                    </div>
                    <div class="w-full h-1.5 bg-gray-100 rounded-full overflow-hidden">
                        <div class="h-full <?= htmlspecialchars($catEnum->barClass(), ENT_QUOTES, 'UTF-8') ?>" style="width: <?= $catAmount > 0.0 ? max(3, (int) round($pct)) : 0 ?>%"></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- MONTHLY P&L TREND TABLE (Rendered on multi-month reporting windows) -->
<?php if ($report->isMultiMonth()):
    $maxMonthlyScale = 1.0;
    foreach ($report->monthlyTrends as $mItem) {
        $maxMonthlyScale = max($maxMonthlyScale, $mItem->grossRevenue, $mItem->totalExpenses);
    }
?>
    <div id="monthly-pnl-trend-table" class="bg-white rounded-xl border border-gray-200 shadow-2xs overflow-hidden">
        <div class="px-5 py-4 bg-gray-50 border-b border-gray-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
                <h2 class="text-sm font-bold text-gray-900">
                    Monthly P&amp;L Trend Table (<?= htmlspecialchars($periodLabel, ENT_QUOTES, 'UTF-8') ?>)
                </h2>
                <p class="text-xs text-gray-500">
                    Month-by-month accrual Gross Revenue, Operational Expenses, Net Operating Income, and capacity utilization across <?= count($report->monthlyTrends) ?> calendar months.
                </p>
            </div>
            <div class="flex items-center space-x-3 text-[11px] text-gray-600">
                <span class="inline-flex items-center"><span class="w-2.5 h-2.5 rounded-xs bg-emerald-500 mr-1.5"></span>Gross Revenue</span>
                <span class="inline-flex items-center"><span class="w-2.5 h-2.5 rounded-xs bg-rose-500 mr-1.5"></span>Operational Expenses</span>
            </div>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-xs tabular-nums">
                <thead class="bg-gray-100/80 text-[11px] font-bold uppercase text-gray-600">
                    <tr>
                        <th scope="col" class="px-4 py-3 text-left">Month</th>
                        <th scope="col" class="px-4 py-3 text-right">Available Nights</th>
                        <th scope="col" class="px-4 py-3 text-right">Occupied Nights</th>
                        <th scope="col" class="px-4 py-3 text-right">Occupancy %</th>
                        <th scope="col" class="px-4 py-3 text-right">Gross Revenue</th>
                        <th scope="col" class="px-4 py-3 text-right">Operational Expenses</th>
                        <th scope="col" class="px-4 py-3 text-right">Net Operating Income</th>
                        <th scope="col" class="px-4 py-3 text-right">NOI Margin %</th>
                        <th scope="col" class="px-4 py-3 text-left min-w-[160px]">Revenue vs. Expenses</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 bg-white">
                    <?php foreach ($report->monthlyTrends as $mSlice):
                        $mNoi = $isChannelScoped ? $mSlice->allSourcesNoi : $mSlice->noi;
                        $mNoiMargin = $isChannelScoped ? $mSlice->allSourcesNoiMarginPct : $mSlice->noiMarginPct;
                        $revBarWidth = $mSlice->grossRevenue > 0.0
                            ? max(3, (int) round(($mSlice->grossRevenue / $maxMonthlyScale) * 100.0))
                            : 0;
                        $expBarWidth = $mSlice->totalExpenses > 0.0
                            ? max(3, (int) round(($mSlice->totalExpenses / $maxMonthlyScale) * 100.0))
                            : 0;
                    ?>
                        <tr class="hover:bg-gray-50/80" data-trend-month="<?= htmlspecialchars($mSlice->periodLabel, ENT_QUOTES, 'UTF-8') ?>">
                            <td class="px-4 py-2.5 font-mono font-bold text-gray-900 whitespace-nowrap">
                                <?= htmlspecialchars($mSlice->periodLabel, ENT_QUOTES, 'UTF-8') ?>
                            </td>
                            <td class="px-4 py-2.5 text-right text-gray-700 whitespace-nowrap">
                                <?= $mSlice->availableNights ?>
                            </td>
                            <td class="px-4 py-2.5 text-right font-semibold text-gray-800 whitespace-nowrap">
                                <?= $mSlice->occupiedNights ?>
                            </td>
                            <td class="px-4 py-2.5 text-right font-semibold text-indigo-700 whitespace-nowrap">
                                <?= number_format($mSlice->occupancyPct, 1) ?>%
                            </td>
                            <td class="px-4 py-2.5 text-right font-semibold text-gray-900 whitespace-nowrap">
                                <?= FinancialCurrencyFormatter::formatCop($mSlice->grossRevenue) ?>
                            </td>
                            <td class="px-4 py-2.5 text-right font-medium text-rose-700 whitespace-nowrap">
                                <?= FinancialCurrencyFormatter::formatCop($mSlice->totalExpenses) ?>
                            </td>
                            <td class="px-4 py-2.5 text-right font-bold <?= $mNoi >= 0.0 ? 'text-emerald-700' : 'text-rose-700' ?> whitespace-nowrap">
                                <?= FinancialCurrencyFormatter::formatCop($mNoi) ?>
                            </td>
                            <td class="px-4 py-2.5 text-right font-semibold <?= $mNoi >= 0.0 ? 'text-emerald-700' : 'text-rose-700' ?> whitespace-nowrap">
                                <?= number_format($mNoiMargin, 1) ?>%
                            </td>
                            <td class="px-4 py-2.5">
                                <div class="space-y-1">
                                    <div class="w-full h-1.5 bg-gray-100 rounded-full overflow-hidden" title="Gross Revenue: <?= htmlspecialchars(FinancialCurrencyFormatter::formatCop($mSlice->grossRevenue), ENT_QUOTES, 'UTF-8') ?>">
                                        <div class="h-full bg-emerald-500 trend-revenue-bar" style="width: <?= $revBarWidth ?>%"></div>
                                    </div>
                                    <div class="w-full h-1.5 bg-gray-100 rounded-full overflow-hidden" title="Operational Expenses: <?= htmlspecialchars(FinancialCurrencyFormatter::formatCop($mSlice->totalExpenses), ENT_QUOTES, 'UTF-8') ?>">
                                        <div class="h-full bg-rose-500 trend-expense-bar" style="width: <?= $expBarWidth ?>%"></div>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot class="bg-gray-50 font-bold text-gray-900 border-t border-gray-200">
                    <tr>
                        <td class="px-4 py-3">Period Total</td>
                        <td class="px-4 py-3 text-right"><?= $slice->availableNights ?></td>
                        <td class="px-4 py-3 text-right"><?= $slice->occupiedNights ?></td>
                        <td class="px-4 py-3 text-right text-indigo-700"><?= number_format($slice->occupancyPct, 1) ?>%</td>
                        <td class="px-4 py-3 text-right"><?= FinancialCurrencyFormatter::formatCop($slice->grossRevenue) ?></td>
                        <td class="px-4 py-3 text-right text-rose-700"><?= FinancialCurrencyFormatter::formatCop($slice->totalExpenses) ?></td>
                        <td class="px-4 py-3 text-right <?= $displayedNoi >= 0.0 ? 'text-emerald-700' : 'text-rose-700' ?>"><?= FinancialCurrencyFormatter::formatCop($displayedNoi) ?></td>
                        <td class="px-4 py-3 text-right <?= $displayedNoi >= 0.0 ? 'text-emerald-700' : 'text-rose-700' ?>"><?= number_format($displayedNoiMarginPct, 1) ?>%</td>
                        <td class="px-4 py-3 text-[11px] text-gray-500 font-normal"><?= count($report->monthlyTrends) ?> months</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
<?php endif; ?>
