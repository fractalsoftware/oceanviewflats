<?php
/**
 * Master Financial Report & Operational Expense Management View.
 *
 * @var string $headerActionsHtml
 * @var string $tabNavHtml
 * @var string $filterBarHtml
 * @var string $reportContentHtml
 */
?>

<div class="space-y-6">

    <!-- Page Header & Primary Actions -->
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div>
            <div class="flex items-center space-x-2.5">
                <h1 class="text-2xl font-bold text-gray-900 tracking-tight">Financial Report</h1>
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-indigo-50 text-indigo-700 border border-indigo-200">
                    Settlement Currency: COP
                </span>
            </div>
            <p class="text-xs text-gray-500 mt-1">
                Accrual-prorated Gross Revenue, Operational Expenses (with 50/50 shared portfolio allocation), Net Operating Income, and hospitality KPIs.
            </p>
        </div>
        <?= $headerActionsHtml ?>
    </div>

    <!-- Top-Level 4-Tab Workspace Navigation -->
    <?= $tabNavHtml ?>

    <!-- Unified Tab-Aware HTMX Filter Toolbar -->
    <?= $filterBarHtml ?>

    <!-- Main Financial Report Content Container -->
    <?= $reportContentHtml ?>

</div>

<!-- Modal Container for HTMX Expense CRUD -->
<div id="modal-container"></div>

<!-- Drawer Container for Reservation Inspection -->
<div id="drawer-container"></div>
