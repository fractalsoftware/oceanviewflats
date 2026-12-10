<?php
/**
 * Unified Tab-Aware HTMX Filter Toolbar Partial (#financial-report-filter-bar).
 *
 * Shared scope controls (Property, Time Period, and expandable Custom Date Range)
 * appear on every tab; trailing controls adapt cleanly to the active tab.
 *
 * @var array<string, string> $filters
 * @var bool $oob
 */

use OceanViewFlats\Domain\Finance\ExpenseCategory;
use OceanViewFlats\Domain\Finance\FinancialReportFilter;

$oobAttr = !empty($oob) ? ' hx-swap-oob="outerHTML"' : '';
$propertyId = (string) ($filters['property_id'] ?? 'all');
$period = (string) ($filters['period'] ?? 'this_month');
$dateFrom = (string) ($filters['date_from'] ?? '');
$dateTo = (string) ($filters['date_to'] ?? '');
$compare = (string) ($filters['compare'] ?? 'prev_period');
$source = (string) ($filters['source'] ?? 'all');
$category = (string) ($filters['category'] ?? 'all');
$activeTab = (string) ($filters['tab'] ?? FinancialReportFilter::DEFAULT_TAB);
$search = (string) ($filters['search'] ?? '');

$resetUrl = '/financial-report?' . http_build_query(['tab' => $activeTab]);
$resetUrlEscaped = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');
$resetButtonHtml = <<<HTML
<a href="{$resetUrlEscaped}"
   hx-get="{$resetUrlEscaped}"
   hx-target="#financial-report-content"
   hx-swap="outerHTML"
   hx-push-url="true"
   data-action="reset-financial-filters"
   title="Reset filters"
   aria-label="Reset filters"
   class="p-2 rounded-lg text-gray-400 hover:text-gray-700 hover:bg-gray-100 border border-gray-200 transition">
    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
    </svg>
</a>
HTML;

$sourceOptions = [
    'all' => 'All Booking Sources',
    'direct_online' => 'Direct Online (web)',
    'direct_manual' => 'Direct Manual (bank / cash / manual)',
    'airbnb' => 'External OTA — Airbnb',
];
$sourceOptionsHtml = '';
foreach ($sourceOptions as $optVal => $optLabel) {
    $selectedAttr = $source === $optVal ? ' selected' : '';
    $sourceOptionsHtml .= sprintf(
        '<option value="%s"%s>%s</option>',
        htmlspecialchars($optVal, ENT_QUOTES, 'UTF-8'),
        $selectedAttr,
        htmlspecialchars($optLabel, ENT_QUOTES, 'UTF-8')
    );
}
$sourceSelectHtml = '<select id="source-select" name="source" class="block w-full py-2 px-3 bg-gray-50 border border-gray-200 rounded-lg text-xs font-medium text-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:bg-white transition">'
    . $sourceOptionsHtml
    . '</select>';

$gridColsClass = $activeTab === 'legal' ? 'lg:grid-cols-2' : 'lg:grid-cols-4';
$isCustomPeriod = ($period === 'custom');
?>
<div id="financial-report-filter-bar" class="bg-white p-4 rounded-xl border border-gray-200 shadow-2xs"<?= $oobAttr ?>>
    <form id="financial-report-filter-form"
          action="/financial-report"
          method="GET"
          hx-get="/financial-report"
          hx-target="#financial-report-content"
          hx-swap="outerHTML"
          hx-push-url="true"
          hx-trigger="submit, change from:select, change from:input[type=date], keyup changed delay:300ms from:input[name=search], reservationUpdated from:body"
          class="space-y-3">

        <input type="hidden" name="tab" id="financial-report-tab-input" value="<?= htmlspecialchars($activeTab, ENT_QUOTES, 'UTF-8') ?>">

        <div class="grid grid-cols-1 sm:grid-cols-2 <?= $gridColsClass ?> gap-3 items-end">
            <!-- Shared Control 1: Property Filter -->
            <div>
                <label for="property-filter-select" class="block text-[11px] font-semibold text-gray-500 uppercase tracking-wider mb-1">Property</label>
                <select id="property-filter-select"
                        name="property_id"
                        class="block w-full py-2 px-3 bg-gray-50 border border-gray-200 rounded-lg text-xs font-medium text-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:bg-white transition">
                    <option value="all" <?= $propertyId === 'all' ? 'selected' : '' ?>>All Properties (Portfolio)</option>
                    <option value="1606" <?= $propertyId === '1606' ? 'selected' : '' ?>>Property 1606</option>
                    <option value="1707" <?= $propertyId === '1707' ? 'selected' : '' ?>>Property 1707</option>
                </select>
            </div>

            <!-- Shared Control 2: Time Period Preset (+ Reset on Legal tab) -->
            <div>
                <label for="period-select" class="block text-[11px] font-semibold text-gray-500 uppercase tracking-wider mb-1">Time Period</label>
                <div class="flex items-center space-x-1.5">
                    <select id="period-select"
                            name="period"
                            data-action="financial-period-change"
                            class="block w-full py-2 px-3 bg-gray-50 border border-gray-200 rounded-lg text-xs font-medium text-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:bg-white transition">
                        <option value="this_month" <?= $period === 'this_month' ? 'selected' : '' ?>>This Month</option>
                        <option value="last_month" <?= $period === 'last_month' ? 'selected' : '' ?>>Last Month</option>
                        <option value="this_quarter" <?= $period === 'this_quarter' ? 'selected' : '' ?>>This Quarter</option>
                        <option value="ytd" <?= $period === 'ytd' ? 'selected' : '' ?>>Year to Date (YTD)</option>
                        <option value="last_12_months" <?= $period === 'last_12_months' ? 'selected' : '' ?>>Last 12 Months</option>
                        <option value="last_year" <?= $period === 'last_year' ? 'selected' : '' ?>>Last Year</option>
                        <option value="custom" <?= $period === 'custom' ? 'selected' : '' ?>>Custom Date Range</option>
                    </select>
                    <?php if ($activeTab === 'legal'): ?>
                        <?= $resetButtonHtml ?>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($activeTab === 'overview'): ?>
                <!-- Overview Control 3: Compare Against -->
                <div>
                    <label for="compare-select" class="block text-[11px] font-semibold text-gray-500 uppercase tracking-wider mb-1">Compare Against</label>
                    <select id="compare-select"
                            name="compare"
                            class="block w-full py-2 px-3 bg-gray-50 border border-gray-200 rounded-lg text-xs font-medium text-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:bg-white transition">
                        <option value="prev_period" <?= $compare === 'prev_period' ? 'selected' : '' ?>>Previous Period</option>
                        <option value="yoy" <?= $compare === 'yoy' ? 'selected' : '' ?>>Previous Year (YoY)</option>
                    </select>
                </div>

                <!-- Overview Control 4: Booking Source & Reset -->
                <div>
                    <label for="source-select" class="block text-[11px] font-semibold text-gray-500 uppercase tracking-wider mb-1">Booking Source</label>
                    <div class="flex items-center space-x-1.5">
                        <?= $sourceSelectHtml ?>
                        <?= $resetButtonHtml ?>
                    </div>
                </div>
            <?php elseif ($activeTab === 'expenses'): ?>
                <!-- Expenses Control 3: Expense Category -->
                <div>
                    <label for="category-select" class="block text-[11px] font-semibold text-gray-500 uppercase tracking-wider mb-1">Expense Category</label>
                    <select id="category-select"
                            name="category"
                            class="block w-full py-2 px-3 bg-gray-50 border border-gray-200 rounded-lg text-xs font-medium text-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:bg-white transition">
                        <option value="all" <?= $category === 'all' ? 'selected' : '' ?>>All 8 Categories</option>
                        <?php foreach (ExpenseCategory::cases() as $catCase): ?>
                            <option value="<?= htmlspecialchars($catCase->value, ENT_QUOTES, 'UTF-8') ?>" <?= $category === $catCase->value ? 'selected' : '' ?>>
                                <?= htmlspecialchars($catCase->label(), ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Expenses Control 4: Search Ledger & Reset -->
                <div>
                    <label for="expense-search-input" class="block text-[11px] font-semibold text-gray-500 uppercase tracking-wider mb-1">Search Ledger</label>
                    <div class="flex items-center space-x-1.5">
                        <input type="text"
                               id="expense-search-input"
                               name="search"
                               value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"
                               placeholder="Search by expense UID (exp_*), title, vendor, invoice ref, or Reservation UID..."
                               class="block w-full py-2 px-3 bg-gray-50 border border-gray-200 rounded-lg text-xs text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:bg-white transition" />
                        <?= $resetButtonHtml ?>
                    </div>
                </div>
            <?php elseif ($activeTab === 'reservations'): ?>
                <!-- Reservations Control 3: Booking Source -->
                <div>
                    <label for="source-select" class="block text-[11px] font-semibold text-gray-500 uppercase tracking-wider mb-1">Booking Source</label>
                    <?= $sourceSelectHtml ?>
                </div>

                <!-- Reservations Control 4: Search Reservations & Reset -->
                <div>
                    <label for="reservation-search-input" class="block text-[11px] font-semibold text-gray-500 uppercase tracking-wider mb-1">Search Reservations</label>
                    <div class="flex items-center space-x-1.5">
                        <input type="text"
                               id="reservation-search-input"
                               name="search"
                               value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"
                               placeholder="Search by Reservation UID, Primary Guest, Property, or Booking Source..."
                               class="block w-full py-2 px-3 bg-gray-50 border border-gray-200 rounded-lg text-xs text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:bg-white transition" />
                        <?= $resetButtonHtml ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- Expandable Custom Date Range Row (visible only when Custom Date Range is selected) -->
        <div id="custom-date-range-fields" class="<?= $isCustomPeriod ? 'grid ' : 'hidden grid ' ?>grid-cols-1 sm:grid-cols-2 gap-3 pt-2 border-t border-gray-100 items-end">
            <div>
                <label for="date-from-input" class="block text-[11px] font-semibold text-gray-500 uppercase tracking-wider mb-1">From Date (Custom)</label>
                <input type="date"
                       id="date-from-input"
                       name="date_from"
                       value="<?= htmlspecialchars($dateFrom, ENT_QUOTES, 'UTF-8') ?>"
                       data-action="financial-custom-date"
                       class="block w-full py-1.5 px-3 bg-gray-50 border border-gray-200 rounded-lg text-xs font-medium text-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:bg-white transition" />
            </div>
            <div>
                <label for="date-to-input" class="block text-[11px] font-semibold text-gray-500 uppercase tracking-wider mb-1">To Date (Custom)</label>
                <input type="date"
                       id="date-to-input"
                       name="date_to"
                       value="<?= htmlspecialchars($dateTo, ENT_QUOTES, 'UTF-8') ?>"
                       data-action="financial-custom-date"
                       class="block w-full py-1.5 px-3 bg-gray-50 border border-gray-200 rounded-lg text-xs font-medium text-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:bg-white transition" />
            </div>
        </div>
    </form>
</div>
