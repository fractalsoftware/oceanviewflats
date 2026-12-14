<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Service\Calendar;

/**
 * Immutable DTO representing a quarterly FONTUR Parafiscal Period statutory due-date
 * milestone plotted in the Reservation Calendar date header for privileged Admin Users
 * (admin and superadmin roles only; never surfaced to manager or viewer roles).
 */
final class CalendarParafiscalMilestone
{
    public const STATUS_SETTLED = 'settled';
    public const STATUS_PENDING = 'pending';
    public const STATUS_OVERDUE = 'overdue';
    public const STATUS_IN_PROGRESS = 'in_progress';

    /**
     * @param list<array{
     *     propertyId: string,
     *     rntNumber: string,
     *     status: string,
     *     statusLabel: string,
     *     calculatedContributionCop: string
     * }> $propertyStatuses
     * @param array<string, mixed> $popoverPayload
     */
    public function __construct(
        public readonly string $periodKey,
        public readonly string $periodLabel,
        public readonly string $dueDate,
        public readonly int $dayIndex,
        public readonly string $status,
        public readonly string $statusLabel,
        public readonly bool $isSettled,
        public readonly string $shortLabel,
        public readonly string $targetUrl,
        public readonly array $propertyStatuses = [],
        public readonly array $popoverPayload = []
    ) {
    }

    /**
     * Returns Tailwind CSS pill classes: emerald when settled, rose when unsettled or overdue.
     */
    public function getPillCssClasses(): string
    {
        if ($this->isSettled) {
            return 'bg-emerald-100 text-emerald-800 border-emerald-300 hover:bg-emerald-200';
        }

        if ($this->status === self::STATUS_OVERDUE) {
            return 'bg-rose-600 text-white border-rose-700 hover:bg-rose-700';
        }

        return 'bg-rose-100 text-rose-800 border-rose-300 hover:bg-rose-200';
    }
}
