<?php
/**
 * @var array<string, mixed> $reservation
 * @var float $currentPolicyRetention
 * @var bool $isZeroPrice
 * @var string $returnContext
 * @var string|null $returnQuery
 * @var string|null $errorMessage
 * @var array<string, mixed> $oldInput
 * @var string $csrfToken
 */

$uid = (string) ($reservation['reservation_uid'] ?? '');
$returnQueryValue = isset($returnQuery) ? (string) $returnQuery : '';
$propertyId = (string) ($reservation['property_id'] ?? '');
$guestName = (string) ($reservation['guest_name'] ?? '');
$checkIn = (string) ($reservation['check_in'] ?? '');
$checkOut = (string) ($reservation['check_out'] ?? '');
$source = (string) ($reservation['source'] ?? 'web');
$totalPrice = round(max(0.0, (float) ($reservation['total_price'] ?? 0.0)), 2);
$currentRefunded = round(max(0.0, (float) ($reservation['refunded_amount'] ?? 0.0)), 2);
$paymentStatus = (string) ($reservation['payment_status'] ?? '');
$paymentStatusNorm = strtolower(trim($paymentStatus));

$defaultMode = match (true) {
    $isZeroPrice => 'void',
    $paymentStatusNorm === 'refunded' => 'policy_retention',
    $paymentStatusNorm === 'voided' => 'policy_retention',
    default => 'full_refund',
};

$selectedMode = (string) ($oldInput['settlement_mode'] ?? $defaultMode);
$defaultPartial = $currentRefunded > 0.0 && $currentRefunded < $totalPrice
    ? $currentRefunded
    : ($totalPrice > 1.0 ? floor($totalPrice / 2) : 0.0);
$inputPartialRaw = isset($oldInput['target_refunded_amount']) && trim((string) $oldInput['target_refunded_amount']) !== ''
    ? (string) $oldInput['target_refunded_amount']
    : (string) ((int) $defaultPartial);
$inputPartialFloat = is_numeric($inputPartialRaw)
    ? max(0.0, min($totalPrice, (float) $inputPartialRaw))
    : 0.0;
$previewRetention = max(0.0, round($totalPrice - $inputPartialFloat, 2));
$previewDelta = round($inputPartialFloat - $currentRefunded, 2);
$inputReason = (string) ($oldInput['reason'] ?? '');
$maxPartialCop = max(1, (int) floor(max(1.0, $totalPrice - 1.0)));

$formatDeltaLabel = static function (float $delta): string {
    if (abs($delta) < 0.005) {
        return '$0 COP (No ledger entry)';
    }
    $formatted = '$' . number_format(abs($delta), 0, '.', ',') . ' COP';
    return $delta > 0.0 ? '+' . $formatted . ' refund' : '-' . $formatted . ' reversal';
};
?>

<div class="fixed inset-0 z-50 overflow-y-auto" aria-labelledby="adjust-settlement-modal-title" role="dialog" aria-modal="true">
    <!-- Backdrop -->
    <div class="fixed inset-0 bg-gray-900/60 backdrop-blur-xs transition-opacity"
         data-action="close-modal"
         aria-hidden="true"></div>

    <div class="min-h-full flex items-center justify-center p-4 text-center sm:p-0">
        <div class="relative bg-white rounded-2xl text-left overflow-hidden shadow-2xl transform transition-all sm:my-8 sm:max-w-xl sm:w-full border border-gray-200">

            <!-- Modal Header -->
            <div class="px-6 py-4 bg-amber-50 border-b border-amber-200 flex items-center justify-between">
                <div class="flex items-center space-x-3">
                    <div class="w-9 h-9 rounded-xl bg-amber-100 text-amber-800 flex items-center justify-center">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                    </div>
                    <div>
                        <h3 class="text-base font-bold text-gray-900" id="adjust-settlement-modal-title">
                            Adjust Cancellation Settlement
                        </h3>
                        <p class="text-xs text-amber-800 font-mono">
                            <?= htmlspecialchars($uid, ENT_QUOTES, 'UTF-8') ?> &bull; Property <?= htmlspecialchars($propertyId, ENT_QUOTES, 'UTF-8') ?>
                        </p>
                    </div>
                </div>
                <button type="button"
                        data-action="close-modal"
                        class="text-gray-400 hover:text-gray-600 rounded-lg p-1 hover:bg-amber-100/50 transition cursor-pointer">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>

            <!-- Modal Body Form -->
            <form id="adjust-settlement-form"
                  action="/reservations/<?= urlencode($uid) ?>/adjust-settlement"
                  method="POST"
                  hx-post="/reservations/<?= urlencode($uid) ?>/adjust-settlement"
                  hx-target="#modal-container"
                  hx-swap="innerHTML"
                  data-total-price="<?= htmlspecialchars(number_format($totalPrice, 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>"
                  data-current-refunded="<?= htmlspecialchars(number_format($currentRefunded, 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>"
                  class="p-6 space-y-4">

                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="return_context" value="<?= htmlspecialchars($returnContext, ENT_QUOTES, 'UTF-8') ?>">
                <?php if ($returnContext === 'financial_report' && $returnQueryValue !== ''): ?>
                    <input type="hidden" name="return_query" value="<?= htmlspecialchars($returnQueryValue, ENT_QUOTES, 'UTF-8') ?>">
                <?php endif; ?>

                <?php if (!empty($errorMessage)): ?>
                    <div class="p-3.5 bg-rose-50 border border-rose-200 rounded-xl text-xs text-rose-800 flex items-start space-x-2">
                        <svg class="w-4 h-4 text-rose-600 mt-0.5 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"></path>
                        </svg>
                        <div>
                            <span class="font-bold block">Settlement Adjustment Rejected</span>
                            <span><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Current Financial State Context -->
                <div class="bg-gray-50 p-3.5 rounded-xl border border-gray-200 text-xs space-y-1.5">
                    <div class="flex justify-between text-gray-700">
                        <span>Guest: <strong class="text-gray-900"><?= htmlspecialchars($guestName, ENT_QUOTES, 'UTF-8') ?></strong> <span class="text-gray-400 font-mono text-[10px] uppercase">(<?= htmlspecialchars($source, ENT_QUOTES, 'UTF-8') ?>)</span></span>
                        <span class="text-gray-500"><?= htmlspecialchars($checkIn, ENT_QUOTES, 'UTF-8') ?> &rarr; <?= htmlspecialchars($checkOut, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <div class="grid grid-cols-3 gap-2 pt-2 border-t border-gray-200 text-gray-600">
                        <div>
                            <span class="block text-[10px] uppercase text-gray-400 font-semibold">Original Quote</span>
                            <strong class="text-gray-900 font-mono">$<?= number_format($totalPrice, 0, '.', ',') ?> COP</strong>
                        </div>
                        <div>
                            <span class="block text-[10px] uppercase text-gray-400 font-semibold">Current Refunded</span>
                            <strong class="text-rose-700 font-mono">$<?= number_format($currentRefunded, 0, '.', ',') ?> COP</strong>
                        </div>
                        <div>
                            <span class="block text-[10px] uppercase text-gray-400 font-semibold">Current Retention</span>
                            <strong class="text-amber-700 font-mono">$<?= number_format($currentPolicyRetention, 0, '.', ',') ?> COP</strong>
                        </div>
                    </div>
                    <div class="flex justify-between items-center pt-1.5 border-t border-gray-200 text-[11px] text-gray-500">
                        <span>Current Payment Status</span>
                        <span class="font-mono font-semibold text-gray-800"><?= htmlspecialchars($paymentStatus !== '' ? $paymentStatus : 'none', ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                </div>

                <?php if ($isZeroPrice): ?>
                    <div class="p-3 bg-amber-50 border border-amber-200 rounded-xl text-xs text-amber-800">
                        <span class="font-bold block">Zero-Price Reservation Guard</span>
                        <p class="mt-0.5 text-[11px] text-amber-700">
                            Monetary refund and Policy Retention modes are disabled on $0 stays. Only voiding an erroneously approved status is permitted.
                        </p>
                    </div>
                <?php endif; ?>

                <!-- Target Settlement Options -->
                <div>
                    <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-2">
                        Target Financial Settlement
                    </label>
                    <div class="space-y-2 text-xs">
                        <!-- 1. Full Refund -->
                        <label class="flex items-start p-3 border border-gray-200 rounded-xl hover:bg-gray-50 cursor-pointer transition <?= $isZeroPrice ? 'opacity-50 cursor-not-allowed' : '' ?>">
                            <input type="radio"
                                   name="settlement_mode"
                                   value="full_refund"
                                   <?= $selectedMode === 'full_refund' ? 'checked' : '' ?>
                                   <?= $isZeroPrice ? 'disabled' : '' ?>
                                   data-action="adjust-settlement-mode"
                                   class="mt-0.5 text-amber-600 focus:ring-amber-500 h-4 w-4 border-gray-300">
                            <div class="ml-3">
                                <span class="block font-semibold text-gray-900">
                                    Full Refund ($<?= number_format($totalPrice, 0, '.', ',') ?> COP Refunded &middot; $0 Retained)
                                </span>
                                <span class="block text-gray-500 text-[11px]">
                                    Marks payment status as <code>refunded</code> with $0 Policy Retention. Funds are counted as Refunded on the Financial Report.
                                </span>
                            </div>
                        </label>

                        <!-- 2. Partial Refund / Partial Policy Retention -->
                        <label class="flex items-start p-3 border border-gray-200 rounded-xl hover:bg-gray-50 cursor-pointer transition <?= $isZeroPrice ? 'opacity-50 cursor-not-allowed' : '' ?>">
                            <input type="radio"
                                   name="settlement_mode"
                                   value="partial_refund"
                                   <?= $selectedMode === 'partial_refund' ? 'checked' : '' ?>
                                   <?= $isZeroPrice ? 'disabled' : '' ?>
                                   data-action="adjust-settlement-mode"
                                   class="mt-0.5 text-amber-600 focus:ring-amber-500 h-4 w-4 border-gray-300">
                            <div class="ml-3 flex-1">
                                <span class="block font-semibold text-gray-900">
                                    Partial Refund / Partial Policy Retention
                                </span>
                                <span class="block text-gray-500 text-[11px]">
                                    Set the exact total refunded amount. The remainder is recognized as Policy Retention in Gross Revenue.
                                </span>
                            </div>
                        </label>

                        <!-- Partial Amount Input + Live Breakdown -->
                        <div id="adjust-partial-amount-container" class="ml-7 p-3 bg-indigo-50/40 border border-indigo-100 rounded-xl space-y-2.5 <?= $selectedMode === 'partial_refund' && !$isZeroPrice ? '' : 'hidden' ?>">
                            <div>
                                <label for="adjust-partial-refund-amount" class="block text-[11px] font-semibold text-gray-700 mb-1">
                                    Target Cumulative Refunded Amount (COP) &mdash; Must be between $1 and $<?= number_format($maxPartialCop, 0, '.', ',') ?>
                                </label>
                                <div class="relative rounded-md shadow-2xs w-52">
                                    <span class="absolute inset-y-0 left-0 pl-2.5 flex items-center pointer-events-none text-gray-400 text-xs">$</span>
                                    <input type="number"
                                           id="adjust-partial-refund-amount"
                                           name="target_refunded_amount"
                                           min="1"
                                           max="<?= $maxPartialCop ?>"
                                           step="any"
                                           value="<?= htmlspecialchars($inputPartialRaw, ENT_QUOTES, 'UTF-8') ?>"
                                           data-action="adjust-settlement-partial-input"
                                           <?= $selectedMode === 'partial_refund' && !$isZeroPrice ? 'required' : 'disabled' ?>
                                           class="pl-6 pr-3 py-1.5 text-xs border border-gray-300 rounded-lg w-full font-mono focus:ring-1 focus:ring-amber-500 focus:border-amber-500 bg-white">
                                </div>
                            </div>
                            <div class="grid grid-cols-3 gap-2 pt-2 border-t border-indigo-100 text-[11px]">
                                <div>
                                    <span class="block text-[10px] uppercase text-gray-500 font-semibold">Refunded Amount</span>
                                    <strong id="adjust-preview-refunded" class="text-rose-700 font-mono">$<?= number_format($inputPartialFloat, 0, '.', ',') ?> COP</strong>
                                </div>
                                <div>
                                    <span class="block text-[10px] uppercase text-gray-500 font-semibold">Policy Retention</span>
                                    <strong id="adjust-preview-retention" class="text-amber-700 font-mono">$<?= number_format($previewRetention, 0, '.', ',') ?> COP</strong>
                                </div>
                                <div>
                                    <span class="block text-[10px] uppercase text-gray-500 font-semibold">Ledger Entry</span>
                                    <strong id="adjust-preview-delta" class="text-gray-800 font-mono"><?= htmlspecialchars($formatDeltaLabel($previewDelta), ENT_QUOTES, 'UTF-8') ?></strong>
                                </div>
                            </div>
                        </div>

                        <!-- 3. Full Policy Retention -->
                        <label class="flex items-start p-3 border border-gray-200 rounded-xl hover:bg-gray-50 cursor-pointer transition <?= $isZeroPrice ? 'opacity-50 cursor-not-allowed' : '' ?>">
                            <input type="radio"
                                   name="settlement_mode"
                                   value="policy_retention"
                                   <?= $selectedMode === 'policy_retention' ? 'checked' : '' ?>
                                   <?= $isZeroPrice ? 'disabled' : '' ?>
                                   data-action="adjust-settlement-mode"
                                   class="mt-0.5 text-amber-600 focus:ring-amber-500 h-4 w-4 border-gray-300">
                            <div class="ml-3">
                                <span class="block font-semibold text-gray-900">
                                    Full Policy Retention ($0 Refunded &middot; $<?= number_format($totalPrice, 0, '.', ',') ?> COP Retained)
                                </span>
                                <span class="block text-gray-500 text-[11px]">
                                    Marks payment status as <code>approved</code> and recognizes 100% of the Quote as Policy Retention in Gross Revenue.
                                </span>
                            </div>
                        </label>

                        <!-- 4. No Payment Collected / Void -->
                        <label class="flex items-start p-3 border border-gray-200 rounded-xl hover:bg-gray-50 cursor-pointer transition">
                            <input type="radio"
                                   name="settlement_mode"
                                   value="void"
                                   <?= $selectedMode === 'void' ? 'checked' : '' ?>
                                   data-action="adjust-settlement-mode"
                                   class="mt-0.5 text-amber-600 focus:ring-amber-500 h-4 w-4 border-gray-300">
                            <div class="ml-3">
                                <span class="block font-semibold text-gray-900">
                                    No Payment Collected / Void ($0 Retained &middot; $0 Refunded)
                                </span>
                                <span class="block text-gray-500 text-[11px]">
                                    Marks payment status as <code>voided</code>. Removes phantom Policy Retention and excludes the stay from Financial Report totals.
                                </span>
                            </div>
                        </label>
                    </div>
                </div>

                <!-- Adjustment Reason -->
                <div>
                    <label for="adjust-settlement-reason" class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">
                        Adjustment Reason <span class="text-rose-500">*</span>
                    </label>
                    <textarea id="adjust-settlement-reason"
                              name="reason"
                              rows="2"
                              required
                              placeholder="e.g. Airbnb refunded guest directly with $0 host payout, bank transfer never received, partial wire refund issued..."
                              class="w-full px-3 py-2 text-xs border border-gray-300 rounded-lg focus:ring-1 focus:ring-amber-500 focus:border-amber-500"><?= htmlspecialchars($inputReason, ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>

                <!-- Terminal Stay Invariant Notice -->
                <div class="text-[11px] text-gray-500 border-t border-gray-100 pt-3">
                    <strong>Resurrection Defense:</strong> Stay status (<code>cancelled</code>), released calendar dates, Property assignment, and invalidated Access Credentials remain untouched. All refund ledger entries are strictly append-only and audited.
                </div>

                <!-- Modal Actions -->
                <div class="pt-2 flex justify-end space-x-2 border-t border-gray-200">
                    <button type="button"
                            data-action="close-modal"
                            class="px-3.5 py-2 border border-gray-300 rounded-lg text-xs font-medium text-gray-700 bg-white hover:bg-gray-50 transition cursor-pointer">
                        Cancel
                    </button>
                    <button type="submit"
                            class="px-4 py-2 bg-amber-600 hover:bg-amber-700 text-white text-xs font-semibold rounded-lg shadow-2xs transition cursor-pointer flex items-center">
                        Save Settlement Adjustment
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
