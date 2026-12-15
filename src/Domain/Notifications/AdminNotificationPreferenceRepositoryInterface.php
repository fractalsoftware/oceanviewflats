<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Notifications;

use DateTimeImmutable;

/**
 * Persistence contract for per-Admin User notification preferences and recipient lookups (ADR 0017).
 */
interface AdminNotificationPreferenceRepositoryInterface
{
    /**
     * Returns explicit stored preference rows for a single Admin User, keyed by category value.
     *
     * @return array<string, bool>
     */
    public function getRawPreferencesForUser(int $adminUserId): array;

    /**
     * Batch-loads explicit stored preference rows for multiple Admin Users, keyed by user ID then category value.
     *
     * @param list<int> $adminUserIds
     * @return array<int, array<string, bool>>
     */
    public function getRawPreferencesForUsers(array $adminUserIds): array;

    /**
     * Computes effective boolean preference flags across all canonical categories for a user,
     * applying default-ON within the user's current role ceiling and fail-closed OFF outside it
     * or when the account is inactive.
     *
     * @return array<string, bool>
     */
    public function getEffectivePreferencesForUser(int $adminUserId, string $role, bool $isActive = true): array;

    /**
     * Evaluates whether a single category is effectively enabled for a user at send-time.
     */
    public function isCategoryEnabledForUser(
        int $adminUserId,
        string $role,
        NotificationCategory $category,
        bool $isActive = true
    ): bool;

    /**
     * Persists a single category preference for an Admin User (idempotent upsert).
     */
    public function setUserPreference(
        int $adminUserId,
        NotificationCategory $category,
        bool $isEnabled,
        ?int $updatedBy = null,
        ?DateTimeImmutable $now = null
    ): void;

    /**
     * Persists multiple category preferences for an Admin User.
     *
     * @param array<string, bool> $preferences Map of NotificationCategory::value => bool
     */
    public function saveUserPreferences(
        int $adminUserId,
        array $preferences,
        ?int $updatedBy = null,
        ?DateTimeImmutable $now = null
    ): void;

    /**
     * Finds a single Admin User record by ID.
     *
     * @return array{id: int, email: string, name: string, role: string, is_active: bool}|null
     */
    public function findAdminUserById(int $adminUserId): ?array;

    /**
     * Lists all active Admin Users (`is_active = 1`), ordered deterministically by ID.
     *
     * @return list<array{id: int, email: string, name: string, role: string, is_active: bool}>
     */
    public function listActiveAdminUsers(): array;

    /**
     * Lists all Admin Users (active and inactive), ordered with active users first then by name.
     *
     * @return list<array{id: int, email: string, name: string, role: string, is_active: bool}>
     */
    public function listAllAdminUsers(): array;
}
