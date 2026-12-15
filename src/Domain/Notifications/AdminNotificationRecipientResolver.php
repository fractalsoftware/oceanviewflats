<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use Throwable;

/**
 * Send-time RBAC-enforcing recipient resolver for Admin Notifications (ADR 0017).
 *
 * - Queries only active admin_users (`is_active = 1`).
 * - Enforces NotificationCategory::isRoleEligible($user['role']) at send-time so demotions
 *   and deactivations take effect immediately even when stale preference rows exist.
 * - Resolves missing preference rows to enabled (true) within the user's role ceiling.
 * - Falls back strictly to RECIPIENT_EMAIL for non-privileged categories if and only if
 *   zero eligible active Admin Users match (never leaks privileged-only categories).
 */
final class AdminNotificationRecipientResolver implements AdminNotificationRecipientResolverInterface
{
    public function __construct(
        private readonly AdminNotificationPreferenceRepositoryInterface $preferenceRepository,
        private readonly ?string $fallbackEmail = null
    ) {
    }

    /**
     * @return list<AdminNotificationRecipient>
     */
    public function resolveRecipients(
        NotificationCategory $category,
        ?string $fallbackEmailOverride = null
    ): array {
        $resolved = [];
        try {
            $activeUsers = $this->preferenceRepository->listActiveAdminUsers();

            $eligibleCandidates = [];
            $candidateIds = [];
            foreach ($activeUsers as $user) {
                if (!$user['is_active']) {
                    continue;
                }
                if ($user['email'] === '' || filter_var($user['email'], FILTER_VALIDATE_EMAIL) === false) {
                    continue;
                }
                if (!$category->isRoleEligible($user['role'])) {
                    continue;
                }

                $eligibleCandidates[] = $user;
                $candidateIds[] = $user['id'];
            }

            if ($eligibleCandidates !== []) {
                $preferencesByUser = $this->preferenceRepository->getRawPreferencesForUsers($candidateIds);

                foreach ($eligibleCandidates as $user) {
                    $userPrefs = $preferencesByUser[$user['id']] ?? [];
                    // Missing preference rows default to ON within the user's role ceiling
                    $isEnabled = $userPrefs[$category->value] ?? true;

                    if ($isEnabled) {
                        $resolved[] = new AdminNotificationRecipient(
                            userId: $user['id'],
                            email: $user['email'],
                            name: $user['name'] !== '' ? $user['name'] : 'Admin',
                            role: $user['role'],
                            isFallback: false
                        );
                    }
                }
            }
        } catch (Throwable $e) {
            $fallbackNote = $category->isPrivilegedOnly()
                ? 'failing closed for privileged category (no RECIPIENT_EMAIL fallback)'
                : 'using emergency fallback';
            error_log(
                "[AdminNotificationRecipientResolver] Recipient lookup unavailable, {$fallbackNote}: "
                . (preg_replace('/[\r\n]+/', ' ', $e->getMessage()) ?? $e->getMessage())
            );
            $resolved = [];
        }

        if ($resolved !== []) {
            return $resolved;
        }

        // Security invariant (ADR 0017): NEVER fall back to shared RECIPIENT_EMAIL for privileged-only
        // categories (financial_parafiscal_reports, payment_security_anomalies).
        if ($category->isPrivilegedOnly()) {
            return [];
        }

        $fallback = $this->resolveFallbackEmail($fallbackEmailOverride);
        if ($fallback !== null) {
            return [AdminNotificationRecipient::fallback($fallback)];
        }

        return [];
    }

    public function isCategoryEnabledForRecipient(
        AdminNotificationRecipient $recipient,
        NotificationCategory $category
    ): bool {
        // Emergency fallback mailbox is not an authenticated privileged Admin User (fail-closed)
        if ($recipient->isFallback || $recipient->userId === null) {
            return false;
        }

        // Re-verify against current database state at send-time
        $user = $this->preferenceRepository->findAdminUserById($recipient->userId);
        if ($user === null || !$user['is_active']) {
            return false;
        }

        return $this->preferenceRepository->isCategoryEnabledForUser(
            adminUserId: $user['id'],
            role: $user['role'],
            category: $category,
            isActive: $user['is_active']
        );
    }

    public function resolveDirectRecipient(int $adminUserId): ?AdminNotificationRecipient
    {
        $user = $this->preferenceRepository->findAdminUserById($adminUserId);
        if ($user === null || !$user['is_active']) {
            return null;
        }

        if ($user['email'] === '' || filter_var($user['email'], FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return new AdminNotificationRecipient(
            userId: $user['id'],
            email: $user['email'],
            name: $user['name'] !== '' ? $user['name'] : 'Admin',
            role: $user['role'],
            isFallback: false
        );
    }

    public function resolveFallbackEmail(?string $explicitFallback = null): ?string
    {
        $candidates = [
            $explicitFallback,
            $this->fallbackEmail,
            $_ENV['RECIPIENT_EMAIL'] ?? null,
            $_SERVER['RECIPIENT_EMAIL'] ?? null,
            getenv('RECIPIENT_EMAIL') ?: null,
            defined('RECIPIENT_EMAIL') ? constant('RECIPIENT_EMAIL') : null,
        ];

        foreach ($candidates as $candidate) {
            if (!is_string($candidate)) {
                continue;
            }
            $trimmed = trim($candidate);
            if ($trimmed !== '' && filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false) {
                return $trimmed;
            }
        }

        return null;
    }
}
