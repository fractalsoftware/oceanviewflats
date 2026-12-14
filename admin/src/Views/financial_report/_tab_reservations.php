<?php
/**
 * Financial Report Tab 3: Attributed Reservations Ledger.
 *
 * @var \OceanViewFlats\Domain\Finance\FinancialReportSlice $slice
 * @var array<string, string> $filters
 * @var array<string, string>|null $activeQueryParams
 * @var string|null $currentUserRole
 * @var string $unpricedAirbnbBannerHtml
 * @var string $channelNoticeBannerHtml
 */

use OceanViewFlats\Admin\Auth\AdminRole;
use OceanViewFlats\Admin\Views\FinancialCurrencyFormatter;

$activeQueryParams = $activeQueryParams ?? [];
$currentUserRole = (string) ($currentUserRole ?? AdminRole::VIEWER->value);
$canAdjustSettlement = in_array($currentUserRole, ['admin', 'superadmin'], true);
$sourceFilter = (string) ($filters['source'] ?? 'all');
$searchFilter = trim((string) ($filters['search'] ?? ''));
$hasActiveLedgerFilter = ($sourceFilter !== 'all' || $searchFilter !== '');
$matchingReservationsCount = count($slice->attributedReservations);
$matchedRefundedAmount = 0.0;
foreach ($slice->attributedReservations as $matchedRow) {
    $matchedRefundedAmount += $matchedRow->proratedRefunded;
}
$matchedRefundedAmount = round($matchedRefundedAmount, 2);
?>

<?= $unpricedAirbnbBannerHtml ?>
<?= $channelNoticeBannerHtml ?>

<!-- COMPACT 3-CARD ATTRIBUTED RESERVATIONS SUMMARY STRIP -->
<div id="reservations-summary-strip" class="grid grid-cols-1 md:grid-cols-3 gap-4">
    <div id="reservations-summary-revenue" class="bg-white rounded-xl border border-gray-200 p-4 shadow-2xs">
        <div class="flex items-center justify-between gap-2">
            <span class="text-[11px] font-bold uppercase tracking-wider text-gray-500">Attributed Gross Revenue</span>
            <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-indigo-50 text-indigo-700">
                <?= $matchingReservationsCount ?> matching <?= $matchingReservationsCount === 1 ? 'reservation' : 'reservations' ?>
            </span>
        </div>
        <div class="text-xl font-extrabold text-gray-900 mt-1.5 tabular-nums">
            <?= FinancialCurrencyFormatter::formatCop($slice->grossRevenue) ?>
        </div>
        <div class="text-[11px] text-gray-500 mt-1 tabular-nums">
            Active Stays: <?= FinancialCurrencyFormatter::formatCopCompact($slice->activeStayRevenue) ?> &middot; <?= htmlspecialchars($slice->periodLabel, ENT_QUOTES, 'UTF-8') ?>
        </div>
    </div>

    <div id="reservations-summary-stays" class="bg-white rounded-xl border border-gray-200 p-4 shadow-2xs">
        <div class="flex items-center justify-between gap-2">
            <span class="text-[11px] font-bold uppercase tracking-wider text-gray-500">Active Stays &amp; Occupied Nights</span>
            <?php if ($slice->activeStaysCount > 0): ?>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-gray-100 text-gray-700">
                    Avg <?= number_format($slice->averageStayLengthNights, 1) ?>n
                </span>
            <?php endif; ?>
        </div>
        <div class="text-xl font-extrabold text-gray-900 mt-1.5 tabular-nums">
            <?= $slice->activeStaysCount ?> Active <?= $slice->activeStaysCount === 1 ? 'Stay' : 'Stays' ?>
        </div>
        <div class="text-[11px] text-gray-500 mt-1 tabular-nums">
            <?= $slice->occupiedNights ?> Occupied <?= $slice->occupiedNights === 1 ? 'Night' : 'Nights' ?> in window
        </div>
    </div>

    <div id="reservations-summary-retention" class="bg-white rounded-xl border border-gray-200 p-4 shadow-2xs">
        <span class="text-[11px] font-bold uppercase tracking-wider text-gray-500 block">Policy Retention</span>
        <div class="text-xl font-extrabold text-amber-700 mt-1.5 tabular-nums">
            <?= FinancialCurrencyFormatter::formatCop($slice->policyRetention) ?>
        </div>
        <div class="text-[11px] text-gray-500 mt-1 tabular-nums">
            <?= $slice->cancelledWithRetentionCount ?> Settled <?= $slice->cancelledWithRetentionCount === 1 ? 'Cancellation' : 'Cancellations' ?><?= $matchedRefundedAmount > 0.0 ? ' &middot; Refunded: ' . FinancialCurrencyFormatter::formatCopCompact($matchedRefundedAmount) : '' ?>
        </div>
    </div>
</div>

<div class="bg-white rounded-xl border border-gray-200 shadow-2xs overflow-hidden">
    <div class="px-5 py-3.5 border-b border-gray-200 flex flex-col sm:flex-row sm:items-center justify-between gap-2 bg-gray-50/60">
        <div>
            <h2 class="text-sm font-bold text-gray-900">
                Attributed Reservations (<?= count($slice->attributedReservations) ?>)
            </h2>
            <p class="text-xs text-gray-500">
                All reservation revenues and policy retentions are prorated uniformly across nights in <?= htmlspecialchars($slice->periodStart, ENT_QUOTES, 'UTF-8') ?> &rarr; <?= htmlspecialchars($slice->periodEnd, ENT_QUOTES, 'UTF-8') ?>.
            </p>
        </div>
    </div>

    <?php if (empty($slice->attributedReservations)): ?>
        <div class="p-8 text-center text-xs text-gray-500">
            <?= $hasActiveLedgerFilter
                ? 'No Attributed Reservations match the current filter criteria.'
                : 'No reservations overlap this reporting slice.' ?>
        </div>
    <?php else: ?>
        <div class="overflow-x-auto" id="attributed-reservations-ledger-panel">
            <table class="min-w-full divide-y divide-gray-200 text-xs">
                <thead class="bg-gray-50 text-[11px] font-semibold text-gray-500 uppercase tracking-wider">
                    <tr>
                        <th scope="col" class="px-4 py-3 text-left">Reservation UID</th>
                        <th scope="col" class="px-4 py-3 text-left">Property</th>
                        <th scope="col" class="px-4 py-3 text-left">Primary Guest</th>
                        <th scope="col" class="px-4 py-3 text-left">Booking Source</th>
                        <th scope="col" class="px-4 py-3 text-left">Stay Dates</th>
                        <th scope="col" class="px-4 py-3 text-center">In-Period Nights / Total Nights</th>
                        <th scope="col" class="px-4 py-3 text-right">Contract Net</th>
                        <th scope="col" class="px-4 py-3 text-right">In-Period Attributed Revenue</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 bg-white">
                    <?php foreach ($slice->attributedReservations as $attrRow): ?>
                        <tr class="hover:bg-gray-50/80" data-reservation-uid="<?= htmlspecialchars($attrRow->reservationUid, ENT_QUOTES, 'UTF-8') ?>">
                            <td class="px-4 py-3 whitespace-nowrap font-mono font-semibold text-indigo-700">
                                <a href="/reservations?search=<?= urlencode($attrRow->reservationUid) ?>" class="hover:underline">
                                    <?= htmlspecialchars($attrRow->reservationUid, ENT_QUOTES, 'UTF-8') ?>
                                </a>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="px-2 py-0.5 rounded bg-gray-100 font-semibold text-gray-800">
                                    Prop <?= htmlspecialchars($attrRow->propertyId, ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 font-medium text-gray-900">
                                <?= htmlspecialchars($attrRow->guestName, ENT_QUOTES, 'UTF-8') ?>
                                <?php if ($attrRow->isRetention): ?>
                                    <span class="ml-1.5 px-1.5 py-0.5 rounded bg-amber-50 text-amber-800 border border-amber-200 text-[10px] font-semibold">
                                        Cancelled &middot; Policy Retention
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="px-2 py-0.5 rounded border text-[11px] font-medium <?= htmlspecialchars($attrRow->channelGroup->badgeClass(), ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($attrRow->channelGroup->label(), ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap font-mono text-gray-600">
                                <?= htmlspecialchars($attrRow->checkIn, ENT_QUOTES, 'UTF-8') ?> &rarr; <?= htmlspecialchars($attrRow->checkOut, ENT_QUOTES, 'UTF-8') ?>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-center">
                                <?php if ($attrRow->isRetention): ?>
                                    <span class="px-2 py-0.5 rounded bg-amber-50 text-amber-800 font-semibold">
                                        0 Occupied (<?= $attrRow->inPeriodNights ?> / <?= $attrRow->totalNights ?> nights &middot; <?= $attrRow->prorationPercentage() ?>% retained)
                                    </span>
                                <?php else: ?>
                                    <span class="px-2 py-0.5 rounded bg-indigo-50 text-indigo-800 font-semibold">
                                        <?= $attrRow->inPeriodNights ?> / <?= $attrRow->totalNights ?> nights (<?= $attrRow->prorationPercentage() ?>%)
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-right tabular-nums text-gray-600">
                                <div><?= FinancialCurrencyFormatter::formatCop($attrRow->contractNet) ?></div>
                                <?php if ($attrRow->refundedAmount > 0.0): ?>
                                    <div class="text-[10px] text-rose-600">Refunded: <?= FinancialCurrencyFormatter::formatCopCompact($attrRow->refundedAmount) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-right tabular-nums">
                                <?php if ($attrRow->isUnpricedAirbnb): ?>
                                    <a href="/reservations?search=<?= urlencode($attrRow->reservationUid) ?>"
                                       hx-get="/reservations/<?= urlencode($attrRow->reservationUid) ?>/edit"
                                       hx-target="#modal-container"
                                       hx-swap="innerHTML"
                                       class="inline-flex items-center px-2.5 py-1 rounded bg-amber-100 hover:bg-amber-200 text-amber-900 font-bold text-[11px] cursor-pointer">
                                        $0 COP &middot; Set Payout
                                    </a>
                                <?php elseif ($attrRow->isRetention):
                                    $adjustModalParams = array_merge(
                                        ['return_context' => 'financial_report'],
                                        $activeQueryParams
                                    );
                                    $adjustModalUrl = '/reservations/' . urlencode($attrRow->reservationUid)
                                        . '/adjust-settlement?' . http_build_query($adjustModalParams);
                                ?>
                                    <div class="inline-flex items-center justify-end gap-2">
                                        <span class="font-bold text-amber-700"><?= FinancialCurrencyFormatter::formatCop($attrRow->attributedRevenue) ?></span>
                                        <?php if ($canAdjustSettlement): ?>
                                            <button type="button"
                                                    hx-get="<?= htmlspecialchars($adjustModalUrl, ENT_QUOTES, 'UTF-8') ?>"
                                                    hx-target="#modal-container"
                                                    hx-swap="innerHTML"
                                                    title="Adjust cancellation settlement"
                                                    aria-label="Adjust settlement for <?= htmlspecialchars($attrRow->reservationUid, ENT_QUOTES, 'UTF-8') ?>"
                                                    class="inline-flex items-center px-2 py-1 rounded bg-amber-100 hover:bg-amber-200 text-amber-900 border border-amber-300 font-bold text-[11px] transition cursor-pointer">
                                                Adjust
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                <?php else: ?>
                                    <span class="font-bold text-emerald-700"><?= FinancialCurrencyFormatter::formatCop($attrRow->attributedRevenue) ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
