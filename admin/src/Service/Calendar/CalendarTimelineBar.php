<?php

declare(strict_types=1);

namespace OceanViewFlats\Admin\Service\Calendar;

/**
 * Immutable DTO representing a single horizontal bar plotted on a Property timeline lane
 * in the Reservation Calendar.
 *
 * Geometry is expressed in percentage coordinates relative to the visible month's
 * full-day grid using half-day inset Check-in Date / Check-out Date semantics.
 */
final class CalendarTimelineBar
{
    public const TYPE_RESERVATION = 'reservation';
    public const TYPE_MAINTENANCE_BLOCK = 'maintenance_block';
    public const TYPE_CHANNEL_BLOCK = 'channel_block';

    public const SOURCE_DIRECT = 'direct';
    public const SOURCE_EXTERNAL = 'external';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_OWNER = 'owner';
    public const SOURCE_MAINTENANCE = 'maintenance';
    public const SOURCE_CHANNEL_BLOCK = 'channel_block';

    /**
     * @param list<string> $warningMessages
     * @param array<string, mixed> $popoverPayload
     */
    public function __construct(
        public readonly string $id,
        public readonly string $entityType,
        public readonly string $propertyId,
        public readonly string $startDate,
        public readonly string $endDate,
        public readonly int $nights,
        public readonly string $label,
        public readonly string $status,
        public readonly string $source,
        public readonly string $sourceGroup,
        public readonly string $sourceLabel,
        public readonly bool $isPending,
        public readonly bool $isConcluded,
        public readonly bool $isPiiRedacted,
        public readonly float $totalPriceCop,
        public readonly bool $registryCompleted,
        public readonly float $leftPercent,
        public readonly float $widthPercent,
        public readonly int $visibleStartDayIndex,
        public readonly int $visibleEndDayIndex,
        public readonly bool $continuesFromPreviousMonth,
        public readonly bool $continuesIntoNextMonth,
        public readonly bool $isCheckoutStubOnly,
        public readonly string $detailUrl,
        public readonly bool $hasConflict = false,
        public readonly bool $hasWarning = false,
        public readonly array $warningMessages = [],
        public readonly array $popoverPayload = [],
        public readonly string $htmxTarget = '#drawer-container'
    ) {
    }

    /**
     * Returns an immutable copy of this bar flagged with Reservation conflict metadata.
     *
     * @param list<string> $conflictMessages
     */
    public function withConflict(array $conflictMessages): self
    {
        $mergedWarnings = array_values(array_unique(array_merge($this->warningMessages, $conflictMessages)));
        $updatedPayload = $this->popoverPayload;
        $updatedPayload['hasConflict'] = true;
        if ($mergedWarnings !== []) {
            $updatedPayload['warnings'] = $mergedWarnings;
        }

        return new self(
            id: $this->id,
            entityType: $this->entityType,
            propertyId: $this->propertyId,
            startDate: $this->startDate,
            endDate: $this->endDate,
            nights: $this->nights,
            label: $this->label,
            status: $this->status,
            source: $this->source,
            sourceGroup: $this->sourceGroup,
            sourceLabel: $this->sourceLabel,
            isPending: $this->isPending,
            isConcluded: $this->isConcluded,
            isPiiRedacted: $this->isPiiRedacted,
            totalPriceCop: $this->totalPriceCop,
            registryCompleted: $this->registryCompleted,
            leftPercent: $this->leftPercent,
            widthPercent: $this->widthPercent,
            visibleStartDayIndex: $this->visibleStartDayIndex,
            visibleEndDayIndex: $this->visibleEndDayIndex,
            continuesFromPreviousMonth: $this->continuesFromPreviousMonth,
            continuesIntoNextMonth: $this->continuesIntoNextMonth,
            isCheckoutStubOnly: $this->isCheckoutStubOnly,
            detailUrl: $this->detailUrl,
            hasConflict: true,
            hasWarning: $this->hasWarning,
            warningMessages: $mergedWarnings,
            popoverPayload: $updatedPayload,
            htmxTarget: $this->htmxTarget
        );
    }

    /**
     * Determines whether this bar matches the active non-destructive Highlight Filter.
     * When no Highlight Filter is active, every bar matches.
     */
    public function matchesHighlightFilter(string $highlightSource, string $highlightRegistry): bool
    {
        $hasSourceFilter = ($highlightSource !== '' && $highlightSource !== 'all');
        $hasRegistryFilter = ($highlightRegistry === 'pending');

        if (!$hasSourceFilter && !$hasRegistryFilter) {
            return true;
        }

        if ($this->entityType !== self::TYPE_RESERVATION) {
            return false;
        }

        if ($hasSourceFilter && $this->sourceGroup !== $highlightSource) {
            return false;
        }

        if ($hasRegistryFilter && ($this->registryCompleted || $this->isConcluded)) {
            return false;
        }

        return true;
    }

    /**
     * Returns the Tailwind CSS palette classes for this bar based on entity type,
     * Booking Source group, Pending status, Concluded status, conflict state, and
     * non-destructive Highlight Filter dimming state.
     *
     * Note: Rose is strictly reserved for Operational Warning Indicators and Reservation conflicts.
     */
    public function getBarCssClasses(bool $isDimmed = false): string
    {
        if ($this->entityType === self::TYPE_MAINTENANCE_BLOCK) {
            $base = 'bg-stone-100 hover:bg-amber-100/90 text-stone-900 border border-amber-500/80 calendar-bar-maintenance-hatch';
        } elseif ($this->entityType === self::TYPE_CHANNEL_BLOCK) {
            $base = 'bg-orange-50 hover:bg-orange-100 text-orange-950 border-2 border-dashed border-orange-500 calendar-bar-channel-hatch';
        } elseif ($this->isPending) {
            $base = 'bg-amber-50 hover:bg-amber-100 text-amber-900 border-2 border-dashed border-amber-500';
        } else {
            $base = match ($this->sourceGroup) {
                self::SOURCE_DIRECT => 'bg-emerald-600 hover:bg-emerald-700 text-white border border-emerald-700/40',
                self::SOURCE_EXTERNAL => 'bg-sky-600 hover:bg-sky-700 text-white border border-sky-700/40',
                self::SOURCE_MANUAL => 'bg-indigo-600 hover:bg-indigo-700 text-white border border-indigo-700/40',
                self::SOURCE_OWNER => 'bg-slate-600 hover:bg-slate-700 text-white border border-slate-700/40',
                default => 'bg-indigo-600 hover:bg-indigo-700 text-white border border-indigo-700/40',
            };
        }

        if ($isDimmed) {
            $base .= ' opacity-25 hover:opacity-50';
        } elseif ($this->isConcluded) {
            $base .= ' opacity-60 hover:opacity-80';
        }

        if ($this->hasConflict) {
            $base .= ' ring-2 ring-rose-500 ring-offset-1';
        }

        $leftRadius = $this->continuesFromPreviousMonth ? 'rounded-l-none border-l-0' : 'rounded-l-md';
        $rightRadius = $this->continuesIntoNextMonth ? 'rounded-r-none border-r-0' : 'rounded-r-md';

        return $base . ' ' . $leftRadius . ' ' . $rightRadius;
    }

    /**
     * Builds the inline CSS positioning string (`left` and `width`) with subtle 1px
     * breathing insets at non-clipped Check-in / Check-out edges so same-day Turnovers
     * remain visually distinct.
     */
    public function getInlinePositionStyle(): string
    {
        $leftStr = number_format($this->leftPercent, 4, '.', '');
        $widthStr = number_format($this->widthPercent, 4, '.', '');

        $leftInsetPx = $this->continuesFromPreviousMonth ? 0 : 1;
        $rightInsetPx = $this->continuesIntoNextMonth ? 0 : 1;
        $totalInsetPx = $leftInsetPx + $rightInsetPx;

        $leftExpr = $leftInsetPx > 0
            ? sprintf('calc(%s%% + %dpx)', $leftStr, $leftInsetPx)
            : sprintf('%s%%', $leftStr);

        $widthExpr = $totalInsetPx > 0
            ? sprintf('calc(%s%% - %dpx)', $widthStr, $totalInsetPx)
            : sprintf('%s%%', $widthStr);

        return sprintf('left: %s; width: %s;', $leftExpr, $widthExpr);
    }
}
