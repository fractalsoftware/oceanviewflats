<?php
/**
 * HTMX Partial: Monthly Multi-Property Reservation Calendar Timeline.
 *
 * @var \OceanViewFlats\Admin\Service\Calendar\ReservationCalendarViewData $calendar
 * @var array<string, mixed> $filters
 * @var array<string, mixed> $currentUser
 */

$buildCalendarUrl = static function (string $targetMonth, string $targetProperty): string {
    $params = [
        'view' => 'calendar',
        'month' => $targetMonth,
    ];
    if ($targetProperty !== 'all') {
        $params['property_id'] = $targetProperty;
    }

    return '/reservations?' . http_build_query($params);
};

$currentCalendarUrl = $buildCalendarUrl($calendar->month, $calendar->propertyFilter);
$prevCalendarUrl = $buildCalendarUrl($calendar->previousMonth, $calendar->propertyFilter);
$nextCalendarUrl = $buildCalendarUrl($calendar->nextMonth, $calendar->propertyFilter);
$todayCalendarUrl = $buildCalendarUrl($calendar->todayMonth, $calendar->propertyFilter);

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
              hx-trigger="submit, change from:#calendar-property-filter, change from:#calendar-month-part, change from:#calendar-year-part"
              class="flex flex-col lg:flex-row lg:items-center justify-between gap-3">
            <input type="hidden" name="view" value="calendar">
            <input type="hidden" id="calendar-month-value" name="month" value="<?= htmlspecialchars($calendar->month, ENT_QUOTES, 'UTF-8') ?>">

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

            <!-- Right Cluster: Property Filter -->
            <div class="flex flex-wrap items-center gap-3">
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
                        <div data-calendar-day-header="<?= htmlspecialchars($day->date, ENT_QUOTES, 'UTF-8') ?>"
                             <?= $day->isToday ? 'data-calendar-today="true"' : '' ?>
                             class="px-0.5 py-2 text-center border-r border-gray-200/70 last:border-r-0 select-none <?= $day->isToday ? 'bg-indigo-50/90 ring-1 ring-inset ring-indigo-200' : ($day->isWeekend ? 'bg-slate-100/75' : '') ?>">
                            <div class="text-3xs font-semibold uppercase tracking-tight leading-none <?= $day->isToday ? 'text-indigo-700' : ($day->isWeekend ? 'text-slate-600' : 'text-gray-400') ?>">
                                <?= htmlspecialchars($day->weekdayShort, ENT_QUOTES, 'UTF-8') ?>
                            </div>
                            <div class="mt-1 flex items-center justify-center">
                                <span class="text-xs font-bold leading-none <?= $day->isToday ? 'inline-flex items-center justify-center w-5 h-5 rounded-full bg-indigo-600 text-white shadow-2xs' : ($day->isPast ? 'text-gray-400' : 'text-gray-800') ?>">
                                    <?= $day->dayNumber ?>
                                </span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Property Timeline Rows -->
            <?php foreach ($calendar->properties as $property): ?>
                <div data-calendar-property-row="<?= htmlspecialchars($property->propertyId, ENT_QUOTES, 'UTF-8') ?>"
                     class="flex border-b border-gray-200 last:border-b-0 bg-white">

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
                                ?>
                                <div data-calendar-cell="true"
                                     data-property-id="<?= htmlspecialchars($property->propertyId, ENT_QUOTES, 'UTF-8') ?>"
                                     data-date="<?= htmlspecialchars($day->date, ENT_QUOTES, 'UTF-8') ?>"
                                     data-occupied="<?= $isOccupied ? '1' : '0' ?>"
                                     data-has-checkout="<?= $hasCheckout ? '1' : '0' ?>"
                                     data-has-checkin="<?= $hasCheckin ? '1' : '0' ?>"
                                     class="border-r border-gray-100 last:border-r-0 <?= $day->isToday ? 'bg-indigo-50/40 ring-1 ring-inset ring-indigo-200/70' : ($day->isWeekend ? 'bg-slate-50/60' : '') ?>">
                                </div>
                            <?php endforeach; ?>
                        </div>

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
                                            '%s, %s, %s to %s (%d %s), %s, %s%s',
                                            $bar->label,
                                            $property->propertyLabel,
                                            $bar->startDate,
                                            $bar->endDate,
                                            $bar->nights,
                                            $nightWord,
                                            $bar->sourceLabel,
                                            ucfirst($bar->status),
                                            $bar->hasConflict ? ', Booking conflict' : ''
                                        );

                                        $barIdAttr = $isReservation
                                            ? 'data-reservation-uid="' . htmlspecialchars($bar->id, ENT_QUOTES, 'UTF-8') . '"'
                                            : ($isMaintenanceBlock
                                                ? 'data-block-id="' . htmlspecialchars($bar->id, ENT_QUOTES, 'UTF-8') . '"'
                                                : 'data-channel-block-uid="' . htmlspecialchars($bar->id, ENT_QUOTES, 'UTF-8') . '"');
                                        $barCommonAttrs = sprintf(
                                            'style="%s" data-calendar-bar="true" data-bar-id="%s" %s data-entity-type="%s" data-source="%s" data-source-group="%s" data-status="%s" data-has-conflict="%s" data-registry-completed="%s" data-continues-prev="%s" data-continues-next="%s" data-checkout-stub="%s" data-calendar-popover="%s" aria-label="%s"',
                                            htmlspecialchars($bar->getInlinePositionStyle(), ENT_QUOTES, 'UTF-8'),
                                            htmlspecialchars($bar->id, ENT_QUOTES, 'UTF-8'),
                                            $barIdAttr,
                                            htmlspecialchars($bar->entityType, ENT_QUOTES, 'UTF-8'),
                                            htmlspecialchars($bar->source, ENT_QUOTES, 'UTF-8'),
                                            htmlspecialchars($bar->sourceGroup, ENT_QUOTES, 'UTF-8'),
                                            htmlspecialchars($bar->status, ENT_QUOTES, 'UTF-8'),
                                            $bar->hasConflict ? '1' : '0',
                                            $bar->registryCompleted ? '1' : '0',
                                            $bar->continuesFromPreviousMonth ? 'true' : 'false',
                                            $bar->continuesIntoNextMonth ? 'true' : 'false',
                                            $bar->isCheckoutStubOnly ? 'true' : 'false',
                                            htmlspecialchars((string) $popoverJson, ENT_QUOTES, 'UTF-8'),
                                            htmlspecialchars($ariaLabel, ENT_QUOTES, 'UTF-8')
                                        );
                                        $barClasses = 'pointer-events-auto absolute top-0 bottom-0 flex items-center gap-1 px-1.5 overflow-hidden text-left shadow-2xs transition focus:outline-hidden focus:ring-2 focus:ring-indigo-500 focus:ring-offset-1 '
                                            . ($isInteractiveBar ? 'cursor-pointer ' : 'cursor-default ')
                                            . $bar->getBarCssClasses();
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
                <span class="w-3 h-3 rounded-full bg-rose-600 inline-block shrink-0" aria-hidden="true"></span>
                <span>Conflict</span>
            </div>
            <div class="inline-flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-full bg-indigo-600 inline-block shrink-0" aria-hidden="true"></span>
                <span>Today</span>
            </div>
        </div>
    </div>

</div>
