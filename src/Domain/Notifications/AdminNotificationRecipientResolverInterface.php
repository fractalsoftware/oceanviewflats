<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

/**
 * Resolves eligible active Admin Users for an Admin Notification category at send-time,
 * enforcing role ceilings, default-ON preference resolution, and emergency RECIPIENT_EMAIL fallback (ADR 0017).
 */
interface AdminNotificationRecipientResolverInterface
{
    /**
     * Resolves all eligible recipients for the given category.
     *
     * Returns active Admin Users whose current role is permitted and whose preference is enabled
     * (defaulting to ON when no preference row exists). Falls back strictly to RECIPIENT_EMAIL
     * if and only if zero active eligible Admin Users resolve.
     *
     * @return list<AdminNotificationRecipient>
     */
    public function resolveRecipients(
        NotificationCategory $category,
        ?string $fallbackEmailOverride = null
    ): array;

    /**
     * Evaluates whether a specific resolved recipient is currently eligible for and subscribed to
     * an additional category (e.g. checking financial_parafiscal_reports inside Operational Digest).
     */
    public function isCategoryEnabledForRecipient(
        AdminNotificationRecipient $recipient,
        NotificationCategory $category
    ): bool;

    /**
     * Resolves a single active Admin User directly by ID (e.g. for privileged Send Test / Preview).
     */
    public function resolveDirectRecipient(int $adminUserId): ?AdminNotificationRecipient;

    /**
     * Resolves the configured emergency fallback mailbox (RECIPIENT_EMAIL), or null when unavailable.
     */
    public function resolveFallbackEmail(?string $explicitFallback = null): ?string;
}
