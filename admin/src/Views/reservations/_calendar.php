<?php
/**
 * HTMX Partial: Monthly Multi-Property Reservation Calendar Timeline.
 *
 * @var \OceanViewFlats\Admin\Service\Calendar\ReservationCalendarViewData $calendar
 * @var array<string, mixed> $filters
 * @var array<string, mixed> $currentUser
 * @var bool|null $isPrivileged
 * @var bool|null $showRates
 * @var bool|null $showHolidays
 * @var string|null $highlightSource
 * @var string|null $highlightRegistry
 */

$isPrivilegedUser = (bool) ($isPrivileged ?? false);
$showRatesLayer = (bool) ($showRates ?? true);
$showHolidaysLayer = (bool) ($showHolidays ?? true);
$highlightSourceFilter = \OceanViewFlats\Admin\Service\ReservationCalendarQueryService::normalizeHighlightSource($highlightSource ?? ($filters['highlight_source'] ?? null));
$highlightRegistryFilter = \OceanViewFlats\Admin\Service\ReservationCalendarQueryService::normalizeHighlightRegistry($highlightRegistry ?? ($filters['highlight_registry'] ?? null));
$isRegistryPendingHighlighted = ($highlightRegistryFilter === 'pending');
$isHighlightActive = ($highlightSourceFilter !== 'all') || $isRegistryPendingHighlighted;

$buildCalendarUrl = static function (
    string $targetMonth,
    string $targetProperty,
    bool $targetShowRates,
    bool $targetShowHolidays,
    string $targetHighlightSource = 'all',
    string $targetHighlightRegistry = 'all'
): string {
    $params = [
        'view' => 'calendar',
        'month' => $targetMonth,
    ];
    if ($targetProperty !== 'all') {
        $params['property_id'] = $targetProperty;
    }
    if (!$targetShowRates) {
        $params['show_rates'] = '0';
    }
    if (!$targetShowHolidays) {
        $params['show_holidays'] = '0';
    }
    if ($targetHighlightSource !== 'all') {
        $params['highlight_source'] = $targetHighlightSource;
    }
    if ($targetHighlightRegistry === 'pending') {
        $params['highlight_registry'] = 'pending';
    }

    return '/reservations?' . http_build_query($params);
};

$currentCalendarUrl = $buildCalendarUrl($calendar->month, $calendar->propertyFilter, $showRatesLayer, $showHolidaysLayer, $highlightSourceFilter, $highlightRegistryFilter);
$prevCalendarUrl = $buildCalendarUrl($calendar->previousMonth, $calendar->propertyFilter, $showRatesLayer, $showHolidaysLayer, $highlightSourceFilter, $highlightRegistryFilter);
$nextCalendarUrl = $buildCalendarUrl($calendar->nextMonth, $calendar->propertyFilter, $showRatesLayer, $showHolidaysLayer, $highlightSourceFilter, $highlightRegistryFilter);
$todayCalendarUrl = $buildCalendarUrl($calendar->todayMonth, $calendar->propertyFilter, $showRatesLayer, $showHolidaysLayer, $highlightSourceFilter, $highlightRegistryFilter);
$toggleRatesUrl = $buildCalendarUrl($calendar->month, $calendar->propertyFilter, !$showRatesLayer, $showHolidaysLayer, $highlightSourceFilter, $highlightRegistryFilter);
$toggleHolidaysUrl = $buildCalendarUrl($calendar->month, $calendar->propertyFilter, $showRatesLayer, !$showHolidaysLayer, $highlightSourceFilter, $highlightRegistryFilter);
$toggleRegistryHighlightUrl = $buildCalendarUrl($calendar->month, $calendar->propertyFilter, $showRatesLayer, $showHolidaysLayer, $highlightSourceFilter, $isRegistryPendingHighlighted ? 'all' : 'pending');
$clearHighlightUrl = $buildCalendarUrl($calendar->month, $calendar->propertyFilter, $showRatesLayer, $showHolidaysLayer, 'all', 'all');

$monthNames = [
    1 => 'January',
    2 => 'February',
    3 => 'March',
    4 => 'April',
    5 => 'May',
    6 => 'June',
    7 => 'July',
    8 => 'August',
    9 => 'September',
    10 => 'October',
    11 => 'November',
    12 => 'December',
];

$gridColsStyle = sprintf('grid-template-columns: repeat(%d, minmax(0, 1fr));', $calendar->daysInMonth);
$canvasMinWidthStyle = sprintf('min-width: calc(9.5rem + %d * 2.125rem);', $calendar->daysInMonth);
$userRole = \OceanViewFlats\Admin\Auth\AdminRole::tryFrom((string) ($currentUser['role'] ?? ''));
$canManage = $userRole !== null && $userRole->canManage();
?>

<div id="reservation-calendar-container"
     hx-get="<?= htmlspecialchars($currentCalendarUrl, ENT_QUOTES, 'UTF-8') ?>"
     hx-trigger="reservationUpdated from:body, blockSaved from:body, blockReleased from:body"
     hx-swap="outerHTML"
     data-calendar-month="<?= htmlspecialchars($calendar->month, ENT_QUOTES, 'UTF-8') ?>"
     data-calendar-property="<?= htmlspecialchars($calendar->propertyFilter, ENT_QUOTES, 'UTF-8') ?>"
     data-show-rates="<?= $showRatesLayer ? '1' : '0' ?>"
     data-show-holidays="<?= $showHolidaysLayer ? '1' : '0' ?>"
     data-can-manage="<?= $canManage ? '1' : '0' ?>"
     data-highlight-source="<?= htmlspecialchars($highlightSourceFilter, ENT_QUOTES, 'UTF-8') ?>"
     data-highlight-registry="<?= htmlspecialchars($highlightRegistryFilter, ENT_QUOTES, 'UTF-8') ?>"
     class="bg-white rounded-xl border border-gray-200 shadow-2xs overflow-hidden">

    <!-- Calendar Header & Streamlined Toolbar -->
    <div class="px-4 sm:px-5 py-3.5 border-b border-gray-200 bg-gray-50/70">
        <form id="calendar-toolbar-form"
              action="/reservations"
              method="GET"
              hx-get="/reservations"
              hx-target="#reservation-calendar-container"
              hx-swap="outerHTML"
              hx-push-url="true"
              hx-trigger="submit, change from:#calendar-property-filter, change from:#calendar-month-part, change from:#calendar-year-part, change from:#calendar-highlight-source"
              class="flex flex-col xl:flex-row xl:items-center justify-between gap-3">
            <input type="hidden" name="view" value="calendar">
            <input type="hidden" id="calendar-month-value" name="month" value="<?= htmlspecialchars($calendar->month, ENT_QUOTES, 'UTF-8') ?>">
            <?php if (!$showRatesLayer): ?>
                <input type="hidden" name="show_rates" value="0">
            <?php endif; ?>
            <?php if (!$showHolidaysLayer): ?>
                <input type="hidden" name="show_holidays" value="0">
            <?php endif; ?>
            <?php if ($isRegistryPendingHighlighted): ?>
                <input type="hidden" name="highlight_registry" value="pending">
            <?php endif; ?>

            <!-- Left Cluster: Month Navigation -->
            <div class="flex flex-wrap items-center gap-2">
                <a href="<?= htmlspecialchars($prevCalendarUrl, ENT_QUOTES, 'UTF-8') ?>"
                   hx-get="<?= htmlspecialchars($prevCalendarUrl, ENT_QUOTES, 'UTF-8') ?>"
                   hx-target="#reservation-calendar-container"
                   hx-swap="outerHTML"
                   hx-push-url="true"
                   data-calendar-nav="prev"
                   class="inline-flex items-center px-2.5 py-1.5 text-xs font-semibold text-gray-700 bg-white border border-gray-300 rounded-md shadow-2xs hover:bg-gray-50 hover:text-indigo-700 transition cursor-pointer">
                    <span aria-hidden="true" class="mr-1">&#9664;</span> Prev
                </a>

                <div class="inline-flex items-center gap-1.5">
                    <label for="calendar-month-part" class="sr-only">Month</label>
                    <select id="calendar-month-part"
                            data-action="sync-calendar-month"
                            aria-label="Select month"
                            class="px-2.5 py-1.5 text-xs font-semibold text-gray-900 bg-white border border-gray-300 rounded-md shadow-2xs focus:outline-none focus:ring-1 focus:ring-indigo-500 focus:border-indigo-500">
                        <?php foreach ($monthNames as $num => $name): ?>
                            <option value="<?= sprintf('%02d', $num) ?>" <?= $calendar->monthNumber === $num ? 'selected' : '' ?>>
                                <?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <label for="calendar-year-part" class="sr-only">Year</label>
                    <select id="calendar-year-part"
                            data-action="sync-calendar-month"
                            aria-label="Select year"
                            class="px-2.5 py-1.5 text-xs font-semibold text-gray-900 bg-white border border-gray-300 rounded-md shadow-2xs focus:outline-none focus:ring-1 focus:ring-indigo-500 focus:border-indigo-500">
                        <?php foreach ($calendar->availableYears as $yr): ?>
                            <option value="<?= $yr ?>" <?= $calendar->year === $yr ? 'selected' : '' ?>>
                                <?= $yr ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <a href="<?= htmlspecialchars($nextCalendarUrl, ENT_QUOTES, 'UTF-8') ?>"
                   hx-get="<?= htmlspecialchars($nextCalendarUrl, ENT_QUOTES, 'UTF-8') ?>"
                   hx-target="#reservation-calendar-container"
                   hx-swap="outerHTML"
                   hx-push-url="true"
                   data-calendar-nav="next"
                   class="inline-flex items-center px-2.5 py-1.5 text-xs font-semibold text-gray-700 bg-white border border-gray-300 rounded-md shadow-2xs hover:bg-gray-50 hover:text-indigo-700 transition cursor-pointer">
                    Next <span aria-hidden="true" class="ml-1">&#9654;</span>
                </a>

                <a href="<?= htmlspecialchars($todayCalendarUrl, ENT_QUOTES, 'UTF-8') ?>"
                   hx-get="<?= htmlspecialchars($todayCalendarUrl, ENT_QUOTES, 'UTF-8') ?>"
                   hx-target="#reservation-calendar-container"
                   hx-swap="outerHTML"
                   hx-push-url="true"
                   data-calendar-nav="today"
                   class="inline-flex items-center px-3 py-1.5 text-xs font-semibold rounded-md border shadow-2xs transition cursor-pointer <?= $calendar->isCurrentMonth ? 'bg-indigo-50 text-indigo-700 border-indigo-200 hover:bg-indigo-100' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50 hover:text-indigo-700' ?>">
                    Today
                </a>

                <span class="hidden sm:inline-block text-xs font-bold text-gray-900 ml-1" data-calendar-heading="true">
                    <?= htmlspecialchars($calendar->monthLabel, ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>

            <!-- Right Cluster: Non-Destructive Highlight Filter, Layer Toggles & Property Filter -->
            <div class="flex flex-wrap items-center gap-2.5">
                <div class="inline-flex flex-wrap items-center gap-1.5" role="group" aria-label="Non-destructive Highlight Filter">
                    <label for="calendar-highlight-source" class="text-[11px] font-bold text-gray-500 uppercase tracking-wider">Highlight</label>
                    <select id="calendar-highlight-source"
                            name="highlight_source"
                            data-calendar-highlight-source="true"
                            aria-label="Highlight Booking Source"
                            class="px-2 py-1.5 text-xs font-medium text-gray-800 bg-white border border-gray-300 rounded-md shadow-2xs focus:outline-none focus:ring-1 focus:ring-indigo-500 focus:border-indigo-500">
                        <option value="all" <?= $highlightSourceFilter === 'all' ? 'selected' : '' ?>>All Sources</option>
                        <option value="direct" <?= $highlightSourceFilter === 'direct' ? 'selected' : '' ?>>Direct Online</option>
                        <option value="external" <?= $highlightSourceFilter === 'external' ? 'selected' : '' ?>>External OTA</option>
                        <option value="manual" <?= $highlightSourceFilter === 'manual' ? 'selected' : '' ?>>Manual</option>
                        <option value="owner" <?= $highlightSourceFilter === 'owner' ? 'selected' : '' ?>>Owner Stay</option>
                    </select>
                    <a href="<?= htmlspecialchars($toggleRegistryHighlightUrl, ENT_QUOTES, 'UTF-8') ?>"
                       hx-get="<?= htmlspecialchars($toggleRegistryHighlightUrl, ENT_QUOTES, 'UTF-8') ?>"
                       hx-target="#reservation-calendar-container"
                       hx-swap="outerHTML"
                       hx-push-url="true"
                       role="button"
                       aria-pressed="<?= $isRegistryPendingHighlighted ? 'true' : 'false' ?>"
                       data-calendar-highlight-registry="true"
                       class="inline-flex items-center gap-1.5 px-2.5 py-1.5 text-xs font-semibold rounded-md border shadow-2xs transition cursor-pointer <?= $isRegistryPendingHighlighted ? 'bg-amber-50 text-amber-800 border-amber-300 hover:bg-amber-100' : 'bg-white text-gray-600 border-gray-300 hover:bg-gray-50 hover:text-gray-800' ?>">
                        <span class="w-2 h-2 rounded-full <?= $isRegistryPendingHighlighted ? 'bg-amber-500' : 'bg-gray-300' ?>" aria-hidden="true"></span>
                        Registry Pending
                    </a>
                    <?php if ($isHighlightActive): ?>
                        <a href="<?= htmlspecialchars($clearHighlightUrl, ENT_QUOTES, 'UTF-8') ?>"
                           hx-get="<?= htmlspecialchars($clearHighlightUrl, ENT_QUOTES, 'UTF-8') ?>"
                           hx-target="#reservation-calendar-container"
                           hx-swap="outerHTML"
                           hx-push-url="true"
                           data-calendar-highlight-clear="true"
                           class="inline-flex items-center px-2 py-1.5 text-xs font-semibold text-gray-600 bg-white border border-gray-300 rounded-md shadow-2xs hover:bg-gray-50 hover:text-indigo-700 transition cursor-pointer">
                            Clear
                        </a>
                    <?php endif; ?>
                </div>

                <div class="inline-flex items-center gap-1.5" role="group" aria-label="Calendar layers">
                    <a href="<?= htmlspecialchars($toggleRatesUrl, ENT_QUOTES, 'UTF-8') ?>"
                       hx-get="<?= htmlspecialchars($toggleRatesUrl, ENT_QUOTES, 'UTF-8') ?>"
                       hx-target="#reservation-calendar-container"
                       hx-swap="outerHTML"
                       hx-push-url="true"
                       role="button"
                       aria-pressed="<?= $showRatesLayer ? 'true' : 'false' ?>"
                       data-calendar-layer-toggle="rates"
                       class="inline-flex items-center gap-1.5 px-2.5 py-1.5 text-xs font-semibold rounded-md border shadow-2xs transition cursor-pointer <?= $showRatesLayer ? 'bg-indigo-50 text-indigo-800 border-indigo-300 hover:bg-indigo-100' : 'bg-white text-gray-500 border-gray-300 hover:bg-gray-50 hover:text-gray-700' ?>">
                        <span class="w-2 h-2 rounded-full <?= $showRatesLayer ? 'bg-indigo-500' : 'bg-gray-300' ?>" aria-hidden="true"></span>
                        Rates
                    </a>
                    <a href="<?= htmlspecialchars($toggleHolidaysUrl, ENT_QUOTES, 'UTF-8') ?>"
                       hx-get="<?= htmlspecialchars($toggleHolidaysUrl, ENT_QUOTES, 'UTF-8') ?>"
                       hx-target="#reservation-calendar-container"
                       hx-swap="outerHTML"
                       hx-push-url="true"
                       role="button"
                       aria-pressed="<?= $showHolidaysLayer ? 'true' : 'false' ?>"
                       data-calendar-layer-toggle="holidays"
                       class="inline-flex items-center gap-1.5 px-2.5 py-1.5 text-xs font-semibold rounded-md border shadow-2xs transition cursor-pointer <?= $showHolidaysLayer ? 'bg-teal-50 text-teal-800 border-teal-300 hover:bg-teal-100' : 'bg-white text-gray-500 border-gray-300 hover:bg-gray-50 hover:text-gray-700' ?>">
                        <span class="w-2 h-2 rounded-full <?= $showHolidaysLayer ? 'bg-teal-500' : 'bg-gray-300' ?>" aria-hidden="true"></span>
                        Holidays
                    </a>
                </div>

                <div class="flex items-center gap-2">
                    <label for="calendar-property-filter" class="text-[11px] font-bold text-gray-500 uppercase tracking-wider">Property</label>
                    <select id="calendar-property-filter"
                            name="property_id"
                            class="px-2.5 py-1.5 text-xs font-medium text-gray-800 bg-white border border-gray-300 rounded-md shadow-2xs focus:outline-none focus:ring-1 focus:ring-indigo-500 focus:border-indigo-500">
                        <option value="all" <?= $calendar->propertyFilter === 'all' ? 'selected' : '' ?>>All Properties</option>
                        <option value="1606" <?= $calendar->propertyFilter === '1606' ? 'selected' : '' ?>>Property 1606</option>
                        <option value="1707" <?= $calendar->propertyFilter === '1707' ? 'selected' : '' ?>>Property 1707</option>
                    </select>
                </div>
            </div>
        </form>
    </div>

    <?php if ($calendar->summary !== null): ?>
        <?php $summary = $calendar->summary; ?>
        <!-- Month Summary Strip -->
        <div data-calendar-month-summary="true"
             aria-label="Visible month operational summary"
             class="px-4 sm:px-5 py-2.5 border-b border-gray-200 bg-white flex flex-wrap items-center justify-between gap-2.5 text-xs">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-[11px] font-bold text-gray-400 uppercase tracking-wider">Month Occupancy:</span>
                <?php foreach ($summary->propertyMetrics as $metric): ?>
                    <div data-summary-property="<?= htmlspecialchars($metric->propertyId, ENT_QUOTES, 'UTF-8') ?>"
                         data-occupied-nights="<?= $metric->occupiedNights ?>"
                         data-available-nights="<?= $metric->availableNights ?>"
                         data-deducted-nights="<?= $metric->deductedNights ?>"
                         data-occupancy-pct="<?= number_format($metric->occupancyPercent, 1, '.', '') ?>"
                         class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md border <?= $metric->getBadgeCssClasses() ?>">
                        <span class="w-2 h-2 rounded-full shrink-0 <?= $metric->getDotCssClasses() ?>" aria-hidden="true"></span>
                        <span class="font-bold"><?= htmlspecialchars($metric->propertyLabel, ENT_QUOTES, 'UTF-8') ?>:</span>
                        <span class="font-mono font-semibold"><?= $metric->occupiedNights ?>/<?= $metric->availableNights ?></span>
                        <span class="text-[11px] opacity-80">Nights</span>
                        <span class="font-mono font-bold">(<?= number_format($metric->occupancyPercent, 1, '.', '') ?>%)</span>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <div data-summary-turnovers="<?= $summary->totalTurnovers ?>"
                     class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md border <?= $summary->totalTurnovers > 0 ? 'bg-blue-50 text-blue-800 border-blue-200' : 'bg-gray-50 text-gray-600 border-gray-200' ?>">
                    <span class="w-2 h-2 rounded-full shrink-0 <?= $summary->totalTurnovers > 0 ? 'bg-blue-600' : 'bg-gray-300' ?>" aria-hidden="true"></span>
                    <span class="font-semibold"><?= $summary->totalTurnovers ?> <?= $summary->totalTurnovers === 1 ? 'Turnover' : 'Turnovers' ?></span>
                </div>

                <div data-summary-warnings="<?= $summary->activeWarningsCount ?>"
                     data-summary-reservation-warnings="<?= $summary->reservationWarningsCount ?>"
                     class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md border <?= $summary->activeWarningsCount > 0 ? 'bg-rose-50 text-rose-800 border-rose-200' : 'bg-emerald-50 text-emerald-700 border-emerald-200' ?>">
                    <span class="w-2 h-2 rounded-full shrink-0 <?= $summary->activeWarningsCount > 0 ? 'bg-rose-500' : 'bg-emerald-500' ?>" aria-hidden="true"></span>
                    <span class="font-semibold"><?= $summary->activeWarningsCount ?> <?= $summary->activeWarningsCount === 1 ? 'Operational Warning' : 'Operational Warnings' ?></span>
                </div>

                <div data-summary-channel-blocks="<?= $summary->unonboardedChannelBlocksCount ?>"
                     class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md border <?= $summary->unonboardedChannelBlocksCount > 0 ? 'bg-orange-50 text-orange-800 border-orange-200' : 'bg-gray-50 text-gray-600 border-gray-200' ?>">
                    <span class="w-2 h-2 rounded-full shrink-0 <?= $summary->unonboardedChannelBlocksCount > 0 ? 'bg-orange-500' : 'bg-gray-300' ?>" aria-hidden="true"></span>
                    <span class="font-semibold"><?= $summary->unonboardedChannelBlocksCount ?> Un-onboarded <?= $summary->unonboardedChannelBlocksCount === 1 ? 'Channel Block' : 'Channel Blocks' ?></span>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Horizontal Scrollable Timeline Grid -->
    <div id="reservation-calendar-scroll"
         data-calendar-scroll="true"
         data-today-index="<?= $calendar->todayDayIndex !== null ? (string) $calendar->todayDayIndex : '' ?>"
         class="overflow-x-auto relative">
        <div style="<?= htmlspecialchars($canvasMinWidthStyle, ENT_QUOTES, 'UTF-8') ?>">

            <!-- Date Column Header Row -->
            <div class="flex border-b border-gray-200 bg-gray-50/90">
                <div class="sticky left-0 z-30 w-38 shrink-0 bg-gray-50 border-r border-gray-200 px-3 py-2.5 flex items-center text-[11px] font-bold text-gray-500 uppercase tracking-wider">
                    Property
                </div>
                <div class="flex-1 grid" style="<?= htmlspecialchars($gridColsStyle, ENT_QUOTES, 'UTF-8') ?>">
                    <?php foreach ($calendar->days as $day): ?>
                        <?php
                        $isHolidayHighlighted = $showHolidaysLayer && $day->isHoliday && $day->holidayName !== null;
                        $holidayPopoverPayload = $isHolidayHighlighted ? $day->getHolidayPopoverPayload() : null;
                        $holidayPopoverJson = $holidayPopoverPayload !== null
                            ? json_encode(
                                $holidayPopoverPayload,
                                JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
                            )
                            : null;
                        $dayMilestones = $isPrivilegedUser ? $day->parafiscalMilestones : [];
                        $headerBgClass = $day->isToday
                            ? 'bg-indigo-50/90 ring-1 ring-inset ring-indigo-200'
                            : ($isHolidayHighlighted
                                ? 'bg-teal-50/85'
                                : ($day->isWeekend ? 'bg-slate-100/75' : ''));
                        $weekdayTextClass = $day->isToday
                            ? 'text-indigo-700'
                            : ($isHolidayHighlighted
                                ? 'text-teal-700'
                                : ($day->isWeekend ? 'text-slate-600' : 'text-gray-400'));
                        ?>
                        <div data-calendar-day-header="<?= htmlspecialchars($day->date, ENT_QUOTES, 'UTF-8') ?>"
                             <?= $day->isToday ? 'data-calendar-today="true"' : '' ?>
                             <?php if ($isHolidayHighlighted): ?>
                                 data-calendar-holiday="true"
                                 data-holiday-name="<?= htmlspecialchars((string) $day->holidayName, ENT_QUOTES, 'UTF-8') ?>"
                                 data-calendar-popover="<?= htmlspecialchars((string) $holidayPopoverJson, ENT_QUOTES, 'UTF-8') ?>"
                                 tabindex="0"
                                 aria-label="<?= htmlspecialchars(sprintf('%s — Colombian Statutory Holiday: %s', $day->date, (string) $day->holidayName), ENT_QUOTES, 'UTF-8') ?>"
                             <?php endif; ?>
                             class="px-0.5 py-2 text-center border-r border-gray-200/70 last:border-r-0 select-none <?= $headerBgClass ?> <?= $isHolidayHighlighted ? 'cursor-help focus:outline-hidden focus:ring-2 focus:ring-inset focus:ring-teal-500' : '' ?>">
                            <div class="text-3xs font-semibold uppercase tracking-tight leading-none <?= $weekdayTextClass ?>">
                                <?= htmlspecialchars($day->weekdayShort, ENT_QUOTES, 'UTF-8') ?>
                            </div>
                            <div class="mt-1 flex items-center justify-center">
                                <span class="text-xs font-bold leading-none <?= $day->isToday ? 'inline-flex items-center justify-center w-5 h-5 rounded-full bg-indigo-600 text-white shadow-2xs' : ($isHolidayHighlighted ? 'text-teal-900' : ($day->isPast ? 'text-gray-400' : 'text-gray-800')) ?>">
                                    <?= $day->dayNumber ?>
                                </span>
                            </div>
                            <?php if ($isHolidayHighlighted): ?>
                                <div class="mt-1 flex items-center justify-center">
                                    <span data-calendar-holiday-badge="true"
                                          class="inline-flex items-center px-1 py-0.5 rounded-xs text-[9px] font-bold uppercase tracking-tight leading-none bg-teal-100 text-teal-800 border border-teal-300/80">
                                        HOL
                                    </span>
                                </div>
                            <?php endif; ?>
                            <?php if ($isPrivilegedUser && $dayMilestones !== []): ?>
                                <?php foreach ($dayMilestones as $milestone): ?>
                                    <?php
                                    $milestonePopoverJson = json_encode(
                                        $milestone->popoverPayload,
                                        JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
                                    );
                                    $milestoneAriaLabel = sprintf(
                                        'FONTUR Parafiscal Period %s statutory due date %s (%s). Open Financial Report.',
                                        $milestone->periodKey,
                                        $milestone->dueDate,
                                        $milestone->statusLabel
                                    );
                                    ?>
                                    <div class="mt-1 flex items-center justify-center">
                                        <a href="<?= htmlspecialchars($milestone->targetUrl, ENT_QUOTES, 'UTF-8') ?>"
                                           data-calendar-parafiscal-pill="true"
                                           data-parafiscal-period="<?= htmlspecialchars($milestone->periodKey, ENT_QUOTES, 'UTF-8') ?>"
                                           data-parafiscal-status="<?= htmlspecialchars($milestone->status, ENT_QUOTES, 'UTF-8') ?>"
                                           data-parafiscal-settled="<?= $milestone->isSettled ? '1' : '0' ?>"
                                           data-calendar-popover="<?= htmlspecialchars((string) $milestonePopoverJson, ENT_QUOTES, 'UTF-8') ?>"
                                           aria-label="<?= htmlspecialchars($milestoneAriaLabel, ENT_QUOTES, 'UTF-8') ?>"
                                           class="inline-flex items-center justify-center px-1 py-0.5 rounded-full text-[9px] font-bold leading-none border shadow-2xs transition focus:outline-hidden focus:ring-2 focus:ring-indigo-500 <?= $milestone->getPillCssClasses() ?>">
                                            <?= htmlspecialchars($milestone->shortLabel, ENT_QUOTES, 'UTF-8') ?>
                                        </a>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Property Timeline Rows -->
            <?php foreach ($calendar->properties as $property): ?>
                <div class="border-b border-gray-200 last:border-b-0">
                    <div data-calendar-property-row="<?= htmlspecialchars($property->propertyId, ENT_QUOTES, 'UTF-8') ?>"
                         class="flex bg-white">

                        <!-- Sticky Left Property Header -->
                        <div class="sticky left-0 z-20 w-38 shrink-0 bg-white border-r border-gray-200 px-3 py-3 flex items-center">
                            <span class="inline-flex items-center px-2.5 py-1 rounded-lg text-xs font-bold border shadow-2xs <?= $property->getBadgeCssClasses() ?>">
                                <span class="w-2 h-2 rounded-full mr-1.5 shrink-0 <?= $property->getDotCssClasses() ?>" aria-hidden="true"></span>
                                <?= htmlspecialchars($property->propertyLabel, ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>

                        <!-- Right Timeline Track -->
                        <div class="flex-1 relative min-h-14">

                            <!-- Background Daily Night Cells Grid -->
                            <div class="absolute inset-0 grid" style="<?= htmlspecialchars($gridColsStyle, ENT_QUOTES, 'UTF-8') ?>">
                                <?php foreach ($calendar->days as $day): ?>
                                    <?php
                                    $isOccupied = !empty($property->occupiedNightsByDate[$day->date]);
                                    $hasCheckout = !empty($property->checkoutDates[$day->date]);
                                    $hasCheckin = !empty($property->checkinDates[$day->date]);
                                    $isSelectable = $canManage && !$isOccupied;
                                    $isTurnover = !empty($property->turnoverDates[$day->date]);
                                    $isHolidayShaded = $showHolidaysLayer && $day->isHoliday;
                                    $cellBgClass = $day->isToday
                                        ? 'bg-indigo-50/40 ring-1 ring-inset ring-indigo-200/70'
                                        : ($isHolidayShaded
                                            ? 'bg-teal-50/55'
                                            : ($day->isWeekend ? 'bg-slate-50/60' : ''));
                                    $cellInteractionClass = $isSelectable
                                        ? 'cursor-crosshair hover:bg-indigo-50/70 transition-colors select-none'
                                        : 'select-none';
                                    ?>
                                    <div data-calendar-cell="true"
                                         data-property-id="<?= htmlspecialchars($property->propertyId, ENT_QUOTES, 'UTF-8') ?>"
                                         data-date="<?= htmlspecialchars($day->date, ENT_QUOTES, 'UTF-8') ?>"
                                         data-occupied="<?= $isOccupied ? '1' : '0' ?>"
                                         data-has-checkout="<?= $hasCheckout ? '1' : '0' ?>"
                                         data-has-checkin="<?= $hasCheckin ? '1' : '0' ?>"
                                         data-selectable="<?= $isSelectable ? '1' : '0' ?>"
                                         data-turnover="<?= $isTurnover ? '1' : '0' ?>"
                                         data-holiday="<?= $isHolidayShaded ? '1' : '0' ?>"
                                         class="border-r border-gray-100 last:border-r-0 <?= $cellBgClass ?> <?= $cellInteractionClass ?>">
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <?php if ($property->turnovers !== []): ?>
                                <!-- Same-Day Turnover Indicators -->
                                <div class="absolute inset-0 pointer-events-none z-20" data-calendar-turnover-layer="true">
                                    <?php foreach ($property->turnovers as $turnover): ?>
                                        <?php
                                        $turnoverPopoverJson = json_encode(
                                            $turnover->popoverPayload,
                                            JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
                                        );
                                        $turnoverAriaLabel = sprintf(
                                            'Turnover Indicator: %s on %s — Check-out: %s / Check-in: %s',
                                            $property->propertyLabel,
                                            $turnover->date,
                                            implode(', ', $turnover->departingGuests),
                                            implode(', ', $turnover->arrivingGuests)
                                        );
                                        ?>
                                        <div style="<?= htmlspecialchars($turnover->getInlinePositionStyle(), ENT_QUOTES, 'UTF-8') ?>"
                                             class="absolute top-0 bottom-0 -translate-x-1/2 flex flex-col items-center pointer-events-none">
                                            <span class="w-0.5 flex-1 bg-blue-500/75" aria-hidden="true"></span>
                                            <div tabindex="0"
                                                 role="note"
                                                 data-calendar-turnover="true"
                                                 data-property-id="<?= htmlspecialchars($turnover->propertyId, ENT_QUOTES, 'UTF-8') ?>"
                                                 data-date="<?= htmlspecialchars($turnover->date, ENT_QUOTES, 'UTF-8') ?>"
                                                 data-calendar-popover="<?= htmlspecialchars((string) $turnoverPopoverJson, ENT_QUOTES, 'UTF-8') ?>"
                                                 aria-label="<?= htmlspecialchars($turnoverAriaLabel, ENT_QUOTES, 'UTF-8') ?>"
                                                 class="pointer-events-auto absolute top-0.5 inline-flex items-center justify-center w-4 h-4 rounded-full bg-blue-600 text-white ring-2 ring-white shadow-xs cursor-help focus:outline-hidden focus:ring-2 focus:ring-blue-400">
                                                <svg class="w-2.5 h-2.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M8 7h12m0 0l-4-4m4 4l-4 4M16 17H4m0 0l4 4m-4-4l4-4" />
                                                </svg>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>

                            <!-- Foreground Non-Overlapping Sub-Lanes -->
                            <div class="relative z-10 py-2 space-y-1.5 pointer-events-none">
                                <?php foreach ($property->lanes as $lane): ?>
                                    <div class="relative h-9" data-calendar-lane="<?= $lane->index ?>">
                                        <?php foreach ($lane->bars as $bar): ?>
                                            <?php
                                            $isReservation = $bar->entityType === \OceanViewFlats\Admin\Service\Calendar\CalendarTimelineBar::TYPE_RESERVATION;
                                            $isMaintenanceBlock = $bar->entityType === \OceanViewFlats\Admin\Service\Calendar\CalendarTimelineBar::TYPE_MAINTENANCE_BLOCK;
                                            $isChannelBlock = $bar->entityType === \OceanViewFlats\Admin\Service\Calendar\CalendarTimelineBar::TYPE_CHANNEL_BLOCK;
                                            $isInteractiveBar = !$isChannelBlock || $canManage;
                                            $isBarDimmed = $isHighlightActive && !$bar->matchesHighlightFilter($highlightSourceFilter, $highlightRegistryFilter);

                                            $popoverData = $bar->popoverPayload;
                                            if ($isChannelBlock) {
                                                $popoverData['canOnboard'] = $canManage;
                                            }
                                            $popoverJson = json_encode(
                                                $popoverData,
                                                JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
                                            );
                                            $nightWord = $bar->nights === 1 ? 'Night' : 'Nights';
                                            $ariaLabel = sprintf(
                                                '%s, %s, %s to %s (%d %s), %s, %s%s%s',
                                                $bar->label,
                                                $property->propertyLabel,
                                                $bar->startDate,
                                                $bar->endDate,
                                                $bar->nights,
                                                $nightWord,
                                                $bar->sourceLabel,
                                                ucfirst($bar->status),
                                                $bar->hasConflict ? ', Booking conflict' : '',
                                                $bar->hasWarning ? ', Operational Warning: ' . implode('; ', $bar->warningMessages) : ''
                                            );

                                            $barIdAttr = $isReservation
                                                ? 'data-reservation-uid="' . htmlspecialchars($bar->id, ENT_QUOTES, 'UTF-8') . '"'
                                                : ($isMaintenanceBlock
                                                    ? 'data-block-id="' . htmlspecialchars($bar->id, ENT_QUOTES, 'UTF-8') . '"'
                                                    : 'data-channel-block-uid="' . htmlspecialchars($bar->id, ENT_QUOTES, 'UTF-8') . '"');
                                            $barCommonAttrs = sprintf(
                                                'style="%s" data-calendar-bar="true" data-bar-id="%s" %s data-entity-type="%s" data-source="%s" data-source-group="%s" data-status="%s" data-concluded="%s" data-has-conflict="%s" data-has-warning="%s" data-calendar-dimmed="%s" data-registry-completed="%s" data-continues-prev="%s" data-continues-next="%s" data-checkout-stub="%s" data-calendar-popover="%s" aria-label="%s"',
                                                htmlspecialchars($bar->getInlinePositionStyle(), ENT_QUOTES, 'UTF-8'),
                                                htmlspecialchars($bar->id, ENT_QUOTES, 'UTF-8'),
                                                $barIdAttr,
                                                htmlspecialchars($bar->entityType, ENT_QUOTES, 'UTF-8'),
                                                htmlspecialchars($bar->source, ENT_QUOTES, 'UTF-8'),
                                                htmlspecialchars($bar->sourceGroup, ENT_QUOTES, 'UTF-8'),
                                                htmlspecialchars($bar->status, ENT_QUOTES, 'UTF-8'),
                                                $bar->isConcluded ? '1' : '0',
                                                $bar->hasConflict ? '1' : '0',
                                                $bar->hasWarning ? '1' : '0',
                                                $isBarDimmed ? '1' : '0',
                                                $bar->registryCompleted ? '1' : '0',
                                                $bar->continuesFromPreviousMonth ? 'true' : 'false',
                                                $bar->continuesIntoNextMonth ? 'true' : 'false',
                                                $bar->isCheckoutStubOnly ? 'true' : 'false',
                                                htmlspecialchars((string) $popoverJson, ENT_QUOTES, 'UTF-8'),
                                                htmlspecialchars($ariaLabel, ENT_QUOTES, 'UTF-8')
                                            );
                                            $barClasses = 'pointer-events-auto absolute top-0 bottom-0 flex items-center gap-1 px-1.5 overflow-hidden text-left shadow-2xs transition focus:outline-hidden focus:ring-2 focus:ring-indigo-500 focus:ring-offset-1 '
                                                . ($isInteractiveBar ? 'cursor-pointer ' : 'cursor-default ')
                                                . $bar->getBarCssClasses($isBarDimmed);
                                            ?>
                                            <?php if ($isInteractiveBar): ?>
                                                <button type="button"
                                                        hx-get="<?= htmlspecialchars($bar->detailUrl, ENT_QUOTES, 'UTF-8') ?>"
                                                        hx-target="<?= htmlspecialchars($bar->htmxTarget, ENT_QUOTES, 'UTF-8') ?>"
                                                        hx-swap="innerHTML"
                                                        <?= $barCommonAttrs ?>
                                                        class="<?= htmlspecialchars($barClasses, ENT_QUOTES, 'UTF-8') ?>">
                                            <?php else: ?>
                                                <div tabindex="0"
                                                     role="note"
                                                     data-readonly-channel-block="true"
                                                     <?= $barCommonAttrs ?>
                                                     class="<?= htmlspecialchars($barClasses, ENT_QUOTES, 'UTF-8') ?>">
                                            <?php endif; ?>
                                                <?php if ($bar->continuesFromPreviousMonth): ?>
                                                    <span class="shrink-0 font-bold text-2xs leading-none" aria-hidden="true">&larr;</span>
                                                <?php endif; ?>
                                                <?php if ($bar->hasConflict): ?>
                                                    <span data-calendar-conflict="true"
                                                          class="shrink-0 inline-flex items-center justify-center w-3.5 h-3.5 rounded-full bg-rose-600 text-white text-3xs font-bold leading-none ring-1 ring-white shadow-2xs"
                                                          title="Booking conflict detected"
                                                          aria-label="Booking conflict">!</span>
                                                <?php endif; ?>
                                                <?php if ($bar->hasWarning): ?>
                                                    <span data-calendar-warning="true"
                                                          class="shrink-0 w-2.5 h-2.5 rounded-full bg-rose-500 ring-2 ring-white shadow-2xs"
                                                          title="<?= htmlspecialchars(implode(' • ', $bar->warningMessages), ENT_QUOTES, 'UTF-8') ?>"
                                                          aria-label="Operational Warning Indicator"></span>
                                                <?php endif; ?>
                                                <?php if (!$bar->isCheckoutStubOnly): ?>
                                                    <span class="truncate text-2xs font-semibold leading-tight">
                                                        <?= htmlspecialchars($bar->label, ENT_QUOTES, 'UTF-8') ?>
                                                    </span>
                                                    <?php if ($isChannelBlock && $canManage): ?>
                                                        <span data-channel-onboard-cue="true"
                                                              class="shrink-0 ml-auto px-1.5 py-0.5 rounded bg-orange-600 text-white text-3xs font-bold uppercase tracking-tight leading-none shadow-2xs">
                                                            Onboard
                                                        </span>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                                <?php if ($bar->continuesIntoNextMonth): ?>
                                                    <span class="shrink-0 font-bold text-2xs leading-none <?= ($isChannelBlock && $canManage && !$bar->isCheckoutStubOnly) ? '' : 'ml-auto' ?>" aria-hidden="true">&rarr;</span>
                                                <?php endif; ?>
                                            <?php if ($isInteractiveBar): ?>
                                                </button>
                                            <?php else: ?>
                                                </div>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                        </div>
                    </div>

                    <?php if ($showRatesLayer): ?>
                        <!-- Seasonal Rate Tier Sub-Row -->
                        <div data-calendar-rate-row="<?= htmlspecialchars($property->propertyId, ENT_QUOTES, 'UTF-8') ?>"
                             class="flex border-t border-gray-100 bg-gray-50/40">
                            <div class="sticky left-0 z-20 w-38 shrink-0 bg-gray-50 border-r border-gray-200 px-3 py-1 flex items-center text-[10px] font-semibold text-gray-500 uppercase tracking-wider">
                                Seasonal Rates
                            </div>
                            <div class="flex-1 grid h-7" style="<?= htmlspecialchars($gridColsStyle, ENT_QUOTES, 'UTF-8') ?>">
                                <?php foreach ($property->rateBands as $band): ?>
                                    <?php
                                    $bandPopoverJson = json_encode(
                                        $band->popoverPayload,
                                        JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
                                    );
                                    $minStayWord = $band->minimumStay === 1 ? 'Night' : 'Nights';
                                    $bandAriaLabel = sprintf(
                                        '%s Seasonal Rate Tier: %s, %s COP per Night, minimum %d %s, %s to %s. Manage in Rates.',
                                        $property->propertyLabel,
                                        $band->seasonName,
                                        $band->getFormattedNightlyRate(),
                                        $band->minimumStay,
                                        $minStayWord,
                                        $band->tierStartDate,
                                        $band->tierEndDate
                                    );
                                    ?>
                                    <a href="<?= htmlspecialchars($band->ratesUrl, ENT_QUOTES, 'UTF-8') ?>"
                                       style="<?= htmlspecialchars($band->getGridColumnStyle(), ENT_QUOTES, 'UTF-8') ?>"
                                       data-calendar-rate-band="true"
                                       data-property-id="<?= htmlspecialchars($band->propertyId, ENT_QUOTES, 'UTF-8') ?>"
                                       data-rate-fallback="<?= $band->isDefaultFallback ? '1' : '0' ?>"
                                       data-band-start="<?= htmlspecialchars($band->bandStartDate, ENT_QUOTES, 'UTF-8') ?>"
                                       data-band-end="<?= htmlspecialchars($band->bandEndDate, ENT_QUOTES, 'UTF-8') ?>"
                                       data-calendar-popover="<?= htmlspecialchars((string) $bandPopoverJson, ENT_QUOTES, 'UTF-8') ?>"
                                       aria-label="<?= htmlspecialchars($bandAriaLabel, ENT_QUOTES, 'UTF-8') ?>"
                                       class="flex items-center gap-1 px-1.5 overflow-hidden text-3xs leading-none transition focus:outline-hidden focus:ring-2 focus:ring-inset focus:ring-indigo-500 <?= $band->getBandCssClasses() ?>">
                                        <?php if ($band->isDefaultFallback): ?>
                                            <span class="w-1.5 h-1.5 rounded-full bg-amber-500 shrink-0" aria-hidden="true"></span>
                                        <?php endif; ?>
                                        <span class="truncate font-semibold">
                                            <?= htmlspecialchars($band->isDefaultFallback ? 'Default' : $band->seasonName, ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                        <span class="shrink-0 font-mono opacity-85">
                                            <?= htmlspecialchars($band->getFormattedNightlyRate(), ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

        </div>
    </div>

    <!-- Compact Inline Color Legend -->
    <div data-calendar-legend="true" class="px-4 sm:px-5 py-3 border-t border-gray-200 bg-gray-50/50 flex flex-wrap items-center justify-between gap-3 text-xs text-gray-600">
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <span class="text-[11px] font-bold text-gray-400 uppercase tracking-wider">Booking Source:</span>
            <div class="inline-flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-xs bg-emerald-600 inline-block shrink-0" aria-hidden="true"></span>
                <span>Direct Online</span>
            </div>
            <div class="inline-flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-xs bg-sky-600 inline-block shrink-0" aria-hidden="true"></span>
                <span>External OTA</span>
            </div>
            <div class="inline-flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-xs bg-indigo-600 inline-block shrink-0" aria-hidden="true"></span>
                <span>Manual</span>
            </div>
            <div class="inline-flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-xs bg-slate-600 inline-block shrink-0" aria-hidden="true"></span>
                <span>Owner Stay</span>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-x-4 gap-y-2 text-gray-500">
            <div class="inline-flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-xs bg-amber-50 border-2 border-dashed border-amber-500 inline-block shrink-0" aria-hidden="true"></span>
                <span>Pending Reservation</span>
            </div>
            <div class="inline-flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-xs bg-stone-100 border border-amber-500/80 calendar-bar-maintenance-hatch inline-block shrink-0" aria-hidden="true"></span>
                <span>Maintenance Block</span>
            </div>
            <div class="inline-flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-xs bg-orange-50 border-2 border-dashed border-orange-500 calendar-bar-channel-hatch inline-block shrink-0" aria-hidden="true"></span>
                <span>Channel Block</span>
            </div>
            <div class="inline-flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-xs bg-emerald-600 opacity-60 inline-block shrink-0" aria-hidden="true"></span>
                <span>Concluded</span>
            </div>
            <div class="inline-flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-full bg-blue-600 inline-block shrink-0" aria-hidden="true"></span>
                <span>Turnover Indicator</span>
            </div>
            <div class="inline-flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-full bg-rose-500 inline-block shrink-0" aria-hidden="true"></span>
                <span>Operational Warning</span>
            </div>
            <div class="inline-flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-full bg-rose-600 inline-block shrink-0" aria-hidden="true"></span>
                <span>Conflict</span>
            </div>
            <div class="inline-flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-full bg-indigo-600 inline-block shrink-0" aria-hidden="true"></span>
                <span>Today</span>
            </div>
            <div class="inline-flex items-center gap-1.5">
                <span class="inline-flex items-center px-1 py-0.5 rounded-xs text-[9px] font-bold leading-none bg-teal-100 text-teal-800 border border-teal-300/80" aria-hidden="true">HOL</span>
                <span>Colombian Statutory Holiday</span>
            </div>
            <div class="inline-flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-xs bg-amber-50 border border-amber-300 inline-block shrink-0" aria-hidden="true"></span>
                <span>Default Rate Gap</span>
            </div>
            <?php if ($isPrivilegedUser): ?>
                <div class="inline-flex items-center gap-1.5">
                    <span class="w-3 h-3 rounded-full bg-rose-100 border border-rose-300 inline-block shrink-0" aria-hidden="true"></span>
                    <span>Parafiscal Due</span>
                </div>
            <?php endif; ?>
        </div>
    </div>

</div>
