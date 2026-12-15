<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

/**
 * Immutable PII-free record from the admin_notification_deliveries ledger (ADR 0017).
 */
final class AdminNotificationDeliveryRecord
{
    public function __construct(
        public readonly ?int $id,
        public readonly string $dedupeKey,
        public readonly string $recipientScope,
        public readonly string $category,
        public readonly string $eventType,
        public readonly ?int $recipientUserId,
        public readonly string $recipientEmailMasked,
        public readonly string $subject,
        public readonly string $status,
        public readonly ?string $errorMessage,
        public readonly string $createdAt
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            dedupeKey: (string) ($row['dedupe_key'] ?? ''),
            recipientScope: (string) ($row['recipient_scope'] ?? ''),
            category: (string) ($row['category'] ?? ''),
            eventType: (string) ($row['event_type'] ?? ''),
            recipientUserId: isset($row['recipient_user_id'])
                ? (int) $row['recipient_user_id']
                : null,
            recipientEmailMasked: (string) ($row['recipient_email_masked'] ?? ''),
            subject: (string) ($row['subject'] ?? ''),
            status: (string) ($row['status'] ?? ''),
            errorMessage: isset($row['error_message'])
                ? (string) $row['error_message']
                : null,
            createdAt: (string) ($row['created_at'] ?? '')
        );
    }

    /**
     * @return array{
     *     id: int|null,
     *     dedupe_key: string,
     *     recipient_scope: string,
     *     category: string,
     *     event_type: string,
     *     recipient_user_id: int|null,
     *     recipient_email_masked: string,
     *     subject: string,
     *     status: string,
     *     error_message: string|null,
     *     created_at: string
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'dedupe_key' => $this->dedupeKey,
            'recipient_scope' => $this->recipientScope,
            'category' => $this->category,
            'event_type' => $this->eventType,
            'recipient_user_id' => $this->recipientUserId,
            'recipient_email_masked' => $this->recipientEmailMasked,
            'subject' => $this->subject,
            'status' => $this->status,
            'error_message' => $this->errorMessage,
            'created_at' => $this->createdAt,
        ];
    }
}
