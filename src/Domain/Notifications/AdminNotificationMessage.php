<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

/**
 * Immutable rendered notification payload for a single Admin Notification recipient.
 */
final class AdminNotificationMessage
{
    /**
     * @param array<string, string> $headers Optional additional mail headers (never Cc/Bcc)
     * @param ?string $ledgerSubject Optional PII-free subject stored in admin_notification_deliveries (defaults to $subject)
     */
    public function __construct(
        public readonly string $subject,
        public readonly string $htmlBody,
        public readonly array $headers = [],
        public readonly ?string $ledgerSubject = null
    ) {
    }

    public function effectiveLedgerSubject(): string
    {
        $candidate = $this->ledgerSubject !== null && trim($this->ledgerSubject) !== ''
            ? $this->ledgerSubject
            : $this->subject;

        return trim($candidate);
    }
}
