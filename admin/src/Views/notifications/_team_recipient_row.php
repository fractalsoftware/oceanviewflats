<?php
/**
 * @var array{
 *     id: int,
 *     name: string,
 *     email: string,
 *     role: string,
 *     role_badge_classes: string,
 *     is_active: bool,
 *     is_current_user: bool,
 *     has_editable_categories: bool,
 *     categories: list<array{
 *         value: string,
 *         label: string,
 *         short_label: string,
 *         eligible: bool,
 *         enabled: bool
 *     }>
 * } $member
 * @var string $csrfToken
 * @var string|null $inlineSuccess
 * @var string|null $inlineError
 */

$memberId = $member['id'];
$isActive = $member['is_active'];
$hasEditable = $member['has_editable_categories'];
$rowId = 'team-recipient-row-' . $memberId;
?>

<div id="<?= htmlspecialchars($rowId, ENT_QUOTES, 'UTF-8') ?>"
     data-team-recipient-id="<?= $memberId ?>"
     data-team-recipient-role="<?= htmlspecialchars($member['role'], ENT_QUOTES, 'UTF-8') ?>"
     data-team-recipient-active="<?= $isActive ? 'true' : 'false' ?>"
     class="p-4 sm:p-5 <?= $isActive ? 'bg-white' : 'bg-gray-50/75 opacity-80' ?>">

    <?php if (!empty($inlineSuccess)): ?>
        <div class="mb-3 p-2.5 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs flex items-center gap-2" role="status">
            <svg class="w-4 h-4 text-emerald-600 shrink-0" fill="currentColor" viewBox="0 0 20 20" aria-hidden="true">
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"></path>
            </svg>
            <span><?= htmlspecialchars($inlineSuccess, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
    <?php endif; ?>

    <?php if (!empty($inlineError)): ?>
        <div class="mb-3 p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-rose-800 text-xs flex items-center gap-2" role="alert">
            <svg class="w-4 h-4 text-rose-600 shrink-0" fill="currentColor" viewBox="0 0 20 20" aria-hidden="true">
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"></path>
            </svg>
            <span><?= htmlspecialchars($inlineError, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
    <?php endif; ?>

    <form method="POST"
          action="/notifications/team/<?= $memberId ?>/preferences"
          hx-post="/notifications/team/<?= $memberId ?>/preferences"
          hx-target="#<?= htmlspecialchars($rowId, ENT_QUOTES, 'UTF-8') ?>"
          hx-swap="outerHTML"
          class="space-y-3">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
            <!-- Admin User Identity & Badges -->
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-sm font-semibold text-gray-900">
                        <?= htmlspecialchars($member['name'] !== '' ? $member['name'] : ('Admin #' . $memberId), ENT_QUOTES, 'UTF-8') ?>
                    </span>
                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-2xs font-semibold <?= htmlspecialchars($member['role_badge_classes'], ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars($member['role'], ENT_QUOTES, 'UTF-8') ?>
                    </span>
                    <?php if ($isActive): ?>
                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-2xs font-medium bg-emerald-50 text-emerald-700 border border-emerald-200">
                            Active
                        </span>
                    <?php else: ?>
                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-2xs font-medium bg-gray-100 text-gray-600 border border-gray-200">
                            Inactive
                        </span>
                    <?php endif; ?>
                    <?php if ($member['is_current_user']): ?>
                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-2xs font-medium bg-indigo-50 text-indigo-700 border border-indigo-200">
                            You
                        </span>
                    <?php endif; ?>
                </div>
                <p class="text-xs text-gray-500 mt-0.5 truncate">
                    <?= htmlspecialchars($member['email'], ENT_QUOTES, 'UTF-8') ?>
                </p>
            </div>

            <!-- Action Button or Locked Indicator -->
            <div class="shrink-0">
                <?php if ($hasEditable): ?>
                    <button type="submit"
                            class="inline-flex items-center justify-center px-3 py-1.5 rounded-lg text-xs font-semibold text-white bg-indigo-600 hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-1 shadow-2xs transition cursor-pointer">
                        Save
                    </button>
                <?php elseif (!$isActive): ?>
                    <span class="inline-flex items-center px-2.5 py-1 rounded-md text-2xs font-medium bg-gray-100 text-gray-500 border border-gray-200">
                        Account Inactive &middot; Locked
                    </span>
                <?php else: ?>
                    <span class="inline-flex items-center px-2.5 py-1 rounded-md text-2xs font-medium bg-gray-100 text-gray-500 border border-gray-200">
                        Role Ceiling Locked
                    </span>
                <?php endif; ?>
            </div>
        </div>

        <!-- Role-Bounded Category Toggles -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-2.5 pt-1">
            <?php foreach ($member['categories'] as $cat): ?>
                <?php
                    $catValue = $cat['value'];
                    $inputId = 'team-pref-' . $memberId . '-' . $catValue;
                    $eligible = $cat['eligible'];
                    $enabled = $cat['enabled'];
                ?>
                <div class="flex items-center justify-between gap-2 px-3 py-2 rounded-lg border <?= $eligible ? 'bg-gray-50 border-gray-200' : 'bg-gray-50/50 border-gray-100 opacity-70' ?>"
                     data-team-category="<?= htmlspecialchars($catValue, ENT_QUOTES, 'UTF-8') ?>"
                     data-team-category-eligible="<?= $eligible ? 'true' : 'false' ?>">
                    <label for="<?= htmlspecialchars($inputId, ENT_QUOTES, 'UTF-8') ?>"
                           class="text-xs font-medium <?= $eligible ? 'text-gray-800 cursor-pointer' : 'text-gray-400' ?> leading-tight">
                        <?= htmlspecialchars($cat['short_label'], ENT_QUOTES, 'UTF-8') ?>
                        <?php if (!$eligible): ?>
                            <span class="block text-2xs font-normal text-gray-400">Locked</span>
                        <?php endif; ?>
                    </label>
                    <div class="shrink-0">
                        <?php if ($eligible): ?>
                            <input type="hidden"
                                   name="preferences[<?= htmlspecialchars($catValue, ENT_QUOTES, 'UTF-8') ?>]"
                                   value="0">
                            <input type="checkbox"
                                   id="<?= htmlspecialchars($inputId, ENT_QUOTES, 'UTF-8') ?>"
                                   name="preferences[<?= htmlspecialchars($catValue, ENT_QUOTES, 'UTF-8') ?>]"
                                   value="1"
                                   <?= $enabled ? 'checked' : '' ?>
                                   aria-label="<?= htmlspecialchars($member['name'] . ' - ' . $cat['label'], ENT_QUOTES, 'UTF-8') ?>"
                                   class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 cursor-pointer">
                        <?php else: ?>
                            <input type="checkbox"
                                   id="<?= htmlspecialchars($inputId, ENT_QUOTES, 'UTF-8') ?>"
                                   disabled
                                   aria-disabled="true"
                                   aria-label="<?= htmlspecialchars($member['name'] . ' - ' . $cat['label'] . ' locked', ENT_QUOTES, 'UTF-8') ?>"
                                   class="h-4 w-4 rounded border-gray-200 text-gray-300 bg-gray-100 cursor-not-allowed">
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </form>
</div>
