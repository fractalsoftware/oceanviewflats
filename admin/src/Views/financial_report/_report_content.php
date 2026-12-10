<?php
/**
 * Thin Shell Partial for Financial Report Active Tab Content (#financial-report-content).
 *
 * @var string $activeTabHtml
 * @var bool $oob
 * @var string|null $flashMessage
 */

$oobAttr = !empty($oob) ? ' hx-swap-oob="outerHTML"' : '';
?>
<div id="financial-report-content" class="space-y-6"<?= $oobAttr ?>>

    <?php if (!empty($flashMessage)): ?>
        <div class="p-3.5 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-medium flex items-center justify-between">
            <div class="flex items-center space-x-2">
                <svg class="w-4 h-4 text-emerald-600 shrink-0" fill="currentColor" viewBox="0 0 20 20">
                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd" />
                </svg>
                <span><?= htmlspecialchars($flashMessage, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        </div>
    <?php endif; ?>

    <?= $activeTabHtml ?>

</div>
