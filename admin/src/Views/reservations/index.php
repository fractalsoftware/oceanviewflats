<?php
/**
 * @var string $workspaceHtml
 * @var string|null $drawerHtml
 * @var string|null $modalHtml
 * @var string $activeView
 * @var array<string, mixed> $filters
 * @var array<string, mixed> $currentUser
 */
$userRole = \OceanViewFlats\Admin\Auth\AdminRole::tryFrom((string) ($currentUser['role'] ?? ''));
$canManage = $userRole !== null && $userRole->canManage();
?>

<div class="space-y-6">

    <!-- Page Title & Header Bar -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 tracking-tight">Reservations Management</h1>
            <p class="text-xs text-gray-500 mt-1">
                Monitor reservations, inspect guest registries, and verify access fulfillment across all properties.
            </p>
        </div>
        <div class="flex items-center space-x-3">
            <button type="button"
                    hx-get="/reservations/new"
                    hx-target="#modal-container"
                    hx-swap="innerHTML"
                    class="inline-flex items-center px-3.5 py-2 border border-transparent text-xs font-semibold rounded-lg shadow-2xs text-white bg-indigo-600 hover:bg-indigo-700 transition cursor-pointer">
                <svg class="w-4 h-4 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                </svg>
                + New Reservation
            </button>
            <span class="inline-flex items-center text-xs text-gray-500 bg-white border border-gray-200 px-3 py-1.5 rounded-lg shadow-2xs">
                <span class="w-2 h-2 rounded-full bg-emerald-500 mr-2"></span> Real-time Sync Active
            </span>
        </div>
    </div>

    <!-- Reservations Workspace (View Switcher + Active Calendar or List View) -->
    <?= $workspaceHtml ?>

    <!-- Viewport-Fixed Non-Clipping Reservation Calendar Hover Popover -->
    <div id="calendar-popover"
         class="fixed pointer-events-none hidden z-50 bg-slate-900 text-white rounded-lg shadow-xl p-3 text-xs w-72 max-w-sm border border-slate-700/60 leading-relaxed transition-opacity duration-150"
         role="tooltip"
         aria-hidden="true">
    </div>

    <?php if ($canManage): ?>
        <!-- Viewport-Fixed Contextual Action Popover for Vacant-Night Selection (MANAGER+ only) -->
        <div id="calendar-selection-popover"
             data-calendar-selection-popover="true"
             class="fixed hidden z-50 bg-white text-gray-900 rounded-xl shadow-2xl border border-gray-200 p-3 w-64 text-xs"
             role="dialog"
             aria-label="Create from selected Nights"
             aria-hidden="true">
        </div>
    <?php endif; ?>

    <!-- Slide-over Detail Drawer Container (z-40) -->
    <div id="drawer-container">
        <?= $drawerHtml ?? '' ?>
    </div>

    <!-- Modal Container (z-50) -->
    <div id="modal-container"><?= $modalHtml ?? '' ?></div>

</div>
