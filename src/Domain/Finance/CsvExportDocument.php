<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Finance;

/**
 * Immutable UTF-8 BOM CSV export payload with formula-neutralized cell values.
 */
final class CsvExportDocument
{
    public function __construct(
        public readonly string $filename,
        public readonly string $content,
        public readonly int $rowCount
    ) {
    }
}
