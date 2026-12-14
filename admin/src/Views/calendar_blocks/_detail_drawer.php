<?php
/**
 * Slide-over Maintenance Block Detail Drawer Partial (ADR 0006).
 *
 * Rendered into #drawer-container via GET /calendar-blocks/{id} (or /calendar/blocks/{id}).
 * Enforces RBAC:
 * - viewer: read-only metadata only
 * - manager / admin / superadmin: Release Hold on active/upcoming holds, or disabled
 *   "Locked — Concluded" indicator on past concluded blocks.
 *
 * @var \OceanViewFlats\Domain\Reservation\MaintenanceBlock $block
 * @var int $nights
 * @var bool $isConcluded
 * @var bool $isActive
 * @var bool $canManage
 * @var string $csrfToken
 * @var string $returnContext
 */

$blockId = (int) ($block->id ?? 0);
$propertyId = $block->propertyId;
$propertyBadgeClass = $propertyId === '1606'
    ? 'bg-sky-100 text-sky-800 border border-sky-200'
    : 'bg-purple-100 text-purple-800 border border-purple-200';
$creatorName = trim((string) ($block->createdByName ?? ''));
if ($creatorName === '') {
    $creatorName = 'Admin';
}

$createdAtFormatted = 'Recorded';
if ($block->createdAt !== null) {
    $createdAtFormatted = $block->createdAt->format('M j, Y \a\t g:i A');
}

$startFormatted = $block->startDate;
$endFormatted = $block->endDate;
try {
    $startFormatted = (new \DateTimeImmutable($block->startDate))->format('M j, Y');
    $endFormatted = (new \DateTimeImmutable($block->endDate))->format('M j, Y');
} catch (\Throwable) {
    // Retain ISO dates on fallback
}

$nightLabel = $nights === 1 ? 'Night' : 'Nights';
$releaseVals = json_encode(
    [
        'csrf_token' => $csrfToken,
        'return_context' => $returnContext,
    ],
    JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
);
?>

<div id="calendar-block-detail-drawer"
     data-maintenance-block-drawer="true"
     data-block-id="<?= $blockId ?>"
     class="fixed inset-0 z-40 overflow-hidden"
     aria-labelledby="maintenance-block-drawer-title"
     role="dialog"
     aria-modal="true">
    <!-- Backdrop -->
    <div class="fixed inset-0 bg-gray-900/50 backdrop-blur-xs transition-opacity duration-300 cursor-pointer"
         data-action="close-calendar-block-drawer"
         aria-hidden="true"></div>

    <div class="fixed inset-y-0 right-0 max-w-full flex pl-10">
        <div class="w-screen max-w-md bg-white shadow-2xl flex flex-col transform transition ease-in-out duration-300">

            <!-- Drawer Header -->
            <div class="px-6 py-5 bg-stone-50 border-b border-gray-200 flex items-start justify-between gap-4">
                <div>
                    <div class="flex items-center flex-wrap gap-2">
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold <?= $propertyBadgeClass ?>">
                            Property <?= htmlspecialchars($propertyId, ENT_QUOTES, 'UTF-8') ?>
                        </span>
                        <?php if ($isConcluded): ?>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-slate-100 text-slate-700 border border-slate-200">
                                Concluded
                            </span>
                        <?php elseif ($isActive): ?>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800 border border-amber-200">
                                <span class="w-1.5 h-1.5 mr-1.5 bg-amber-500 rounded-full" aria-hidden="true"></span>
                                Active Hold
                            </span>
                        <?php else: ?>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-sky-100 text-sky-800 border border-sky-200">
                                Upcoming Hold
                            </span>
                        <?php endif; ?>
                    </div>
                    <h2 class="text-lg font-bold text-gray-900 mt-1.5" id="maintenance-block-drawer-title">
                        Maintenance Block
                    </h2>
                    <p class="text-xs font-mono text-gray-500 mt-0.5">
                        Hold #<?= $blockId ?>
                    </p>
                </div>

                <button type="button"
                        data-action="close-calendar-block-drawer"
                        class="rounded-lg p-2 text-gray-400 hover:text-gray-600 hover:bg-gray-100 transition cursor-pointer">
                    <span class="sr-only">Close Maintenance Block drawer</span>
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>

            <!-- Drawer Scrollable Body -->
            <div class="flex-1 overflow-y-auto px-6 py-6 space-y-5">

                <!-- Stay / Hold Window -->
                <div class="rounded-xl border border-amber-200/80 bg-amber-50/50 p-4 space-y-3">
                    <div class="flex items-center justify-between">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-amber-800">Blocked Date Window</span>
                        <span class="inline-flex items-center px-2 py-0.5 rounded-md text-xs font-bold bg-amber-100 text-amber-900">
                            <?= $nights ?> <?= $nightLabel ?>
                        </span>
                    </div>
                    <div class="grid grid-cols-2 gap-3 text-xs">
                        <div class="bg-white rounded-lg border border-amber-200/70 p-2.5">
                            <span class="block text-[10px] font-bold uppercase tracking-wider text-gray-400">Start Date</span>
                            <span class="block font-bold text-gray-900 mt-0.5"><?= htmlspecialchars($startFormatted, ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="block font-mono text-[11px] text-gray-500"><?= htmlspecialchars($block->startDate, ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <div class="bg-white rounded-lg border border-amber-200/70 p-2.5">
                            <span class="block text-[10px] font-bold uppercase tracking-wider text-gray-400">End Date (Release)</span>
                            <span class="block font-bold text-gray-900 mt-0.5"><?= htmlspecialchars($endFormatted, ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="block font-mono text-[11px] text-gray-500"><?= htmlspecialchars($block->endDate, ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                    </div>
                    <p class="text-[11px] text-amber-800/90 leading-relaxed">
                        Half-open Night interval: the Property becomes available for Guest Check-in Date on the afternoon of <?= htmlspecialchars($block->endDate, ENT_QUOTES, 'UTF-8') ?>.
                    </p>
                </div>

                <!-- Operational Reason -->
                <div class="space-y-1.5">
                    <h3 class="text-[11px] font-bold uppercase tracking-wider text-gray-400">Operational Reason</h3>
                    <div class="rounded-xl border border-gray-200 bg-gray-50/70 p-4 text-sm text-gray-900 font-medium leading-relaxed">
                        <?= htmlspecialchars($block->reason, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                    <p class="text-[11px] text-gray-500">
                        Internal administrative note — never exported to external Outbound Feeds (ADR 0006).
                    </p>
                </div>

                <!-- Audit Attribution Metadata -->
                <div class="rounded-xl border border-gray-200 bg-white divide-y divide-gray-100 text-xs">
                    <div class="px-4 py-3 flex items-center justify-between gap-4">
                        <span class="text-gray-500 font-medium">Property</span>
                        <span class="font-semibold text-gray-900">Property <?= htmlspecialchars($propertyId, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <div class="px-4 py-3 flex items-center justify-between gap-4">
                        <span class="text-gray-500 font-medium">Created By</span>
                        <span class="font-semibold text-gray-900"><?= htmlspecialchars($creatorName, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <div class="px-4 py-3 flex items-center justify-between gap-4">
                        <span class="text-gray-500 font-medium">Created At</span>
                        <span class="font-medium text-gray-700"><?= htmlspecialchars($createdAtFormatted, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                </div>

                <?php if ($isConcluded): ?>
                    <div class="rounded-xl border border-slate-200 bg-slate-50 p-3.5 text-xs text-slate-700 flex items-start gap-2.5">
                        <svg class="w-4 h-4 text-slate-500 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                        </svg>
                        <span>Concluded historical Maintenance Blocks are permanently locked for audit integrity per ADR 0006.</span>
                    </div>
                <?php endif; ?>

            </div>

            <!-- Drawer Footer -->
            <div class="px-6 py-4 bg-gray-50 border-t border-gray-200 flex items-center justify-between gap-3">
                <?php if ($canManage): ?>
                    <?php if ($isConcluded): ?>
                        <button type="button"
                                disabled
                                aria-disabled="true"
                                data-block-locked="true"
                                title="Concluded historical Maintenance Blocks cannot be released (ADR 0006)."
                                class="inline-flex items-center px-3.5 py-2 text-xs font-semibold text-gray-500 bg-gray-100 border border-gray-200 rounded-lg cursor-not-allowed">
                            <svg class="w-3.5 h-3.5 mr-1.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                            </svg>
                            Locked &mdash; Concluded
                        </button>
                    <?php else: ?>
                        <button type="button"
                                data-block-release-button="true"
                                hx-post="/calendar-blocks/<?= $blockId ?>/release"
                                hx-vals="<?= htmlspecialchars((string) $releaseVals, ENT_QUOTES, 'UTF-8') ?>"
                                hx-target="#drawer-container"
                                hx-swap="innerHTML"
                                hx-confirm="Are you sure you want to release this Maintenance Block? The dates will immediately become available for direct reservations and Channel Sync."
                                class="inline-flex items-center px-3.5 py-2 text-xs font-semibold text-white bg-rose-600 hover:bg-rose-700 rounded-lg shadow-2xs transition cursor-pointer">
                            <svg class="w-3.5 h-3.5 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                            </svg>
                            Release Hold
                        </button>
                    <?php endif; ?>
                <?php else: ?>
                    <span class="text-[11px] font-medium text-gray-500" data-block-readonly="true">Read-only inspection</span>
                <?php endif; ?>

                <button type="button"
                        data-action="close-calendar-block-drawer"
                        class="px-3.5 py-2 text-xs font-semibold text-gray-700 bg-white border border-gray-300 hover:bg-gray-50 rounded-lg shadow-2xs transition cursor-pointer">
                    Close
                </button>
            </div>

        </div>
    </div>
</div>
