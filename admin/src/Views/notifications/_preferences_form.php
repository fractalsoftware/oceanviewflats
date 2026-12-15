<?php
/**
 * @var list<array{
 *     value: string,
 *     label: string,
 *     description: string,
 *     cadence: string,
 *     eligible_roles_label: string,
 *     privileged_only: bool,
 *     eligible: bool,
 *     enabled: bool
 * }> $categoryRows
 * @var bool $hasEditableCategories
 * @var string $effectiveRole
 * @var bool $isActive
 * @var string $csrfToken
 * @var string|null $inlineSuccess
 * @var string|null $inlineError
 */
?>

<?php if (!empty($inlineSuccess)): ?>
    <div class="mb-4 p-3.5 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-sm flex items-center gap-2.5" role="status">
        <svg class="w-4 h-4 text-emerald-600 shrink-0" fill="currentColor" viewBox="0 0 20 20" aria-hidden="true">
            <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"></path>
        </svg>
        <span><?= htmlspecialchars($inlineSuccess, ENT_QUOTES, 'UTF-8') ?></span>
    </div>
<?php endif; ?>

<?php if (!empty($inlineError)): ?>
    <div class="mb-4 p-3.5 rounded-lg bg-rose-50 border border-rose-200 text-rose-800 text-sm flex items-center gap-2.5" role="alert">
        <svg class="w-4 h-4 text-rose-600 shrink-0" fill="currentColor" viewBox="0 0 20 20" aria-hidden="true">
            <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"></path>
        </svg>
        <span><?= htmlspecialchars($inlineError, ENT_QUOTES, 'UTF-8') ?></span>
    </div>
<?php endif; ?>

<?php if (!$isActive): ?>
    <div class="mb-5 p-4 rounded-lg bg-rose-50 border border-rose-200 text-rose-800 text-sm" role="alert">
        <p class="font-semibold">Account Inactive</p>
        <p class="text-xs mt-1">
            Your Admin User account is currently inactive, so all Admin Notifications are disabled and preferences are locked.
        </p>
    </div>
<?php elseif (!$hasEditableCategories): ?>
    <div class="mb-5 p-4 rounded-lg bg-gray-50 border border-gray-200 text-gray-700 text-sm" data-viewer-locked-notice="true">
        <p class="font-semibold text-gray-900">Read-Only Role Ceiling (<?= htmlspecialchars($effectiveRole, ENT_QUOTES, 'UTF-8') ?>)</p>
        <p class="text-xs text-gray-600 mt-1">
            Viewer accounts are excluded from Admin Notification email delivery by default. All categories below are locked until an administrator upgrades your role to Manager, Admin, or Superadmin.
        </p>
    </div>
<?php elseif ($effectiveRole === 'manager'): ?>
    <div class="mb-5 p-3.5 rounded-lg bg-amber-50 border border-amber-200 text-amber-800 text-xs">
        <span class="font-semibold">Manager Role Ceiling:</span>
        You can configure Operational Digest, Immediate Operational Alerts, and Transactional Host Notices. Financial &amp; Parafiscal Reports and Payment &amp; Security Anomalies require Admin or Superadmin privileges.
    </div>
<?php endif; ?>

<form method="POST"
      action="/notifications/preferences"
      hx-post="/notifications/preferences"
      hx-target="#self-service-preferences-container"
      hx-swap="innerHTML"
      class="space-y-4">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <div class="divide-y divide-gray-100 border border-gray-200 rounded-xl overflow-hidden bg-white">
        <?php foreach ($categoryRows as $row): ?>
            <?php
                $value = $row['value'];
                $eligible = $row['eligible'];
                $enabled = $row['enabled'];
            ?>
            <div class="p-4 sm:p-5 flex items-start justify-between gap-4 <?= $eligible ? 'bg-white' : 'bg-gray-50/75 opacity-80' ?>"
                 data-notification-category="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>"
                 data-category-eligible="<?= $eligible ? 'true' : 'false' ?>">
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <label for="pref-<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>"
                               class="text-sm font-semibold <?= $eligible ? 'text-gray-900 cursor-pointer' : 'text-gray-600' ?>">
                            <?= htmlspecialchars($row['label'], ENT_QUOTES, 'UTF-8') ?>
                        </label>
                        <span class="inline-flex items-center px-2 py-0.5 rounded text-2xs font-medium bg-indigo-50 text-indigo-700 border border-indigo-200">
                            <?= htmlspecialchars($row['cadence'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                        <?php if (!$eligible): ?>
                            <span class="inline-flex items-center px-2 py-0.5 rounded text-2xs font-semibold bg-gray-100 text-gray-600 border border-gray-200">
                                Locked &middot; <?= htmlspecialchars($row['eligible_roles_label'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        <?php elseif ($enabled): ?>
                            <span class="inline-flex items-center px-2 py-0.5 rounded text-2xs font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                Enabled
                            </span>
                        <?php else: ?>
                            <span class="inline-flex items-center px-2 py-0.5 rounded text-2xs font-semibold bg-gray-100 text-gray-600 border border-gray-200">
                                Muted
                            </span>
                        <?php endif; ?>
                    </div>
                    <p class="text-xs text-gray-500 mt-1.5 leading-relaxed">
                        <?= htmlspecialchars($row['description'], ENT_QUOTES, 'UTF-8') ?>
                    </p>
                </div>

                <div class="shrink-0 pt-0.5">
                    <?php if ($eligible): ?>
                        <input type="hidden"
                               name="preferences[<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>]"
                               value="0">
                        <input type="checkbox"
                               id="pref-<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>"
                               name="preferences[<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>]"
                               value="1"
                               <?= $enabled ? 'checked' : '' ?>
                               aria-label="<?= htmlspecialchars('Enable ' . $row['label'], ENT_QUOTES, 'UTF-8') ?>"
                               class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 cursor-pointer">
                    <?php else: ?>
                        <input type="checkbox"
                               id="pref-<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>"
                               disabled
                               aria-disabled="true"
                               aria-label="<?= htmlspecialchars($row['label'] . ' locked by role ceiling', ENT_QUOTES, 'UTF-8') ?>"
                               class="h-4 w-4 rounded border-gray-200 text-gray-300 bg-gray-100 cursor-not-allowed">
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($hasEditableCategories): ?>
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-2">
            <p class="text-xs text-gray-500">
                Missing preference rows default to <span class="font-semibold text-gray-700">Enabled</span> within your role ceiling. All preference updates are recorded in the Audit Log.
            </p>
            <button type="submit"
                    class="inline-flex items-center justify-center px-4 py-2 rounded-lg text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-1 shadow-2xs transition cursor-pointer shrink-0">
                Save Preferences
            </button>
        </div>
    <?php endif; ?>
</form>
