<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Views;

use OceanViewFlats\Admin\Auth\AdminRole;
use OceanViewFlats\Admin\Auth\AdminSessionUser;
use OceanViewFlats\Admin\Http\Router;

/**
 * Immutable presentation model for the Admin Console top navigation bar,
 * desktop Admin User dropdown, and mobile hamburger drawer.
 *
 * Centralizes Admin User normalization, fail-closed AdminRole resolution,
 * role-tinted badge classes, the shared primary and Admin User account menu
 * definitions, RBAC filtering, and active-route prefix matching so
 * `layout.php` stays thin.
 */
final class AdminNavigationPresenter
{
    /**
     * Single shared source of truth for desktop and mobile primary navigation items.
     *
     * @var list<array{label: string, href: string, prefixes: list<string>, privileged: bool}>
     */
    private const NAVIGATION_ITEMS = [
        [
            'label' => 'Dashboard',
            'href' => '/',
            'prefixes' => ['/', '/dashboard'],
            'privileged' => false,
        ],
        [
            'label' => 'Reservations',
            'href' => '/reservations',
            'prefixes' => ['/reservations'],
            'privileged' => false,
        ],
        [
            'label' => 'Rates',
            'href' => '/rates',
            'prefixes' => ['/rates'],
            'privileged' => false,
        ],
        [
            'label' => 'Calendar Blocks',
            'href' => '/calendar-blocks',
            'prefixes' => ['/calendar-blocks', '/calendar/blocks'],
            'privileged' => false,
        ],
        [
            'label' => 'Financial Report',
            'href' => '/financial-report',
            'prefixes' => ['/financial-report'],
            'privileged' => true,
        ],
        [
            'label' => 'Audit Logs',
            'href' => '/audit-logs',
            'prefixes' => ['/audit-logs'],
            'privileged' => true,
        ],
    ];

    /**
     * Single shared source of truth for desktop Admin User dropdown and mobile
     * drawer account menu links.
     *
     * @var list<array{label: string, href: string, prefixes: list<string>, privileged: bool}>
     */
    private const USER_MENU_ITEMS = [
        [
            'label' => 'Notifications',
            'href' => '/notifications',
            'prefixes' => ['/notifications'],
            'privileged' => false,
        ],
    ];

    /**
     * @param list<array{label: string, href: string, privileged: bool, active: bool}> $navigationItems
     * @param list<array{label: string, href: string, privileged: bool, active: bool}> $userMenuItems
     */
    private function __construct(
        public readonly string $userName,
        public readonly string $userEmail,
        public readonly AdminRole $userRole,
        public readonly string $userInitials,
        public readonly string $userAvatarData,
        public readonly string $roleBadgeClasses,
        public readonly array $navigationItems,
        public readonly array $userMenuItems,
        public readonly bool $hasActiveUserMenuItem
    ) {
    }

    /**
     * Builds a presenter from the `$currentUser` and `$currentRoute` view payload
     * passed to `ViewRenderer::render()`.
     *
     * @param array<string, mixed> $currentUser
     */
    public static function fromViewData(array $currentUser, string $currentRoute = ''): self
    {
        $rawName = is_string($currentUser['name'] ?? null) ? trim($currentUser['name']) : '';
        $userName = $rawName !== '' ? $rawName : 'Admin';
        $userEmail = is_string($currentUser['email'] ?? null) ? trim($currentUser['email']) : '';
        $userId = AdminAvatarData::normalizePositiveId($currentUser['id'] ?? null);
        $userRole = AdminRole::fromRaw($currentUser['role'] ?? null);

        $normalizedRoute = $currentRoute !== '' ? Router::normalizePath($currentRoute) : '';
        $isPrivileged = $userRole->isPrivileged();

        $navigationItems = self::buildVisibleItems(self::NAVIGATION_ITEMS, $isPrivileged, $normalizedRoute);
        $userMenuItems = self::buildVisibleItems(self::USER_MENU_ITEMS, $isPrivileged, $normalizedRoute);
        $hasActiveUserMenuItem = false;
        foreach ($userMenuItems as $menuItem) {
            if ($menuItem['active']) {
                $hasActiveUserMenuItem = true;
                break;
            }
        }

        return new self(
            userName: $userName,
            userEmail: $userEmail,
            userRole: $userRole,
            userInitials: AdminSessionUser::deriveInitials($userName),
            userAvatarData: AdminAvatarData::forIdentity($userEmail, $userId, $rawName),
            roleBadgeClasses: self::resolveRoleBadgeClasses($userRole),
            navigationItems: $navigationItems,
            userMenuItems: $userMenuItems,
            hasActiveUserMenuItem: $hasActiveUserMenuItem
        );
    }

    public static function resolveRoleBadgeClasses(AdminRole $role): string
    {
        return match ($role) {
            AdminRole::SUPERADMIN,
            AdminRole::ADMIN => 'bg-indigo-50 text-indigo-700 border border-indigo-200',
            AdminRole::MANAGER => 'bg-amber-50 text-amber-800 border border-amber-200',
            AdminRole::VIEWER => 'bg-gray-100 text-gray-700 border border-gray-200',
        };
    }

    /**
     * @param list<array{label: string, href: string, prefixes: list<string>, privileged: bool}> $items
     * @return list<array{label: string, href: string, privileged: bool, active: bool}>
     */
    private static function buildVisibleItems(array $items, bool $isPrivileged, string $normalizedRoute): array
    {
        $visible = [];
        foreach ($items as $item) {
            if ($item['privileged'] && !$isPrivileged) {
                continue;
            }

            $visible[] = [
                'label' => $item['label'],
                'href' => $item['href'],
                'privileged' => $item['privileged'],
                'active' => self::matchesRoute($item['prefixes'], $normalizedRoute),
            ];
        }

        return $visible;
    }

    /**
     * @param list<string> $prefixes
     */
    private static function matchesRoute(array $prefixes, string $normalizedRoute): bool
    {
        if ($normalizedRoute === '') {
            return false;
        }

        foreach ($prefixes as $prefix) {
            if ($prefix === '/') {
                if ($normalizedRoute === '/') {
                    return true;
                }
                continue;
            }

            if ($normalizedRoute === $prefix || str_starts_with($normalizedRoute, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }
}
