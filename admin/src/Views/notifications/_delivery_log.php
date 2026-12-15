<?php
/**
 * @var list<array{
 *     id: int|null,
 *     created_at: string,
 *     category: string,
 *     category_label: string,
 *     event_type: string,
 *     is_test: bool,
 *     recipient_email_masked: string,
 *     is_fallback: bool,
 *     subject: string,
 *     status: string,
 *     error_message: string|null
 * }> $deliveries
 * @var string $selectedCategory
 * @var string $selectedStatus
 * @var int $limit
 */

$getStatusBadgeClass = static function (string $status): string {
    return match ($status) {
        'sent' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
        'failed' => 'bg-rose-50 text-rose-700 border-rose-200',
        'suppressed' => 'bg-amber-50 text-amber-800 border-amber-200',
        default => 'bg-gray-100 text-gray-700 border-gray-200',
    };
};

$count = count($deliveries);
?>

<div class="rounded-xl border border-gray-200 overflow-hidden bg-white"
     data-delivery-log-count="<?= $count ?>"
     data-delivery-filter-category="<?= htmlspecialchars($selectedCategory, ENT_QUOTES, 'UTF-8') ?>"
     data-delivery-filter-status="<?= htmlspecialchars($selectedStatus, ENT_QUOTES, 'UTF-8') ?>">

    <?php if ($count === 0): ?>
        <div class="p-8 text-center">
            <h3 class="text-sm font-semibold text-gray-900">No notification deliveries found</h3>
            <p class="text-xs text-gray-500 mt-1 max-w-md mx-auto">
                No recent Admin Notification delivery rows matched the selected filters. Send a test digest above or clear filters to inspect delivery history.
            </p>
        </div>
    <?php else: ?>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-left text-xs text-gray-600">
                <thead class="bg-gray-50 text-2xs uppercase tracking-wider text-gray-500 font-semibold border-b border-gray-200">
                    <tr>
                        <th scope="col" class="py-3 pl-4 pr-3">Timestamp (COT)</th>
                        <th scope="col" class="px-3 py-3">Category &amp; Event</th>
                        <th scope="col" class="px-3 py-3">Recipient (Masked)</th>
                        <th scope="col" class="px-3 py-3">Subject</th>
                        <th scope="col" class="py-3 pl-3 pr-4 text-right">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 bg-white">
                    <?php foreach ($deliveries as $row): ?>
                        <?php $statusClass = $getStatusBadgeClass($row['status']); ?>
                        <tr class="hover:bg-gray-50/75 transition-colors"
                            data-delivery-status="<?= htmlspecialchars($row['status'], ENT_QUOTES, 'UTF-8') ?>"
                            data-delivery-category="<?= htmlspecialchars($row['category'], ENT_QUOTES, 'UTF-8') ?>">
                            <td class="py-3 pl-4 pr-3 whitespace-nowrap">
                                <div class="font-medium text-gray-900">
                                    <?= htmlspecialchars($row['created_at'], ENT_QUOTES, 'UTF-8') ?>
                                </div>
                                <?php if ($row['id'] !== null): ?>
                                    <div class="text-2xs text-gray-400">
                                        #<?= (int) $row['id'] ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="px-3 py-3 whitespace-nowrap">
                                <div class="flex items-center gap-1.5">
                                    <span class="font-medium text-gray-900">
                                        <?= htmlspecialchars($row['category_label'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                    <?php if ($row['is_test']): ?>
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-2xs font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200">
                                            TEST
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <div class="text-2xs font-mono text-gray-400 mt-0.5">
                                    <?= htmlspecialchars($row['event_type'], ENT_QUOTES, 'UTF-8') ?>
                                </div>
                            </td>
                            <td class="px-3 py-3 whitespace-nowrap">
                                <div class="flex items-center gap-1.5">
                                    <span class="font-mono text-xs text-gray-700" data-delivery-recipient-masked="true">
                                        <?= htmlspecialchars($row['recipient_email_masked'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                    <?php if ($row['is_fallback']): ?>
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-2xs font-medium bg-amber-50 text-amber-800 border border-amber-200">
                                            Fallback
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="px-3 py-3 max-w-md">
                                <div class="text-xs text-gray-900 font-medium truncate" title="<?= htmlspecialchars($row['subject'], ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($row['subject'], ENT_QUOTES, 'UTF-8') ?>
                                </div>
                                <?php if ($row['error_message'] !== null && $row['error_message'] !== ''): ?>
                                    <div class="text-2xs text-rose-600 mt-0.5 truncate" title="<?= htmlspecialchars($row['error_message'], ENT_QUOTES, 'UTF-8') ?>">
                                        Error: <?= htmlspecialchars($row['error_message'], ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="py-3 pl-3 pr-4 whitespace-nowrap text-right">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-md text-2xs font-semibold uppercase border <?= $statusClass ?>">
                                    <?= htmlspecialchars($row['status'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="px-4 py-2.5 bg-gray-50 border-t border-gray-100 flex items-center justify-between text-2xs text-gray-500">
            <span>Showing <?= $count ?> recent <?= $count === 1 ? 'delivery' : 'deliveries' ?> (latest <?= $limit ?> max)</span>
            <span>PII-free ledger &middot; masked addresses only</span>
        </div>
    <?php endif; ?>
</div>
