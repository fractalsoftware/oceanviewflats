<?php
/**
 * @var string $preferencesFormHtml
 * @var array<string, mixed> $currentUser
 * @var string $effectiveRole
 * @var bool $hasEditableCategories
 * @var bool $isActive
 * @var bool $isPrivilegedOperator
 * @var string|null $teamRecipientsHtml
 * @var string|null $deliveryLogHtml
 * @var string|null $testPreviewHtml
 * @var string $selectedDeliveryCategory
 * @var string $selectedDeliveryStatus
 * @var list<array{value: string, label: string}> $deliveryCategoryOptions
 */

$isPrivileged = $isPrivilegedOperator;
$selectedCat = $selectedDeliveryCategory;
$selectedStat = $selectedDeliveryStatus;
$catOptions = $deliveryCategoryOptions;
?>

<div class="space-y-6">

    <!-- Page Title & Header Bar -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 tracking-tight">Notification Preferences</h1>
            <p class="text-xs text-gray-500 mt-1">
                Manage your individual Admin Notification email subscriptions across categories permitted by your role ceiling.
            </p>
        </div>
        <div class="flex items-center gap-2">
            <span class="inline-flex items-center text-xs text-gray-600 bg-white border border-gray-200 px-3 py-1.5 rounded-lg shadow-2xs">
                <span class="w-2 h-2 rounded-full <?= $isActive && $hasEditableCategories ? 'bg-emerald-500' : 'bg-gray-400' ?> mr-2"></span>
                Role Ceiling: <strong class="ml-1 uppercase text-gray-900"><?= htmlspecialchars($effectiveRole, ENT_QUOTES, 'UTF-8') ?></strong>
            </span>
        </div>
    </div>

    <!-- Self-Service Preferences Card -->
    <section class="bg-white p-5 sm:p-6 rounded-xl border border-gray-200 shadow-2xs" aria-labelledby="self-service-preferences-heading">
        <div class="mb-4">
            <h2 id="self-service-preferences-heading" class="text-base font-semibold text-gray-900">
                My Email Subscriptions
            </h2>
            <p class="text-xs text-gray-500 mt-0.5">
                Notifications are delivered individually to
                <span class="font-medium text-gray-700"><?= htmlspecialchars((string) ($currentUser['email'] !== '' ? $currentUser['email'] : 'your account email'), ENT_QUOTES, 'UTF-8') ?></span>
                without shared recipient headers.
            </p>
        </div>

        <div id="self-service-preferences-container">
            <?= $preferencesFormHtml ?>
        </div>
    </section>

    <?php if ($isPrivileged): ?>
        <!-- Privileged Panel 1: Send Test / Preview -->
        <?php if (!empty($testPreviewHtml)): ?>
            <section id="test-preview-section"
                     data-privileged-panel="test-preview"
                     class="bg-white p-5 sm:p-6 rounded-xl border border-gray-200 shadow-2xs"
                     aria-labelledby="test-preview-heading">
                <div class="mb-4">
                    <h2 id="test-preview-heading" class="text-base font-semibold text-gray-900">
                        Send Test / Preview
                    </h2>
                    <p class="text-xs text-gray-500 mt-0.5">
                        Dispatch an on-demand digest preview directly to your own email address to verify mail transport and HTML rendering without affecting scheduled cron runs.
                    </p>
                </div>

                <div id="test-preview-container">
                    <?= $testPreviewHtml ?>
                </div>
            </section>
        <?php endif; ?>

        <!-- Privileged Panel 2: Team Recipients -->
        <?php if (!empty($teamRecipientsHtml)): ?>
            <?= $teamRecipientsHtml ?>
        <?php endif; ?>

        <!-- Privileged Panel 3: Recent Delivery Log -->
        <?php if ($deliveryLogHtml !== null): ?>
            <section id="delivery-log-section"
                     data-privileged-panel="delivery-log"
                     class="bg-white p-5 sm:p-6 rounded-xl border border-gray-200 shadow-2xs"
                     aria-labelledby="delivery-log-heading">
                <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4 mb-4">
                    <div>
                        <h2 id="delivery-log-heading" class="text-base font-semibold text-gray-900">
                            Recent Delivery Log
                        </h2>
                        <p class="text-xs text-gray-500 mt-0.5">
                            Latest 50 Admin Notification deliveries across all categories. Recipient addresses are masked and subjects contain zero raw guest PII.
                        </p>
                    </div>

                    <form id="delivery-log-filter-form"
                          method="GET"
                          action="/notifications"
                          hx-get="/notifications"
                          hx-target="#delivery-log-container"
                          hx-swap="innerHTML"
                          hx-trigger="submit, change from:select"
                          class="flex flex-wrap items-end gap-2.5">
                        <input type="hidden" name="partial" value="delivery_log">
                        <div>
                            <label for="delivery-category-filter" class="block text-2xs font-semibold text-gray-500 uppercase tracking-wider mb-1">
                                Category
                            </label>
                            <select id="delivery-category-filter"
                                    name="delivery_category"
                                    class="block py-1.5 px-2.5 bg-gray-50 border border-gray-200 rounded-lg text-xs font-medium text-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:bg-white transition">
                                <option value="all" <?= $selectedCat === 'all' ? 'selected' : '' ?>>All Categories</option>
                                <?php foreach ($catOptions as $opt): ?>
                                    <option value="<?= htmlspecialchars($opt['value'], ENT_QUOTES, 'UTF-8') ?>" <?= $selectedCat === $opt['value'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($opt['label'], ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div>
                            <label for="delivery-status-filter" class="block text-2xs font-semibold text-gray-500 uppercase tracking-wider mb-1">
                                Status
                            </label>
                            <select id="delivery-status-filter"
                                    name="delivery_status"
                                    class="block py-1.5 px-2.5 bg-gray-50 border border-gray-200 rounded-lg text-xs font-medium text-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:bg-white transition">
                                <option value="all" <?= $selectedStat === 'all' ? 'selected' : '' ?>>All Statuses</option>
                                <option value="sent" <?= $selectedStat === 'sent' ? 'selected' : '' ?>>Sent</option>
                                <option value="failed" <?= $selectedStat === 'failed' ? 'selected' : '' ?>>Failed</option>
                                <option value="suppressed" <?= $selectedStat === 'suppressed' ? 'selected' : '' ?>>Suppressed</option>
                            </select>
                        </div>

                        <button type="submit"
                                class="inline-flex items-center px-3 py-1.5 rounded-lg text-xs font-medium text-gray-700 bg-gray-100 hover:bg-gray-200 border border-gray-200 transition cursor-pointer">
                            Filter
                        </button>

                        <?php if ($selectedCat !== 'all' || $selectedStat !== 'all'): ?>
                            <a href="/notifications"
                               class="inline-flex items-center px-2.5 py-1.5 rounded-lg text-xs font-medium text-gray-500 hover:text-gray-700 hover:bg-gray-100 transition">
                                Reset
                            </a>
                        <?php endif; ?>
                    </form>
                </div>

                <div id="delivery-log-container">
                    <?= $deliveryLogHtml ?>
                </div>
            </section>
        <?php endif; ?>
    <?php endif; ?>

    <!-- Delivery & Privacy Invariants Summary -->
    <section class="bg-white p-5 rounded-xl border border-gray-200 shadow-2xs" aria-labelledby="notification-policy-heading">
        <h2 id="notification-policy-heading" class="text-sm font-semibold text-gray-900 mb-3">
            Delivery &amp; Privacy Guarantees (ADR 0017 &amp; Law 1581)
        </h2>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs text-gray-600">
            <div class="p-3.5 rounded-lg bg-gray-50 border border-gray-100">
                <p class="font-semibold text-gray-900 mb-1">Send-Time RBAC Enforcement</p>
                <p>Eligibility is re-checked against active account status and role ceilings at send-time so demotions or deactivations apply immediately.</p>
            </div>
            <div class="p-3.5 rounded-lg bg-gray-50 border border-gray-100">
                <p class="font-semibold text-gray-900 mb-1">Individual &amp; Idempotent Delivery</p>
                <p>Every eligible operator receives a separate email with database-enforced deduplication and per-recipient failure isolation.</p>
            </div>
            <div class="p-3.5 rounded-lg bg-gray-50 border border-gray-100">
                <p class="font-semibold text-gray-900 mb-1">Masked PII &amp; Audit Trail</p>
                <p>Reservation notices mask guest contact and document details, delivery logs store masked recipient addresses only, and preference edits are audited.</p>
            </div>
        </div>
    </section>

</div>
