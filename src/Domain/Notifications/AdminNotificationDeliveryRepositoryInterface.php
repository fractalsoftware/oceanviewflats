<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;

/**
 * Persistence contract for the PII-free admin_notification_deliveries ledger (ADR 0017).
 *
 * Supports per-(dedupe_key, recipient_scope) idempotency, cooldown/throttle windows,
 * alert state tracking, and Recent Delivery Log browsing.
 */
interface AdminNotificationDeliveryRepositoryInterface
{
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SUPPRESSED = 'suppressed';

    /**
     * Internal event_type used for per-recipient alert-state tracking markers
     * (e.g. info_alert_seen:<id>, alert_severity:<id>:<severity>) excluded from
     * operator-facing Recent Delivery Log queries.
     */
    public const EVENT_TYPE_ALERT_STATE = 'operational_alert_state';

    public function findByDedupeKeyAndScope(string $dedupeKey, string $recipientScope): ?AdminNotificationDeliveryRecord;

    /**
     * Checks whether a delivery record exists for the given (dedupe_key, recipient_scope) pair.
     *
     * @param list<string>|null $statuses Optional status filter; null matches any recorded status.
     */
    public function hasDelivery(string $dedupeKey, string $recipientScope, ?array $statuses = null): bool;

    /**
     * Checks whether any delivery record exists for the given dedupe_key across all recipient scopes.
     *
     * @param list<string>|null $statuses Optional status filter; null matches any recorded status.
     */
    public function hasDedupeKey(string $dedupeKey, ?array $statuses = null): bool;

    /**
     * Checks whether a recent delivery exists for cooldown/throttle enforcement.
     *
     * @param list<string> $statuses
     */
    public function hasRecentDelivery(
        string $eventType,
        DateTimeImmutable $since,
        ?string $dedupeKeyPrefix = null,
        ?string $recipientScope = null,
        array $statuses = [self::STATUS_SENT]
    ): bool;

    /**
     * Counts recent deliveries matching the event type and optional dedupe_key prefix since the given timestamp.
     *
     * @param list<string>|null $statuses
     */
    public function countRecentDeliveries(
        string $eventType,
        DateTimeImmutable $since,
        ?string $dedupeKeyPrefix = null,
        ?array $statuses = null
    ): int;

    /**
     * Returns the most recent delivery record matching a dedupe_key prefix (and optional recipient scope/status filter).
     *
     * @param list<string>|null $statuses
     */
    public function findLatestByDedupeKeyPrefix(
        string $dedupeKeyPrefix,
        ?string $recipientScope = null,
        ?array $statuses = null
    ): ?AdminNotificationDeliveryRecord;

    /**
     * Records a PII-free delivery entry in admin_notification_deliveries.
     */
    public function record(
        string $dedupeKey,
        string $recipientScope,
        NotificationCategory $category,
        string $eventType,
        ?int $recipientUserId,
        string $recipientEmailMasked,
        string $subject,
        string $status,
        ?string $errorMessage = null,
        ?DateTimeImmutable $createdAt = null
    ): AdminNotificationDeliveryRecord;

    /**
     * Lists recent delivery records ordered newest-first, with optional category and status filters.
     *
     * @return list<AdminNotificationDeliveryRecord>
     */
    public function listRecent(
        int $limit = 50,
        ?string $category = null,
        ?string $status = null
    ): array;
}
