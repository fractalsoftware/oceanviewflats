<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Fulfillment;

/**
 * Validates raw Guest Registry submission payloads using UTF-8 character bounds
 * and returns localized translation keys with Guest slot indices.
 */
final class GuestRegistryInputValidator
{
    public const MIN_NAME_CHARS = 2;
    public const MAX_NAME_CHARS = 100;
    public const MIN_AGE = 0;
    public const MAX_AGE = 120;
    public const MIN_DOC_NUM_CHARS = 2;
    public const MAX_DOC_NUM_CHARS = 50;
    public const MIN_PHONE_CHARS = 6;
    public const MAX_PHONE_CHARS = 30;
    public const MAX_EMAIL_CHARS = 100;

    /**
     * Validates every Guest entry in a structured (`occupants`/`guests`) or flat (`guest_*_{i}`) payload.
     *
     * @param array<string, mixed> $data
     * @return array{key: string, guest_index: int}|null Null when valid, or the first translation key & Guest index.
     */
    public static function validateGuests(array $data, string $primaryEmail): ?array
    {
        $structuredGuests = null;
        if (isset($data['occupants']) && is_array($data['occupants'])) {
            $structuredGuests = $data['occupants'];
        } elseif (isset($data['guests']) && is_array($data['guests'])) {
            $structuredGuests = $data['guests'];
        }

        if ($structuredGuests !== null) {
            foreach ($structuredGuests as $idx => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $guestIdx = (int) ($item['index'] ?? (is_int($idx) ? $idx + 1 : 1));
                $name = self::resolveStructuredName($item, $guestIdx);
                $rawAge = $item['age'] ?? $item["guest_age_{$guestIdx}"] ?? '';
                $docType = trim((string) ($item['doc_type'] ?? $item['docType'] ?? $item["guest_doc_type_{$guestIdx}"] ?? ''));
                $docNum = (string) ($item['doc_num'] ?? $item['docNum'] ?? $item['doc_number'] ?? $item["guest_doc_num_{$guestIdx}"] ?? '');
                $guestPhone = isset($item['phone']) || isset($item['guest_phone']) || isset($item["guest_phone_{$guestIdx}"])
                    ? (string) ($item['phone'] ?? $item['guest_phone'] ?? $item["guest_phone_{$guestIdx}"])
                    : null;
                $rawEmail = $item['email'] ?? $item["guest_email_{$guestIdx}"] ?? null;
                $guestEmail = $rawEmail !== null && trim((string) $rawEmail) !== '' ? trim((string) $rawEmail) : null;

                $failure = self::validateSingleGuest(
                    guestIndex: $guestIdx,
                    resolvedName: $name,
                    rawAge: $rawAge,
                    docType: $docType,
                    docNum: $docNum,
                    guestPhone: $guestPhone,
                    guestEmail: $guestEmail,
                    primaryEmail: $primaryEmail
                );
                if ($failure !== null) {
                    return $failure;
                }
            }

            return null;
        }

        $flatGuestCount = min(50, max(1, (int) ($data['guest_count'] ?? 1)));
        for ($i = 1; $i <= $flatGuestCount; $i++) {
            $hasName = isset($data["guest_first_name_{$i}"])
                || isset($data["guest_name_{$i}"])
                || isset($data["guest_last_name_{$i}"]);
            if (!$hasName) {
                continue;
            }

            $name = trim((string) ($data["guest_name_{$i}"] ?? ''));
            if ($name === '') {
                $name = trim(implode(' ', array_filter([
                    trim((string) ($data["guest_first_name_{$i}"] ?? '')),
                    trim((string) ($data["guest_middle_name_{$i}"] ?? '')),
                    trim((string) ($data["guest_last_name_{$i}"] ?? '')),
                    trim((string) ($data["guest_second_last_name_{$i}"] ?? '')),
                ])));
            }
            $rawAge = $data["guest_age_{$i}"] ?? '';
            $docType = trim((string) ($data["guest_doc_type_{$i}"] ?? 'Other ID'));
            $docNum = (string) ($data["guest_doc_num_{$i}"] ?? '');
            $guestPhone = isset($data["guest_phone_{$i}"]) ? (string) $data["guest_phone_{$i}"] : null;

            $failure = self::validateSingleGuest(
                guestIndex: $i,
                resolvedName: $name,
                rawAge: $rawAge,
                docType: $docType,
                docNum: $docNum,
                guestPhone: $guestPhone,
                guestEmail: null,
                primaryEmail: $primaryEmail
            );
            if ($failure !== null) {
                return $failure;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function resolveStructuredName(array $item, int $guestIdx): string
    {
        $name = trim((string) (
            $item['name']
            ?? $item['full_name']
            ?? $item["guest_name_{$guestIdx}"]
            ?? $item['guest_name']
            ?? ''
        ));
        if ($name !== '') {
            return $name;
        }

        return trim(implode(' ', array_filter([
            trim((string) ($item['first_name'] ?? $item['firstName'] ?? $item['guest_first_name'] ?? $item["guest_first_name_{$guestIdx}"] ?? '')),
            trim((string) ($item['middle_name'] ?? $item['middleName'] ?? $item['guest_middle_name'] ?? $item["guest_middle_name_{$guestIdx}"] ?? $item['sname'] ?? '')),
            trim((string) ($item['last_name'] ?? $item['lastName'] ?? $item['guest_last_name'] ?? $item["guest_last_name_{$guestIdx}"] ?? '')),
            trim((string) ($item['second_last_name'] ?? $item['secondLastName'] ?? $item['guest_second_last_name'] ?? $item["guest_second_last_name_{$guestIdx}"] ?? $item['mname'] ?? '')),
        ])));
    }

    /**
     * @return array{key: string, guest_index: int}|null
     */
    private static function validateSingleGuest(
        int $guestIndex,
        string $resolvedName,
        mixed $rawAge,
        string $docType,
        string $docNum,
        ?string $guestPhone,
        ?string $guestEmail,
        string $primaryEmail
    ): ?array {
        $nameLen = mb_strlen(trim($resolvedName), 'UTF-8');
        if ($nameLen < self::MIN_NAME_CHARS || $nameLen > self::MAX_NAME_CHARS) {
            return ['key' => 'err_guest_name', 'guest_index' => $guestIndex];
        }

        $ageStr = is_int($rawAge) ? (string) $rawAge : trim((string) $rawAge);
        if ($ageStr === '' || !preg_match('/^\d{1,3}$/', $ageStr) || (int) $ageStr < self::MIN_AGE || (int) $ageStr > self::MAX_AGE) {
            return ['key' => 'err_guest_age', 'guest_index' => $guestIndex];
        }

        if (!in_array($docType, OccupantDetails::VALID_DOC_TYPES, true)) {
            return ['key' => 'err_guest_doc_type', 'guest_index' => $guestIndex];
        }

        $docLen = mb_strlen(trim($docNum), 'UTF-8');
        if ($docLen < self::MIN_DOC_NUM_CHARS || $docLen > self::MAX_DOC_NUM_CHARS) {
            return ['key' => 'err_guest_doc', 'guest_index' => $guestIndex];
        }

        if ($guestEmail !== null) {
            if (
                !filter_var($guestEmail, FILTER_VALIDATE_EMAIL)
                || mb_strlen($guestEmail, 'UTF-8') > self::MAX_EMAIL_CHARS
                || ($guestIndex === 1 && $primaryEmail !== '' && strcasecmp($guestEmail, $primaryEmail) !== 0)
            ) {
                return ['key' => 'err_guest_email', 'guest_index' => $guestIndex];
            }
        }

        if ($guestPhone !== null && trim($guestPhone) !== '') {
            $phoneLen = mb_strlen(trim($guestPhone), 'UTF-8');
            if ($phoneLen < self::MIN_PHONE_CHARS || $phoneLen > self::MAX_PHONE_CHARS) {
                return [
                    'key' => $guestIndex === 1 ? 'err_guest_phone_primary' : 'err_guest_phone',
                    'guest_index' => $guestIndex,
                ];
            }
        }

        return null;
    }
}
