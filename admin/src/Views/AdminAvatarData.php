<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Views;

/**
 * Derives deterministic complexity-8 base-36 avatarData strings for Admin Users
 * compatible with @fractalsoftware/random-avatar-generator (`getAvatarFromData`).
 *
 * Format: "{xAxis}-{yAxis}-{c0}-{c1}-{c2}-{c3}-{c4}-{c5}-{c6}-{c7}"
 *   - xAxis:  0 <= xAxis < 2^(complexity - 1)  (0..127 for complexity = 8)
 *   - yAxis:  1 <= yAxis < 2^complexity        (1..255 for complexity = 8)
 *   - c0..c7: 24-bit RGB integers (0..0xFFFFFF) encoded as lowercase base-36
 */
final class AdminAvatarData
{
    public const COMPLEXITY = 8;
    private const MAX_RGB = 0xFFFFFF;
    private const BASE36_ALPHABET = '0123456789abcdefghijklmnopqrstuvwxyz';

    /**
     * Derives a deterministic avatarData code from an Admin User view payload.
     *
     * Stable identity precedence:
     *   1. Normalized non-empty email (trimmed, lowercased)
     *   2. Positive numeric Admin User ID
     *   3. Normalized non-empty display name (trimmed, lowercased)
     *   4. Safe fallback seed (`admin`)
     *
     * @param array<string, mixed> $currentUser
     */
    public static function forUser(array $currentUser): string
    {
        $email = is_string($currentUser['email'] ?? null) ? $currentUser['email'] : null;
        $id = self::normalizePositiveId($currentUser['id'] ?? null);
        $name = is_string($currentUser['name'] ?? null) ? $currentUser['name'] : null;

        return self::forIdentity($email, $id, $name);
    }

    /**
     * Derives a deterministic avatarData code from pre-extracted Admin User identity fields
     * without re-parsing an associative array.
     */
    public static function forIdentity(?string $email, ?int $id, ?string $name): string
    {
        if ($email !== null) {
            $normalizedEmail = strtolower(trim($email));
            if ($normalizedEmail !== '') {
                return self::fromSeed('email:' . $normalizedEmail);
            }
        }

        if ($id !== null && $id > 0) {
            return self::fromSeed('id:' . $id);
        }

        if ($name !== null) {
            $normalizedName = mb_strtolower(trim($name), 'UTF-8');
            if ($normalizedName !== '') {
                return self::fromSeed('name:' . $normalizedName);
            }
        }

        return self::fromSeed('admin');
    }

    /**
     * Normalizes a raw Admin User identifier into a positive integer or null.
     */
    public static function normalizePositiveId(mixed $rawId): ?int
    {
        if (is_int($rawId)) {
            return $rawId > 0 ? $rawId : null;
        }
        if (is_string($rawId)) {
            $trimmedId = trim($rawId);
            if ($trimmedId !== '' && ctype_digit($trimmedId) && (int) $trimmedId > 0) {
                return (int) $trimmedId;
            }
        }

        return null;
    }

    /**
     * Derives a deterministic complexity-8 base-36 avatarData code from a seed string.
     */
    public static function fromSeed(string $seed): string
    {
        $hash = hash('sha256', $seed, true); // 32 raw bytes; 26 bytes consumed (2 + 8 * 3)

        // 0 <= xAxis < 2^(8 - 1) = 128 (0..127)
        $xAxis = ord($hash[0]) & 0x7F;

        // 1 <= yAxis < 2^8 = 256 (1..255)
        $yAxis = (ord($hash[1]) % 255) + 1;

        $segments = [
            self::encodeBase36($xAxis),
            self::encodeBase36($yAxis),
        ];

        for ($row = 0; $row < self::COMPLEXITY; $row++) {
            $offset = 2 + ($row * 3);
            $rgb = (ord($hash[$offset]) << 16)
                | (ord($hash[$offset + 1]) << 8)
                | ord($hash[$offset + 2]);
            $rgb &= self::MAX_RGB;
            $segments[] = self::encodeBase36($rgb);
        }

        return implode('-', $segments);
    }

    /**
     * Encodes a non-negative integer into lowercase base-36 using exact integer arithmetic.
     */
    private static function encodeBase36(int $value): string
    {
        if ($value <= 0) {
            return '0';
        }

        $encoded = '';
        $remaining = $value;
        while ($remaining > 0) {
            $encoded = self::BASE36_ALPHABET[$remaining % 36] . $encoded;
            $remaining = intdiv($remaining, 36);
        }

        return $encoded;
    }
}
