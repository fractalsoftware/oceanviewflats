<?php
/**
 * @var list<string> $memberRowHtmlList
 * @var int $totalMembers
 * @var int $activeMembers
 * @var int $inactiveMembers
 */
?>

<section id="team-recipients-section"
         data-privileged-panel="team-recipients"
         class="bg-white p-5 sm:p-6 rounded-xl border border-gray-200 shadow-2xs"
         aria-labelledby="team-recipients-heading">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
        <div>
            <h2 id="team-recipients-heading" class="text-base font-semibold text-gray-900">
                Team Recipients
            </h2>
            <p class="text-xs text-gray-500 mt-0.5">
                Manage notification subscriptions across all Admin Users. Toggles are strictly bounded by each user&apos;s role ceiling and active account status; every update is recorded in the Audit Log.
            </p>
        </div>
        <div class="flex items-center gap-2 shrink-0">
            <span class="inline-flex items-center px-2.5 py-1 rounded-lg text-xs font-medium bg-emerald-50 text-emerald-700 border border-emerald-200">
                <?= $activeMembers ?> Active
            </span>
            <?php if ($inactiveMembers > 0): ?>
                <span class="inline-flex items-center px-2.5 py-1 rounded-lg text-xs font-medium bg-gray-100 text-gray-600 border border-gray-200">
                    <?= $inactiveMembers ?> Inactive
                </span>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($totalMembers === 0): ?>
        <div class="p-8 text-center rounded-xl border border-gray-200 bg-gray-50">
            <p class="text-sm font-medium text-gray-700">No Admin Users found.</p>
            <p class="text-xs text-gray-500 mt-1">Provision operators via CLI to configure team notification recipients.</p>
        </div>
    <?php else: ?>
        <div id="team-recipients-list" class="divide-y divide-gray-100 border border-gray-200 rounded-xl overflow-hidden bg-white">
            <?php foreach ($memberRowHtmlList as $rowHtml): ?>
                <?= $rowHtml ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
