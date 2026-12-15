<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * PDO-backed repository for admin_notification_preferences and admin_users recipient lookups.
 *
 * Compatible with both MySQL (PDO::ATTR_EMULATE_PREPARES => false) and SQLite (:memory:).
 */
final class PdoAdminNotificationPreferenceRepository implements AdminNotificationPreferenceRepositoryInterface
{
    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    /**
     * @return array<string, bool>
     */
    public function getRawPreferencesForUser(int $adminUserId): array
    {
        if ($adminUserId <= 0) {
            return [];
        }

        $stmt = $this->pdo->prepare(
            'SELECT category, is_enabled FROM admin_notification_preferences WHERE admin_user_id = :user_id'
        );
        $stmt->execute([':user_id' => $adminUserId]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $preferences = [];
        foreach ($rows as $row) {
            $category = (string) ($row['category'] ?? '');
            if ($category !== '') {
                $preferences[$category] = ((int) ($row['is_enabled'] ?? 0)) === 1;
            }
        }

        return $preferences;
    }

    /**
     * @param list<int> $adminUserIds
     * @return array<int, array<string, bool>>
     */
    public function getRawPreferencesForUsers(array $adminUserIds): array
    {
        $cleanIds = array_values(array_unique(array_filter(
            $adminUserIds,
            static fn (int $id): bool => $id > 0
        )));

        if ($cleanIds === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($cleanIds as $idx => $id) {
            $key = ':uid_' . $idx;
            $placeholders[] = $key;
            $params[$key] = $id;
        }

        $sql = 'SELECT admin_user_id, category, is_enabled '
            . 'FROM admin_notification_preferences '
            . 'WHERE admin_user_id IN (' . implode(', ', $placeholders) . ')';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $grouped = [];
        foreach ($rows as $row) {
            $uid = (int) ($row['admin_user_id'] ?? 0);
            $category = (string) ($row['category'] ?? '');
            if ($uid > 0 && $category !== '') {
                $grouped[$uid][$category] = ((int) ($row['is_enabled'] ?? 0)) === 1;
            }
        }

        return $grouped;
    }

    /**
     * @return array<string, bool>
     */
    public function getEffectivePreferencesForUser(int $adminUserId, string $role, bool $isActive = true): array
    {
        $raw = $isActive ? $this->getRawPreferencesForUser($adminUserId) : [];
        $effective = [];

        foreach (NotificationCategory::cases() as $category) {
            if (!$isActive || !$category->isRoleEligible($role)) {
                $effective[$category->value] = false;
                continue;
            }

            $effective[$category->value] = $raw[$category->value] ?? true;
        }

        return $effective;
    }

    public function isCategoryEnabledForUser(
        int $adminUserId,
        string $role,
        NotificationCategory $category,
        bool $isActive = true
    ): bool {
        if (!$isActive || !$category->isRoleEligible($role)) {
            return false;
        }

        $raw = $this->getRawPreferencesForUser($adminUserId);

        return $raw[$category->value] ?? true;
    }

    public function setUserPreference(
        int $adminUserId,
        NotificationCategory $category,
        bool $isEnabled,
        ?int $updatedBy = null,
        ?DateTimeImmutable $now = null
    ): void {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $timestamp = ($now ?? new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))
            ->setTimezone(new DateTimeZone('America/Bogota'))
            ->format('Y-m-d H:i:s');

        $params = [
            ':admin_user_id' => $adminUserId,
            ':category' => $category->value,
            ':is_enabled' => $isEnabled ? 1 : 0,
            ':updated_by' => $updatedBy,
            ':updated_at' => $timestamp,
        ];

        if ($driver === 'sqlite') {
            $sql = '
                INSERT INTO admin_notification_preferences (
                    admin_user_id,
                    category,
                    is_enabled,
                    updated_by,
                    updated_at
                ) VALUES (
                    :admin_user_id,
                    :category,
                    :is_enabled,
                    :updated_by,
                    :updated_at
                )
                ON CONFLICT(admin_user_id, category) DO UPDATE SET
                    is_enabled = excluded.is_enabled,
                    updated_by = excluded.updated_by,
                    updated_at = excluded.updated_at
            ';
        } else {
            $sql = '
                INSERT INTO `admin_notification_preferences` (
                    `admin_user_id`,
                    `category`,
                    `is_enabled`,
                    `updated_by`,
                    `updated_at`
                ) VALUES (
                    :admin_user_id,
                    :category,
                    :is_enabled,
                    :updated_by,
                    :updated_at
                )
                ON DUPLICATE KEY UPDATE
                    `is_enabled` = VALUES(`is_enabled`),
                    `updated_by` = VALUES(`updated_by`),
                    `updated_at` = VALUES(`updated_at`)
            ';
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    /**
     * @param array<string, bool> $preferences
     */
    public function saveUserPreferences(
        int $adminUserId,
        array $preferences,
        ?int $updatedBy = null,
        ?DateTimeImmutable $now = null
    ): void {
        foreach ($preferences as $rawCategory => $enabled) {
            $category = NotificationCategory::tryFrom($rawCategory);
            if ($category === null) {
                continue;
            }

            $this->setUserPreference(
                adminUserId: $adminUserId,
                category: $category,
                isEnabled: $enabled,
                updatedBy: $updatedBy,
                now: $now
            );
        }
    }

    /**
     * @return array{id: int, email: string, name: string, role: string, is_active: bool}|null
     */
    public function findAdminUserById(int $adminUserId): ?array
    {
        if ($adminUserId <= 0) {
            return null;
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, email, name, role, is_active FROM admin_users WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $adminUserId]);

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return $this->normalizeUserRow($row);
    }

    /**
     * @return list<array{id: int, email: string, name: string, role: string, is_active: bool}>
     */
    public function listActiveAdminUsers(): array
    {
        $stmt = $this->pdo->query(
            'SELECT id, email, name, role, is_active FROM admin_users WHERE is_active = 1 ORDER BY id ASC'
        );
        if ($stmt === false) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map([$this, 'normalizeUserRow'], $rows);
    }

    /**
     * @return list<array{id: int, email: string, name: string, role: string, is_active: bool}>
     */
    public function listAllAdminUsers(): array
    {
        $stmt = $this->pdo->query(
            'SELECT id, email, name, role, is_active FROM admin_users ORDER BY is_active DESC, name ASC, id ASC'
        );
        if ($stmt === false) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map([$this, 'normalizeUserRow'], $rows);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, email: string, name: string, role: string, is_active: bool}
     */
    private function normalizeUserRow(array $row): array
    {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'email' => trim((string) ($row['email'] ?? '')),
            'name' => trim((string) ($row['name'] ?? '')),
            'role' => strtolower(trim((string) ($row['role'] ?? 'viewer'))),
            'is_active' => ((int) ($row['is_active'] ?? 0)) === 1,
        ];
    }
}
