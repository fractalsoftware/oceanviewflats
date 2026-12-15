<?php
/**
 * @var string $recipientEmail
 * @var string $csrfToken
 * @var string $operationalDigestDate
 * @var string $monthlyFinancialPeriodKey
 * @var bool $canSendOperationalTest
 * @var bool $canSendFinancialTest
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

<div class="grid grid-cols-1 md:grid-cols-2 gap-4">
    <!-- Operational Digest Test Card -->
    <div class="p-4 rounded-xl border border-gray-200 bg-gray-50/75 flex flex-col justify-between gap-4">
        <div>
            <div class="flex items-center justify-between gap-2">
                <h3 class="text-sm font-semibold text-gray-900">Operational Digest Preview</h3>
                <span class="inline-flex items-center px-2 py-0.5 rounded text-2xs font-medium bg-indigo-50 text-indigo-700 border border-indigo-200">
                    <?= htmlspecialchars($operationalDigestDate, ENT_QUOTES, 'UTF-8') ?> COT
                </span>
            </div>
            <p class="text-xs text-gray-600 mt-1.5 leading-relaxed">
                Sends a live <span class="font-semibold">[TEST]</span> Operational Digest (48h Check-ins/Check-outs, Turnovers, Maintenance Blocks, active Operational Alerts, and Days +2..+6 outlook) even on quiet days. Uses a separate test key so scheduled <code class="font-mono text-2xs">operational_digest:<?= htmlspecialchars($operationalDigestDate, ENT_QUOTES, 'UTF-8') ?></code> is untouched.
            </p>
        </div>

        <form method="POST"
              action="/notifications/test"
              hx-post="/notifications/test"
              hx-target="#test-preview-container"
              hx-swap="innerHTML">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="digest_type" value="operational_digest">
            <button type="submit"
                    <?= $canSendOperationalTest ? '' : 'disabled aria-disabled="true"' ?>
                    class="w-full inline-flex items-center justify-center px-3.5 py-2 rounded-lg text-xs font-semibold text-white bg-indigo-600 hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-1 shadow-2xs transition <?= $canSendOperationalTest ? 'cursor-pointer' : 'opacity-50 cursor-not-allowed' ?>">
                Send Test Operational Digest
            </button>
        </form>
    </div>

    <!-- Monthly Financial Digest Test Card -->
    <div class="p-4 rounded-xl border border-gray-200 bg-gray-50/75 flex flex-col justify-between gap-4">
        <div>
            <div class="flex items-center justify-between gap-2">
                <h3 class="text-sm font-semibold text-gray-900">Monthly Financial Digest Preview</h3>
                <span class="inline-flex items-center px-2 py-0.5 rounded text-2xs font-medium bg-indigo-50 text-indigo-700 border border-indigo-200">
                    Period <?= htmlspecialchars($monthlyFinancialPeriodKey, ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>
            <p class="text-xs text-gray-600 mt-1.5 leading-relaxed">
                Sends a live <span class="font-semibold">[TEST]</span> Monthly Financial Digest for closed month <span class="font-semibold"><?= htmlspecialchars($monthlyFinancialPeriodKey, ENT_QUOTES, 'UTF-8') ?></span> (Portfolio &amp; Property KPIs, MoM deltas, expense/source splits, unpriced External Reservations (Airbnb), and FONTUR Parafiscal status). Leaves scheduled <code class="font-mono text-2xs">monthly_financial:<?= htmlspecialchars($monthlyFinancialPeriodKey, ENT_QUOTES, 'UTF-8') ?></code> untouched.
            </p>
        </div>

        <form method="POST"
              action="/notifications/test"
              hx-post="/notifications/test"
              hx-target="#test-preview-container"
              hx-swap="innerHTML">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="digest_type" value="monthly_financial">
            <button type="submit"
                    <?= $canSendFinancialTest ? '' : 'disabled aria-disabled="true"' ?>
                    class="w-full inline-flex items-center justify-center px-3.5 py-2 rounded-lg text-xs font-semibold text-white bg-indigo-600 hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-1 shadow-2xs transition <?= $canSendFinancialTest ? 'cursor-pointer' : 'opacity-50 cursor-not-allowed' ?>">
                Send Test Monthly Financial Digest
            </button>
        </form>
    </div>
</div>

<p class="text-2xs text-gray-500 mt-3">
    Test dispatches are delivered strictly to your own account (<span class="font-medium text-gray-700"><?= htmlspecialchars($recipientEmail, ENT_QUOTES, 'UTF-8') ?></span>), recorded in the Recent Delivery Log, and logged in the Audit Log.
</p>
