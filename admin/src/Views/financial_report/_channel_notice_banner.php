<?php
/**
 * Single Booking Source Channel Contribution Notice Banner.
 *
 * @var \OceanViewFlats\Domain\Finance\FinancialReportViewData $report
 * @var array<string, string> $activeQueryParams
 */

use OceanViewFlats\Domain\Finance\BookingSourceGroup;

if (!$report->isSingleChannelFiltered()) {
    return;
}

$sourceFilter = (string) ($activeQueryParams['source'] ?? 'all');
$selectedSourceGroup = BookingSourceGroup::tryFrom($sourceFilter);
if ($selectedSourceGroup === null) {
    return;
}

$allSourcesQuery = http_build_query(array_merge($activeQueryParams, ['source' => 'all']));
?>
<div id="channel-contribution-notice" class="bg-indigo-50 border border-indigo-200 rounded-xl p-3 text-xs text-indigo-900 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
    <span>
        <strong>Channel Contribution View (<?= htmlspecialchars($selectedSourceGroup->label(), ENT_QUOTES, 'UTF-8') ?>):</strong>
        Revenue, Average Daily Rate, RevPAR, and channel Occupancy % reflect this channel's contribution. Operational Expenses and Net Operating Income are evaluated at the Property/Portfolio (All Sources) level.
    </span>
    <a href="/financial-report?<?= htmlspecialchars($allSourcesQuery, ENT_QUOTES, 'UTF-8') ?>"
       hx-get="/financial-report?<?= htmlspecialchars($allSourcesQuery, ENT_QUOTES, 'UTF-8') ?>"
       hx-target="#financial-report-content"
       hx-swap="outerHTML"
       hx-push-url="true"
       data-action="set-value" data-target-id="source-select" data-target-value="all"
       class="text-indigo-700 underline font-semibold shrink-0 cursor-pointer">
        Show All Sources
    </a>
</div>
