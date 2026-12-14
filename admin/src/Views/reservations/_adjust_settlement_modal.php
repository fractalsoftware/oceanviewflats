<?php
/**
 * @var \OceanViewFlats\Domain\Reservation\CancellationSettlementAdjustmentPreview $preview
 * @var string $returnContext
 * @var string|null $returnQuery
 * @var string|null $errorMessage
 * @var array<string, mixed> $oldInput
 * @var string $csrfToken
 */

$reservation = $preview->reservation;
$uid = $reservation->reservationUid;
$returnQueryValue = isset($returnQuery) ? (string) $returnQuery : '';
$propertyId = $reservation->propertyId;
$guestName = $reservation->guestName;
$guestEmail = $reservation->guestEmail;
$checkIn = $reservation->checkIn;
$checkOut = $reservation->checkOut;
$source = $reservation->source;
$mpPaymentId = trim((string) ($reservation->mercadopagoPaymentId ?? ''));
$totalPrice = $preview->totalPriceCop;
$currentRefunded = $preview->currentRefundedCop;
$currentPolicyRetention = $preview->currentPolicyRetentionCop;
$isZeroPrice = $preview->isZeroPrice;
$isMercadoPagoBacked = $preview->isMercadoPagoBacked;
$verifiedGatewayRefunded = $preview->verifiedGatewayRefundedCop;
$isPiiRedacted = $preview->isPiiRedacted;
$hasPlaceholderEmail = $preview->hasExternalOrPlaceholderEmail;
$canPartialRefund = $preview->canPartialRefund;
$minPartialCop = $preview->minPartialCop;
$maxPartialCop = $preview->maxPartialCop;
$isFullyGatewayRefunded = $preview->isFullyGatewayRefunded;
$allModesBlockedByGatewayFloor = $preview->allModesBlockedByGatewayFloor;

$paymentStatus = (string) ($reservation->paymentStatus ?? '');
$paymentStatusNorm = strtolower(trim($paymentStatus));
$hasVerifiedFloor = $verifiedGatewayRefunded > 0.0;

$fullRefundDisabled = $isZeroPrice || $allModesBlockedByGatewayFloor;
$partialRefundDisabled = !$canPartialRefund || $allModesBlockedByGatewayFloor;
$policyRetentionDisabled = $isZeroPrice || $hasVerifiedFloor || $allModesBlockedByGatewayFloor;
$voidDisabled = $hasVerifiedFloor || $allModesBlockedByGatewayFloor;

$defaultMode = match (true) {
    $allModesBlockedByGatewayFloor => '',
    $isZeroPrice => 'void',
    $paymentStatusNorm === 'refunded' => $canPartialRefund ? 'partial_refund' : ($hasVerifiedFloor ? '' : 'policy_retention'),
    $paymentStatusNorm === 'voided' => 'policy_retention',
    default => 'full_refund',
};

$selectedMode = $allModesBlockedByGatewayFloor
    ? ''
    : (string) ($oldInput['settlement_mode'] ?? $defaultMode);

$defaultPartial = $currentRefunded > 0.0 && $currentRefunded < $totalPrice
    ? $currentRefunded
    : ($totalPrice > 1.0 ? floor($totalPrice / 2) : 0.0);
if ($canPartialRefund) {
    $defaultPartial = max((float) $minPartialCop, min((float) $maxPartialCop, $defaultPartial));
}
$inputPartialRaw = isset($oldInput['target_refunded_amount']) && trim((string) $oldInput['target_refunded_amount']) !== ''
    ? (string) $oldInput['target_refunded_amount']
    : (string) ((int) $defaultPartial);
$inputPartialFloat = is_numeric($inputPartialRaw)
    ? max(0.0, min($totalPrice, (float) $inputPartialRaw))
    : 0.0;
$previewRetention = max(0.0, round($totalPrice - $inputPartialFloat, 2));
$previewDelta = round($inputPartialFloat - $currentRefunded, 2);
$inputReason = (string) ($oldInput['reason'] ?? '');

$initialTargetRefunded = match ($selectedMode) {
    'full_refund' => $totalPrice,
    'partial_refund' => $inputPartialFloat,
    default => 0.0,
};
$initialDelta = round($initialTargetRefunded - $currentRefunded, 2);
$canLiveGatewayRefund = !$allModesBlockedByGatewayFloor && $isMercadoPagoBacked && $initialDelta >= 0.005;
$dispatchGatewaySelected = $canLiveGatewayRefund && (($oldInput['dispatch_gateway_refund'] ?? '0') === '1');

$emailPermanentlyDisabled = !$preview->emailNotificationAllowed || $allModesBlockedByGatewayFloor;
$isVoidSelected = $selectedMode === 'void';
$emailCheckboxDisabled = $emailPermanentlyDisabled || $isVoidSelected;
$sendCancellationEmailChecked = !$emailCheckboxDisabled && (($oldInput['send_cancellation_email'] ?? '0') === '1');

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
                  data-verified-gateway-floor="<?= htmlspecialchars(number_format($verifiedGatewayRefunded, 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>"
                  data-is-mp-backed="<?= $isMercadoPagoBacked ? '1' : '0' ?>"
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
                    <?php if ($isMercadoPagoBacked): ?>
                        <div class="flex justify-between items-center pt-1.5 border-t border-gray-200 text-[11px] text-gray-500">
                            <span>Mercado Pago Payment ID</span>
                            <span class="font-mono font-semibold text-gray-800"><?= htmlspecialchars($mpPaymentId, ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <div class="flex justify-between items-center pt-1 text-[11px] text-indigo-700">
                            <span class="font-semibold">Verified Gateway Refund Floor</span>
                            <span class="font-mono font-bold">$<?= number_format($verifiedGatewayRefunded, 0, '.', ',') ?> COP</span>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($allModesBlockedByGatewayFloor): ?>
                    <div id="adjust-fully-gateway-refunded-notice" class="p-3.5 bg-indigo-50 border border-indigo-200 rounded-xl text-xs text-indigo-900 flex items-start space-x-2">
                        <svg class="w-4 h-4 text-indigo-600 mt-0.5 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                            <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"></path>
                        </svg>
                        <div>
                            <span class="font-bold block">100% of Quote Already Refunded via Mercado Pago</span>
                            <p class="mt-0.5 text-[11px] text-indigo-800">
                                Verified Mercado Pago Gateway Refunds cover 100% of the Quote ($<?= number_format($verifiedGatewayRefunded, 0, '.', ',') ?> COP). Because verified gateway refunds establish an immutable floor, no further settlement adjustment is available.
                            </p>
                        </div>
                    </div>
                <?php elseif ($isZeroPrice): ?>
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
                        <label class="flex items-start p-3 border border-gray-200 rounded-xl hover:bg-gray-50 cursor-pointer transition <?= $fullRefundDisabled ? 'opacity-50 cursor-not-allowed' : '' ?>">
                            <input type="radio"
                                   name="settlement_mode"
                                   value="full_refund"
                                   <?= $selectedMode === 'full_refund' && !$fullRefundDisabled ? 'checked' : '' ?>
                                   <?= $fullRefundDisabled ? 'disabled' : '' ?>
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
                        <label class="flex items-start p-3 border border-gray-200 rounded-xl hover:bg-gray-50 cursor-pointer transition <?= $partialRefundDisabled ? 'opacity-50 cursor-not-allowed' : '' ?>">
                            <input type="radio"
                                   name="settlement_mode"
                                   value="partial_refund"
                                   <?= $selectedMode === 'partial_refund' && !$partialRefundDisabled ? 'checked' : '' ?>
                                   <?= $partialRefundDisabled ? 'disabled' : '' ?>
                                   data-action="adjust-settlement-mode"
                                   class="mt-0.5 text-amber-600 focus:ring-amber-500 h-4 w-4 border-gray-300">
                            <div class="ml-3 flex-1">
                                <span class="block font-semibold text-gray-900">
                                    Partial Refund / Partial Policy Retention
                                </span>
                                <span class="block text-gray-500 text-[11px]">
                                    Set the exact total refunded amount. The remainder is recognized as Policy Retention in Gross Revenue.
                                </span>
                                <?php if (!$canPartialRefund && !$isZeroPrice && $hasVerifiedFloor): ?>
                                    <span class="block text-indigo-700 text-[11px] mt-0.5 font-medium">
                                        Unavailable: verified Mercado Pago Gateway Refunds ($<?= number_format($verifiedGatewayRefunded, 0, '.', ',') ?> COP) already cover the full Quote.
                                    </span>
                                <?php endif; ?>
                            </div>
                        </label>

                        <?php if ($canPartialRefund && !$allModesBlockedByGatewayFloor): ?>
                            <!-- Partial Amount Input + Live Breakdown -->
                            <div id="adjust-partial-amount-container" class="ml-7 p-3 bg-indigo-50/40 border border-indigo-100 rounded-xl space-y-2.5 <?= $selectedMode === 'partial_refund' ? '' : 'hidden' ?>">
                                <div>
                                    <label for="adjust-partial-refund-amount" class="block text-[11px] font-semibold text-gray-700 mb-1">
                                        Target Cumulative Refunded Amount (COP) &mdash; Must be between $<?= number_format($minPartialCop, 0, '.', ',') ?> and $<?= number_format($maxPartialCop, 0, '.', ',') ?>
                                        <?php if ($hasVerifiedFloor): ?>
                                            <span class="text-indigo-700">(Verified Gateway Floor: $<?= number_format($verifiedGatewayRefunded, 0, '.', ',') ?> COP)</span>
                                        <?php endif; ?>
                                    </label>
                                    <div class="relative rounded-md shadow-2xs w-52">
                                        <span class="absolute inset-y-0 left-0 pl-2.5 flex items-center pointer-events-none text-gray-400 text-xs">$</span>
                                        <input type="number"
                                               id="adjust-partial-refund-amount"
                                               name="target_refunded_amount"
                                               min="<?= $minPartialCop ?>"
                                               max="<?= $maxPartialCop ?>"
                                               step="any"
                                               value="<?= htmlspecialchars($inputPartialRaw, ENT_QUOTES, 'UTF-8') ?>"
                                               data-action="adjust-settlement-partial-input"
                                               <?= $selectedMode === 'partial_refund' ? 'required' : 'disabled' ?>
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
                        <?php endif; ?>

                        <!-- 3. Full Policy Retention -->
                        <label class="flex items-start p-3 border border-gray-200 rounded-xl hover:bg-gray-50 cursor-pointer transition <?= $policyRetentionDisabled ? 'opacity-50 cursor-not-allowed' : '' ?>">
                            <input type="radio"
                                   name="settlement_mode"
                                   value="policy_retention"
                                   <?= $selectedMode === 'policy_retention' && !$policyRetentionDisabled ? 'checked' : '' ?>
                                   <?= $policyRetentionDisabled ? 'disabled' : '' ?>
                                   data-action="adjust-settlement-mode"
                                   class="mt-0.5 text-amber-600 focus:ring-amber-500 h-4 w-4 border-gray-300">
                            <div class="ml-3">
                                <span class="block font-semibold text-gray-900">
                                    Full Policy Retention ($0 Refunded &middot; $<?= number_format($totalPrice, 0, '.', ',') ?> COP Retained)
                                </span>
                                <span class="block text-gray-500 text-[11px]">
                                    Marks payment status as <code>approved</code> and recognizes 100% of the Quote as Policy Retention in Gross Revenue.
                                </span>
                                <?php if ($hasVerifiedFloor): ?>
                                    <span class="block text-indigo-700 text-[11px] mt-0.5 font-medium">
                                        Unavailable: cannot reduce refunded amount below verified Mercado Pago Gateway Refunds ($<?= number_format($verifiedGatewayRefunded, 0, '.', ',') ?> COP).
                                    </span>
                                <?php endif; ?>
                            </div>
                        </label>

                        <!-- 4. No Payment Collected / Void -->
                        <label class="flex items-start p-3 border border-gray-200 rounded-xl hover:bg-gray-50 cursor-pointer transition <?= $voidDisabled ? 'opacity-50 cursor-not-allowed' : '' ?>">
                            <input type="radio"
                                   name="settlement_mode"
                                   value="void"
                                   <?= $selectedMode === 'void' && !$voidDisabled ? 'checked' : '' ?>
                                   <?= $voidDisabled ? 'disabled' : '' ?>
                                   data-action="adjust-settlement-mode"
                                   class="mt-0.5 text-amber-600 focus:ring-amber-500 h-4 w-4 border-gray-300">
                            <div class="ml-3">
                                <span class="block font-semibold text-gray-900">
                                    No Payment Collected / Void ($0 Retained &middot; $0 Refunded)
                                </span>
                                <span class="block text-gray-500 text-[11px]">
                                    Marks payment status as <code>voided</code>. Removes phantom Policy Retention and excludes the stay from Financial Report totals.
                                </span>
                                <?php if ($hasVerifiedFloor): ?>
                                    <span class="block text-indigo-700 text-[11px] mt-0.5 font-medium">
                                        Unavailable: cannot mark as Void when verified Mercado Pago Gateway Refunds ($<?= number_format($verifiedGatewayRefunded, 0, '.', ',') ?> COP) exist.
                                    </span>
                                <?php endif; ?>
                            </div>
                        </label>
                    </div>
                </div>

                <?php if ($isMercadoPagoBacked && !$allModesBlockedByGatewayFloor): ?>
                    <!-- Mercado Pago Execution Mode -->
                    <div class="pt-2 border-t border-gray-200 space-y-2.5">
                        <label class="block text-xs font-semibold text-gray-700 uppercase tracking-wider">
                            Mercado Pago Execution Mode
                        </label>
                        <div class="space-y-2 text-xs">
                            <label class="flex items-start p-3 border border-gray-200 rounded-xl hover:bg-gray-50 cursor-pointer transition">
                                <input type="radio"
                                       name="dispatch_gateway_refund"
                                       value="0"
                                       <?= !$dispatchGatewaySelected ? 'checked' : '' ?>
                                       data-action="adjust-gateway-mode"
                                       class="mt-0.5 text-amber-600 focus:ring-amber-500 h-4 w-4 border-gray-300">
                                <div class="ml-3">
                                    <span class="block font-semibold text-gray-900">
                                        Ledger-Only / Out-of-Band Adjustment (Default)
                                    </span>
                                    <span class="block text-gray-500 text-[11px]">
                                        Reconciles local financial records only. Use for refunds already issued via bank wire, directly in the Mercado Pago web dashboard, or unsettled/chargebacked payments.
                                    </span>
                                </div>
                            </label>

                            <label id="adjust-live-gateway-option" class="flex items-start p-3 border border-gray-200 rounded-xl hover:bg-gray-50 cursor-pointer transition <?= !$canLiveGatewayRefund ? 'opacity-50 cursor-not-allowed' : '' ?>">
                                <input type="radio"
                                       id="adjust-live-gateway-radio"
                                       name="dispatch_gateway_refund"
                                       value="1"
                                       <?= $dispatchGatewaySelected ? 'checked' : '' ?>
                                       <?= !$canLiveGatewayRefund ? 'disabled' : '' ?>
                                       data-action="adjust-gateway-mode"
                                       class="mt-0.5 text-indigo-600 focus:ring-indigo-500 h-4 w-4 border-gray-300">
                                <div class="ml-3">
                                    <span class="block font-semibold text-gray-900">
                                        Dispatch Live Gateway Refund via Mercado Pago
                                        <span id="adjust-live-gateway-delta" class="ml-1 font-mono text-indigo-700">
                                            (+$<?= number_format(max(0.0, $initialDelta), 0, '.', ',') ?> COP)
                                        </span>
                                    </span>
                                    <span class="block text-gray-500 text-[11px]">
                                        Calls Mercado Pago pre-transaction for the positive incremental delta only using a deterministic Idempotency Key. Database remains unmutated if the gateway fails.
                                    </span>
                                    <span id="adjust-live-gateway-hint" class="block text-amber-700 text-[11px] mt-0.5 <?= $canLiveGatewayRefund ? 'hidden' : '' ?>">
                                        Live Gateway Refund is only available when increasing the refunded amount above $<?= number_format($currentRefunded, 0, '.', ',') ?> COP.
                                    </span>
                                </div>
                            </label>
                        </div>

                        <!-- Prominent Ledger-Only Warning Banner -->
                        <div id="adjust-ledger-only-warning" class="p-3 bg-amber-50 border border-amber-300 rounded-xl text-xs text-amber-900 flex items-start space-x-2 <?= $dispatchGatewaySelected ? 'hidden' : '' ?>">
                            <svg class="w-4 h-4 text-amber-600 mt-0.5 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"></path>
                            </svg>
                            <div>
                                <span class="font-bold block">Ledger-Only Mode &mdash; No Mercado Pago API Call Will Be Made</span>
                                <span class="text-[11px] text-amber-800">
                                    This adjustment updates local accounting records only (<code>admin_adjustment</code>) and will not send a refund request to Mercado Pago.
                                </span>
                            </div>
                        </div>

                        <!-- Live Gateway Confirmation Banner -->
                        <div id="adjust-live-gateway-banner" class="p-3 bg-indigo-50 border border-indigo-200 rounded-xl text-xs text-indigo-900 flex items-start space-x-2 <?= $dispatchGatewaySelected ? '' : 'hidden' ?>">
                            <svg class="w-4 h-4 text-indigo-600 mt-0.5 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"></path>
                            </svg>
                            <div>
                                <span class="font-bold block">Live Gateway Refund Armed &mdash; Pre-Transaction Mercado Pago Dispatch</span>
                                <span class="text-[11px] text-indigo-800">
                                    An incremental refund of <strong id="adjust-live-gateway-banner-amount" class="font-mono">$<?= number_format(max(0.0, $initialDelta), 0, '.', ',') ?> COP</strong> will be dispatched to payment <code><?= htmlspecialchars($mpPaymentId, ENT_QUOTES, 'UTF-8') ?></code> before saving local ledger updates.
                                </span>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Adjustment Reason -->
                <div>
                    <label for="adjust-settlement-reason" class="block text-xs font-semibold text-gray-700 uppercase tracking-wider mb-1">
                        Adjustment Reason <span class="text-rose-500">*</span>
                    </label>
                    <textarea id="adjust-settlement-reason"
                              name="reason"
                              rows="2"
                              <?= $allModesBlockedByGatewayFloor ? 'disabled' : 'required' ?>
                              placeholder="e.g. Airbnb refunded guest directly with $0 host payout, bank transfer never received, post-cancellation customer service refund..."
                              class="w-full px-3 py-2 text-xs border border-gray-300 rounded-lg focus:ring-1 focus:ring-amber-500 focus:border-amber-500 <?= $allModesBlockedByGatewayFloor ? 'bg-gray-100 text-gray-400 cursor-not-allowed' : '' ?>"><?= htmlspecialchars($inputReason, ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>

                <!-- Opt-In Guest Cancellation Notice Checkbox -->
                <div class="bg-gray-50 border border-gray-200 rounded-xl p-3 flex items-start space-x-3 <?= $emailPermanentlyDisabled ? 'opacity-70' : '' ?>">
                    <input type="checkbox"
                           id="adjust-send-cancellation-email"
                           name="send_cancellation_email"
                           value="1"
                           data-permanently-disabled="<?= $emailPermanentlyDisabled ? '1' : '0' ?>"
                           <?= $sendCancellationEmailChecked ? 'checked' : '' ?>
                           <?= $emailCheckboxDisabled ? 'disabled' : '' ?>
                           class="mt-0.5 rounded text-amber-600 focus:ring-amber-500 h-4 w-4 border-gray-300">
                    <label for="adjust-send-cancellation-email" class="text-xs text-gray-700 <?= $emailPermanentlyDisabled ? 'cursor-not-allowed' : 'cursor-pointer' ?> select-none">
                        <span class="font-semibold block text-gray-900">Send updated cancellation notice to guest</span>
                        <?php if ($isPiiRedacted): ?>
                            <span class="text-amber-700 block text-[11px] mt-0.5">
                                Disabled: this reservation has undergone PII Redaction (Law 1581).
                            </span>
                        <?php elseif ($hasPlaceholderEmail): ?>
                            <span class="text-amber-700 block text-[11px] mt-0.5">
                                Disabled: guest email (<code><?= htmlspecialchars($guestEmail !== '' ? $guestEmail : 'none', ENT_QUOTES, 'UTF-8') ?></code>) is a placeholder or external address.
                            </span>
                        <?php elseif ($allModesBlockedByGatewayFloor): ?>
                            <span class="text-indigo-700 block text-[11px] mt-0.5">
                                Disabled: no further settlement adjustment is available on this reservation.
                            </span>
                        <?php else: ?>
                            <span class="text-gray-500 block text-[11px]">
                                Optional (unchecked by default). Dispatches a localized Cancellation Notice with the updated Refunded Amount and Policy Retention to <code><?= htmlspecialchars($guestEmail, ENT_QUOTES, 'UTF-8') ?></code>.
                            </span>
                            <span id="adjust-void-email-hint" class="text-amber-700 block text-[11px] mt-1 <?= $isVoidSelected ? '' : 'hidden' ?>">
                                Email notification is disabled when marking a reservation as No Payment Collected / Void.
                            </span>
                        <?php endif; ?>
                    </label>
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
                        <?= $allModesBlockedByGatewayFloor ? 'Close' : 'Cancel' ?>
                    </button>
                    <button type="submit"
                            id="adjust-settlement-submit"
                            <?= $allModesBlockedByGatewayFloor ? 'disabled' : '' ?>
                            class="px-4 py-2 bg-amber-600 text-white text-xs font-semibold rounded-lg shadow-2xs transition flex items-center <?= $allModesBlockedByGatewayFloor ? 'opacity-50 cursor-not-allowed' : 'hover:bg-amber-700 cursor-pointer' ?>">
                        Save Settlement Adjustment
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
