<?php
/**
 * Financial Report Tab 2: Operational Expenses Ledger.
 *
 * Intentionally omits the $0 COP External Reservation (Airbnb) warning banner.
 *
 * @var \OceanViewFlats\Domain\Finance\FinancialReportSlice $slice
 * @var array<string, string> $filters
 * @var array<string, string> $activeQueryParams
 * @var string $csrfToken
 */

use OceanViewFlats\Admin\Views\FinancialCurrencyFormatter;
use OceanViewFlats\Domain\Finance\ExpenseCategory;
use OceanViewFlats\Domain\Finance\FinancialReportFilter;

$propertyFilter = (string) ($filters['property_id'] ?? 'all');
$categoryFilter = (string) ($filters['category'] ?? 'all');
$isSingleProperty = in_array($propertyFilter, ['1606', '1707'], true);
$matchingCount = count($slice->allocatedExpenses);
$selectedCategoryEnum = $categoryFilter !== 'all' ? ExpenseCategory::tryFrom($categoryFilter) : null;
$categoryScopeLabel = $selectedCategoryEnum !== null ? $selectedCategoryEnum->label() : 'All 8 Categories';
$modalFilterQuery = http_build_query($activeQueryParams);
?>

<!-- COMPACT 3-CARD FILTERED EXPENSE SUMMARY STRIP -->
<div id="expenses-summary-strip" class="grid grid-cols-1 md:grid-cols-3 gap-4">
    <div id="expenses-summary-total" class="bg-white rounded-xl border border-gray-200 p-4 shadow-2xs">
        <div class="flex items-center justify-between gap-2">
            <span class="text-[11px] font-bold uppercase tracking-wider text-gray-500">Filtered Total Operational Expenses</span>
            <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-indigo-50 text-indigo-700">
                <?= $matchingCount ?> matching <?= $matchingCount === 1 ? 'entry' : 'entries' ?>
            </span>
        </div>
        <div class="text-xl font-extrabold text-gray-900 mt-1.5 tabular-nums">
            <?= FinancialCurrencyFormatter::formatCop($slice->totalExpenses) ?>
        </div>
        <div class="text-[11px] text-gray-500 mt-1">
            <?= htmlspecialchars($categoryScopeLabel, ENT_QUOTES, 'UTF-8') ?> &middot; <?= htmlspecialchars($slice->periodLabel, ENT_QUOTES, 'UTF-8') ?>
        </div>
    </div>

    <div id="expenses-summary-direct" class="bg-white rounded-xl border border-gray-200 p-4 shadow-2xs">
        <span class="text-[11px] font-bold uppercase tracking-wider text-gray-500 block">Direct Property Expenses</span>
        <div class="text-xl font-extrabold text-gray-900 mt-1.5 tabular-nums">
            <?= FinancialCurrencyFormatter::formatCop($slice->directExpenses) ?>
        </div>
        <div class="text-[11px] text-gray-500 mt-1">
            100% directly assigned to <?= $isSingleProperty ? 'Property ' . htmlspecialchars($propertyFilter, ENT_QUOTES, 'UTF-8') : 'Properties 1606 &amp; 1707' ?>
        </div>
    </div>

    <div id="expenses-summary-shared" class="bg-white rounded-xl border border-gray-200 p-4 shadow-2xs">
        <span class="text-[11px] font-bold uppercase tracking-wider text-gray-500 block">
            <?= $isSingleProperty ? 'Allocated Shared Expenses (50%)' : 'Shared Portfolio Pool (100%)' ?>
        </span>
        <div class="text-xl font-extrabold text-amber-700 mt-1.5 tabular-nums">
            <?= FinancialCurrencyFormatter::formatCop($slice->allocatedSharedExpenses) ?>
        </div>
        <div class="text-[11px] text-gray-500 mt-1 tabular-nums">
            <?php if ($isSingleProperty && $slice->rawSharedExpenses > 0.0): ?>
                50% of <?= FinancialCurrencyFormatter::formatCop($slice->rawSharedExpenses) ?> shared pool
            <?php elseif ($isSingleProperty): ?>
                50/50 split of shared portfolio expenses
            <?php else: ?>
                100% of shared portfolio expenses across 1606 &amp; 1707
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="bg-white rounded-xl border border-gray-200 shadow-2xs overflow-hidden">
    <div class="px-5 py-3.5 border-b border-gray-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2 bg-gray-50/60">
        <div>
            <h2 class="text-sm font-bold text-gray-900">
                Operational Expenses Ledger (<?= count($slice->allocatedExpenses) ?>)
            </h2>
            <p class="text-xs text-gray-500">
                Recorded costs in Settlement Currency (COP) for <?= htmlspecialchars($slice->periodStart, ENT_QUOTES, 'UTF-8') ?> &rarr; <?= htmlspecialchars($slice->periodEnd, ENT_QUOTES, 'UTF-8') ?>.
            </p>
        </div>
        <span class="text-xs text-gray-500">
            Click <strong>Duplicate</strong> on any expense row to pre-fill recurring monthly bills.
        </span>
    </div>

    <?php if (empty($slice->allocatedExpenses)): ?>
        <div class="p-8 text-center text-xs text-gray-500">
            No Operational Expenses match the current filter criteria.
        </div>
    <?php else: ?>
        <div class="overflow-x-auto" id="operational-expenses-ledger-panel">
            <table class="min-w-full divide-y divide-gray-200 text-xs">
                <thead class="bg-gray-50 text-[11px] font-semibold text-gray-500 uppercase tracking-wider">
                    <tr>
                        <th scope="col" class="px-4 py-3 text-left">Date</th>
                        <th scope="col" class="px-4 py-3 text-left">Property</th>
                        <th scope="col" class="px-4 py-3 text-left">Category</th>
                        <th scope="col" class="px-4 py-3 text-left">Title &amp; Vendor</th>
                        <th scope="col" class="px-4 py-3 text-left">Ref / Linked Stay</th>
                        <th scope="col" class="px-4 py-3 text-right">Amount (COP)</th>
                        <th scope="col" class="px-4 py-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 bg-white">
                    <?php foreach ($slice->allocatedExpenses as $allocatedRow):
                        $expense = $allocatedRow->expense;
                        $expId = (int) $expense->id;
                        $allocatedAmount = $allocatedRow->allocatedAmount;
                    ?>
                        <tr class="hover:bg-gray-50/80" data-expense-uid="<?= htmlspecialchars($expense->expenseUid, ENT_QUOTES, 'UTF-8') ?>">
                            <td class="px-4 py-3 whitespace-nowrap font-mono text-gray-600">
                                <div><?= htmlspecialchars($expense->expenseDate, ENT_QUOTES, 'UTF-8') ?></div>
                                <div class="text-[10px] text-gray-400"><?= htmlspecialchars($expense->expenseUid, ENT_QUOTES, 'UTF-8') ?></div>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <?php if ($expense->propertyId === 'shared'): ?>
                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-semibold bg-amber-50 text-amber-800 border border-amber-200">
                                        Shared (<?= $allocatedRow->isSharedAllocatedHalf() ? '50% Alloc' : 'Portfolio' ?>)
                                    </span>
                                <?php else: ?>
                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-semibold bg-gray-100 text-gray-800">
                                        Prop <?= htmlspecialchars($expense->propertyId, ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="inline-flex items-center px-2 py-0.5 rounded border text-[11px] font-medium <?= htmlspecialchars($expense->category->badgeClass(), ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($expense->category->label(), ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </td>
                            <td class="px-4 py-3">
                                <div class="font-semibold text-gray-900"><?= htmlspecialchars($expense->title, ENT_QUOTES, 'UTF-8') ?></div>
                                <?php if ($expense->vendorName !== null): ?>
                                    <div class="text-[11px] text-gray-500"><?= htmlspecialchars($expense->vendorName, ENT_QUOTES, 'UTF-8') ?></div>
                                <?php endif; ?>
                                <?php if ($expense->notes !== null): ?>
                                    <div class="text-[11px] text-gray-400 italic mt-0.5"><?= htmlspecialchars($expense->notes, ENT_QUOTES, 'UTF-8') ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <?php if ($expense->referenceCode !== null): ?>
                                    <span class="font-mono text-[11px] text-gray-600 bg-gray-100 px-1.5 py-0.5 rounded">
                                        <?= htmlspecialchars($expense->referenceCode, ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                <?php else: ?>
                                    <span class="text-gray-300">&mdash;</span>
                                <?php endif; ?>
                                <?php if ($expense->reservationUid !== null): ?>
                                    <div class="mt-1">
                                        <a href="/reservations?search=<?= urlencode($expense->reservationUid) ?>"
                                           class="font-mono text-[10px] text-indigo-700 bg-indigo-50 px-1.5 py-0.5 rounded border border-indigo-200 hover:underline">
                                            Stay: <?= htmlspecialchars($expense->reservationUid, ENT_QUOTES, 'UTF-8') ?>
                                        </a>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-right tabular-nums">
                                <div class="font-bold text-gray-900"><?= FinancialCurrencyFormatter::formatCop($allocatedAmount) ?></div>
                                <?php if ($allocatedRow->isSharedAllocatedHalf()): ?>
                                    <div class="text-[10px] text-amber-700">50% of <?= FinancialCurrencyFormatter::formatCop($expense->amount) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-right space-x-1.5">
                                <button type="button"
                                        hx-get="/financial-report/expenses/new?duplicate_from=<?= $expId ?><?= $modalFilterQuery !== '' ? '&amp;' . htmlspecialchars($modalFilterQuery, ENT_QUOTES, 'UTF-8') : '' ?>"
                                        hx-target="#modal-container"
                                        hx-swap="innerHTML"
                                        class="px-2 py-1 rounded bg-indigo-50 hover:bg-indigo-100 text-indigo-700 font-semibold text-[11px] cursor-pointer"
                                        title="Duplicate for new month">
                                    Duplicate
                                </button>
                                <button type="button"
                                        hx-get="/financial-report/expenses/<?= $expId ?>/edit<?= $modalFilterQuery !== '' ? '?' . htmlspecialchars($modalFilterQuery, ENT_QUOTES, 'UTF-8') : '' ?>"
                                        hx-target="#modal-container"
                                        hx-swap="innerHTML"
                                        class="px-2 py-1 rounded bg-gray-100 hover:bg-gray-200 text-gray-700 font-medium text-[11px] cursor-pointer">
                                    Edit
                                </button>
                                <button type="button"
                                        hx-post="/financial-report/expenses/<?= $expId ?>/delete"
                                        hx-vals='<?= htmlspecialchars((string) json_encode([
                                            'csrf_token' => $csrfToken,
                                            'current_property_id' => $filters['property_id'] ?? 'all',
                                            'current_period' => $filters['period'] ?? 'this_month',
                                            'current_date_from' => $filters['date_from'] ?? '',
                                            'current_date_to' => $filters['date_to'] ?? '',
                                            'current_compare' => $filters['compare'] ?? 'prev_period',
                                            'current_source' => $filters['source'] ?? 'all',
                                            'current_category' => $filters['category'] ?? 'all',
                                            'current_tab' => $filters['tab'] ?? FinancialReportFilter::DEFAULT_TAB,
                                            'current_search' => $filters['search'] ?? '',
                                        ], JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8') ?>'
                                        hx-target="#financial-report-content"
                                        hx-swap="outerHTML"
                                        hx-confirm="Are you sure you want to delete this operational expense? This action will be recorded in the Audit Log."
                                        class="px-2 py-1 rounded bg-rose-50 hover:bg-rose-100 text-rose-700 font-medium text-[11px] cursor-pointer">
                                    Delete
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
