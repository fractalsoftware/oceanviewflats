<?php
/**
 * Unpriced ($0 COP) External Reservation (Airbnb) Host Payout Warning Banner.
 *
 * Rendered on Overview, Attributed Reservations, and Legal Contributions tabs;
 * omitted on the Operational Expenses tab.
 *
 * @var \OceanViewFlats\Domain\Finance\FinancialReportSlice $slice
 */

if ($slice->unpricedAirbnbCount <= 0) {
    return;
}
?>
<div id="unpriced-airbnb-banner" class="bg-amber-50 border border-amber-200 rounded-xl p-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
    <div class="flex items-start space-x-3">
        <span class="inline-flex items-center justify-center w-6 h-6 rounded-full bg-amber-100 text-amber-700 font-bold text-xs shrink-0 mt-0.5">!</span>
        <div>
            <p class="text-xs font-bold text-amber-900">
                <?= $slice->unpricedAirbnbCount ?> External <?= $slice->unpricedAirbnbCount === 1 ? 'Reservation' : 'Reservations' ?> (Airbnb) in this period <?= $slice->unpricedAirbnbCount === 1 ? 'has' : 'have' ?> a $0 COP host payout
            </p>
            <p class="text-[11px] text-amber-800 mt-0.5">
                Included in Occupied Nights (<?= $slice->occupiedNights ?> nights), but excluded from the Average Daily Rate denominator (<?= $slice->pricedOccupiedNights ?> priced nights) so unentered payouts do not depress ADR.
            </p>
        </div>
    </div>
    <div class="flex flex-wrap items-center gap-2 shrink-0">
        <?php foreach ($slice->unpricedAirbnbUids as $unpricedUid): ?>
            <a href="/reservations?search=<?= urlencode($unpricedUid) ?>"
               hx-get="/reservations/<?= urlencode($unpricedUid) ?>/edit"
               hx-target="#modal-container"
               hx-swap="innerHTML"
               class="px-3 py-1.5 rounded-lg bg-amber-600 hover:bg-amber-700 text-white text-xs font-semibold shadow-2xs cursor-pointer">
                Set Host Payout (<?= htmlspecialchars($unpricedUid, ENT_QUOTES, 'UTF-8') ?>)
            </a>
        <?php endforeach; ?>
    </div>
</div>
