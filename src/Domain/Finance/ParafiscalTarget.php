<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Finance;

use InvalidArgumentException;

/**
 * Value object pairing a normalized quarterly Parafiscal Period key ('YYYY-Q1'..'YYYY-Q4')
 * with a commercial Property identifier ('1606' or '1707').
 */
final class ParafiscalTarget
{
    public readonly string $periodKey;
    public readonly string $propertyId;

    public function __construct(string $periodKey, string $propertyId)
    {
        $normalizedPeriod = strtoupper(trim($periodKey));
        $normalizedProperty = trim($propertyId);

        if (!ParafiscalSettlement::isValidIdentifier($normalizedPeriod, $normalizedProperty)) {
            throw new InvalidArgumentException(
                sprintf('Invalid Parafiscal target "%s" for property "%s".', $periodKey, $propertyId)
            );
        }

        $this->periodKey = $normalizedPeriod;
        $this->propertyId = $normalizedProperty;
    }

    public static function tryParse(string $periodKey, string $propertyId): ?self
    {
        $normalizedPeriod = strtoupper(trim($periodKey));
        $normalizedProperty = trim($propertyId);

        if (!ParafiscalSettlement::isValidIdentifier($normalizedPeriod, $normalizedProperty)) {
            return null;
        }

        return new self($normalizedPeriod, $normalizedProperty);
    }
}
