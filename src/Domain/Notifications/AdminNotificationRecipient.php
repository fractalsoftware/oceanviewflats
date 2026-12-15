<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use OceanViewFlats\Domain\Security\PiiMasker;

/**
 * Immutable resolved recipient for an individual Admin Notification dispatch (ADR 0017).
 */
final class AdminNotificationRecipient
{
    public const FALLBACK_SCOPE = 'fallback';

    public function __construct(
        public readonly ?int $userId,
        public readonly string $email,
        public readonly string $name,
        public readonly string $role,
        public readonly bool $isFallback = false
    ) {
    }

    public static function fallback(string $email): self
    {
        return new self(
            userId: null,
            email: trim($email),
            name: 'Emergency Fallback Mailbox',
            role: 'fallback',
            isFallback: true
        );
    }

    /**
     * Returns the MySQL NULL-safe recipient scope key used in admin_notification_deliveries.
     */
    public function recipientScope(): string
    {
        if ($this->isFallback || $this->userId === null) {
            return self::FALLBACK_SCOPE;
        }

        return 'user:' . $this->userId;
    }

    /**
     * Returns the ADR 0012 masked recipient email for PII-free delivery ledger storage and logs.
     */
    public function maskedEmail(): string
    {
        $masked = PiiMasker::maskEmail($this->email);

        return ($masked !== null && $masked !== '') ? $masked : '****';
    }

    /**
     * Returns true when this recipient is an authenticated privileged Admin User (superadmin/admin).
     */
    public function isPrivileged(): bool
    {
        if ($this->isFallback || $this->userId === null) {
            return false;
        }

        $normalized = strtolower(trim($this->role));

        return $normalized === 'superadmin' || $normalized === 'admin';
    }
}
