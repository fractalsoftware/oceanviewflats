<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;

/**
 * Core application port for dispatching RBAC-scoped, individual, idempotent,
 * failure-isolated Admin Notifications backed by a PII-free delivery ledger (ADR 0017).
 */
interface AdminNotificationServiceInterface
{
    /**
     * Dispatches an identical notification message individually to every resolved eligible recipient
     * for the given category.
     *
     * @param array<string, string> $headers
     */
    public function dispatch(
        NotificationCategory $category,
        string $eventType,
        string $dedupeKey,
        string $subject,
        string $htmlBody,
        array $headers = [],
        ?string $ledgerSubject = null,
        bool $force = false,
        bool $dryRun = false,
        ?int $cooldownSeconds = null,
        ?string $cooldownDedupePrefix = null,
        ?DateTimeImmutable $now = null
    ): AdminNotificationDispatchResult;

    /**
     * Dispatches a notification using a per-recipient builder callback (for personalized RBAC-filtered
     * payloads and quiet-day suppression such as the Daily Operational Digest).
     *
     * Returning null from $messageBuilder suppresses delivery for that recipient.
     *
     * @param callable(AdminNotificationRecipient): ?AdminNotificationMessage $messageBuilder
     */
    public function dispatchPerRecipient(
        NotificationCategory $category,
        string $eventType,
        string $dedupeKey,
        callable $messageBuilder,
        bool $force = false,
        bool $dryRun = false,
        bool $recordSuppressed = false,
        ?DateTimeImmutable $now = null
    ): AdminNotificationDispatchResult;

    /**
     * Dispatches a notification directly to a single specified recipient (e.g. manual Send Test / Preview
     * to the acting privileged Admin User without mutating scheduled period idempotency keys).
     *
     * @param array<string, string> $headers
     */
    public function dispatchToRecipient(
        AdminNotificationRecipient $recipient,
        NotificationCategory $category,
        string $eventType,
        string $dedupeKey,
        string $subject,
        string $htmlBody,
        array $headers = [],
        ?string $ledgerSubject = null,
        bool $force = false,
        bool $dryRun = false,
        ?DateTimeImmutable $now = null
    ): AdminNotificationDispatchResult;
}
