<?php
/**
 * Top-Level 4-Tab Navigation Partial for Financial Report (#financial-report-tab-nav).
 *
 * @var \OceanViewFlats\Domain\Finance\FinancialReportFilter $filterModel
 * @var int $expensesCount
 * @var int $reservationsCount
 * @var array{count: int, overdue_count: int, severity: ?\OceanViewFlats\Domain\Reservation\Dashboard\AlertSeverity, total_contribution: float} $pendingParafiscalAlert
 * @var bool $oob
 */

use OceanViewFlats\Domain\Reservation\Dashboard\AlertSeverity;

$oobAttr = !empty($oob) ? ' hx-swap-oob="outerHTML"' : '';
$activeTab = $filterModel->tab;
$pendingCount = $pendingParafiscalAlert['count'];
$pendingSeverity = $pendingParafiscalAlert['severity'];

$tabs = [
    [
        'key' => 'overview',
        'label' => 'Overview',
    ],
    [
        'key' => 'expenses',
        'label' => sprintf('Operational Expenses (%d)', $expensesCount),
    ],
    [
        'key' => 'reservations',
        'label' => sprintf('Attributed Reservations (%d)', $reservationsCount),
    ],
    [
        'key' => 'legal',
        'label' => 'Legal Contributions',
    ],
];
?>
<nav id="financial-report-tab-nav"
     aria-label="Financial Report Sections"
     class="bg-white rounded-xl border border-gray-200 p-1.5 shadow-2xs"<?= $oobAttr ?>>
    <div class="flex flex-wrap items-center gap-1.5">
        <?php foreach ($tabs as $tabItem):
            $tabKey = $tabItem['key'];
            $isActive = ($activeTab === $tabKey);
            $tabQuery = http_build_query($filterModel->queryParamsForTab($tabKey));
            $showLegalBadge = ($tabKey === 'legal' && $pendingCount > 0 && $pendingSeverity !== null);
            $isCriticalBadge = ($pendingSeverity === AlertSeverity::CRITICAL);
            $badgeClasses = $isCriticalBadge
                ? 'bg-rose-600 text-white'
                : 'bg-amber-500 text-white';
            $badgeSeverityAttr = $isCriticalBadge ? 'critical' : 'warning';
        ?>
            <a href="/financial-report?<?= htmlspecialchars($tabQuery, ENT_QUOTES, 'UTF-8') ?>"
               hx-get="/financial-report?<?= htmlspecialchars($tabQuery, ENT_QUOTES, 'UTF-8') ?>"
               hx-target="#financial-report-content"
               hx-swap="outerHTML"
               hx-push-url="true"
               <?= $isActive ? 'aria-current="page"' : '' ?>
               data-financial-tab="<?= htmlspecialchars($tabKey, ENT_QUOTES, 'UTF-8') ?>"
               class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg text-xs font-semibold transition cursor-pointer <?= $isActive ? 'bg-indigo-600 text-white shadow-2xs' : 'text-gray-600 hover:text-gray-900 hover:bg-gray-100' ?>">
                <span><?= htmlspecialchars($tabItem['label'], ENT_QUOTES, 'UTF-8') ?></span>
                <?php if ($showLegalBadge): ?>
                    <span data-parafiscal-alert-badge="<?= htmlspecialchars($badgeSeverityAttr, ENT_QUOTES, 'UTF-8') ?>"
                          title="<?= htmlspecialchars(sprintf('%d unsettled closed FONTUR Parafiscal %s', $pendingCount, $pendingCount === 1 ? 'declaration' : 'declarations'), ENT_QUOTES, 'UTF-8') ?>"
                          class="inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-[10px] font-bold leading-none <?= $badgeClasses ?>">
                        <?= $pendingCount ?>
                    </span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </div>
</nav>
