<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

/**
 * Immutable summary returned by AdminNotificationServiceInterface dispatches.
 */
final class AdminNotificationDispatchResult
{
    /**
     * @param list<array{
     *     recipient_scope: string,
     *     recipient_user_id: int|null,
     *     email_masked: string,
     *     status: string,
     *     subject: string|null,
     *     reason: string|null,
     *     error: string|null
     * }> $recipientOutcomes
     */
    public function __construct(
        public readonly string $dedupeKey,
        public readonly NotificationCategory $category,
        public readonly string $eventType,
        public readonly int $sentCount,
        public readonly int $failedCount,
        public readonly int $suppressedCount,
        public readonly int $skippedDuplicateCount,
        public readonly bool $usedFallback,
        public readonly bool $dryRun = false,
        public readonly array $recipientOutcomes = []
    ) {
    }

    public function hasDeliveries(): bool
    {
        return $this->sentCount > 0;
    }

    public function hasFailures(): bool
    {
        return $this->failedCount > 0;
    }

    public function totalAttempted(): int
    {
        return $this->sentCount + $this->failedCount;
    }
}
