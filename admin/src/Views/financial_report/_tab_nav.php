<?php
/**
 * Top-Level 4-Tab Navigation Partial for Financial Report (#financial-report-tab-nav).
 *
 * @var array<string, string> $activeQueryParams
 * @var string $activeTab
 * @var int $expensesCount
 * @var int $reservationsCount
 * @var bool $oob
 */

$oobAttr = !empty($oob) ? ' hx-swap-oob="outerHTML"' : '';
$baseQueryParams = $activeQueryParams;
unset($baseQueryParams['tab']);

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
            $tabQuery = http_build_query(array_merge($baseQueryParams, ['tab' => $tabKey]));
        ?>
            <a href="/financial-report?<?= htmlspecialchars($tabQuery, ENT_QUOTES, 'UTF-8') ?>"
               hx-get="/financial-report?<?= htmlspecialchars($tabQuery, ENT_QUOTES, 'UTF-8') ?>"
               hx-target="#financial-report-content"
               hx-swap="outerHTML"
               hx-push-url="true"
               <?= $isActive ? 'aria-current="page"' : '' ?>
               data-financial-tab="<?= htmlspecialchars($tabKey, ENT_QUOTES, 'UTF-8') ?>"
               class="inline-flex items-center px-3.5 py-2 rounded-lg text-xs font-semibold transition cursor-pointer <?= $isActive ? 'bg-indigo-600 text-white shadow-2xs' : 'text-gray-600 hover:text-gray-900 hover:bg-gray-100' ?>">
                <?= htmlspecialchars($tabItem['label'], ENT_QUOTES, 'UTF-8') ?>
            </a>
        <?php endforeach; ?>
    </div>
</nav>
