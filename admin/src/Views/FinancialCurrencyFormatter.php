<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Views;

/**
 * Formats Settlement Currency (COP) amounts consistently across Financial Report view partials.
 */
final class FinancialCurrencyFormatter
{
    public static function formatCop(float $amount): string
    {
        return '$ ' . number_format(round($amount), 0, ',', '.') . ' COP';
    }

    public static function formatCopCompact(float $amount): string
    {
        return '$ ' . number_format(round($amount), 0, ',', '.');
    }
}
