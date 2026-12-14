<?php

declare(strict_types=1);

namespace OceanViewFlats\Domain\Reservation\Dashboard;

final class HeatmapWeekColumn
{
    /**
     * @param array<int, ?HeatmapDayCell> $days Index 0 (Monday) to 6 (Sunday). Null for padding outside month bounds.
     * @param ?string $monthKey Canonical month identifier ('YYYY-MM') for the month header starting in this column.
     */
    public function __construct(
        public readonly int $weekNumber,
        public readonly array $days,
        public readonly ?string $monthLabel = null,
        public readonly ?string $monthKey = null
    ) {}

    /**
     * Resolves the canonical 'YYYY-MM' month key for this column's month header.
     * Prefers explicit $monthKey, falling back to the day-1 cell (or last populated cell) in $days.
     */
    public function resolvedMonthKey(): ?string
    {
        if ($this->monthKey !== null && preg_match('/^\d{4}-\d{2}$/', $this->monthKey) === 1) {
            return $this->monthKey;
        }

        if ($this->monthLabel === null) {
            return null;
        }

        $fallbackDate = null;
        foreach ($this->days as $cell) {
            if ($cell === null) {
                continue;
            }
            if ($cell->dayOfMonth === 1) {
                return substr($cell->date, 0, 7);
            }
            $fallbackDate = $cell->date;
        }

        return $fallbackDate !== null ? substr($fallbackDate, 0, 7) : null;
    }
}
