<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Auth;

/**
 * Canonical resolver for authenticated Admin User view data extracted from session state.
 *
 * Resolves email consistently (`admin_user_email` -> legacy `admin_email` -> '')
 * without ever fabricating a fallback address, and fails closed to safe defaults
 * (`name` => 'Admin', `role` => 'viewer') when optional session fields are missing.
 */
final class AdminSessionUser
{
    /**
     * Builds the normalized current-user view payload from session state.
     *
     * @param array<string, mixed> $session
     * @return array{id: int|null, name: string, email: string, role: string}
     */
    public static function fromSession(array $session): array
    {
        $rawId = $session['admin_user_id'] ?? null;
        $id = is_int($rawId) || (is_string($rawId) && is_numeric($rawId))
            ? (int) $rawId
            : null;

        $rawName = $session['admin_user_name'] ?? null;
        $name = is_string($rawName) ? trim($rawName) : '';
        if ($name === '') {
            $name = 'Admin';
        }

        return [
            'id' => $id,
            'name' => $name,
            'email' => self::resolveEmail($session),
            'role' => AdminRole::fromSession($session)->value,
        ];
    }

    /**
     * Resolves the authenticated Admin User email (`admin_user_email` -> legacy `admin_email` -> '').
     *
     * @param array<string, mixed> $session
     */
    public static function resolveEmail(array $session): string
    {
        foreach (['admin_user_email', 'admin_email'] as $key) {
            $value = $session[$key] ?? null;
            if (is_string($value)) {
                $trimmed = trim($value);
                if ($trimmed !== '') {
                    return $trimmed;
                }
            }
        }

        return '';
    }
}
