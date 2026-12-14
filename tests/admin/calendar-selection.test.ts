import assert from "node:assert/strict";
import test from "node:test";
import selectionHelper from "../../admin/public/assets/calendar-selection.js";

const {
	addDaysIso,
	buildSelectionActionUrls,
	clampPopoverPosition,
	extendNightSelection,
	isCellEligibleToStart,
	startNightSelection,
} = selectionHelper;

type TestNightCell = {
	date: string;
	occupied: boolean;
	hasCheckout?: boolean;
	hasCheckin?: boolean;
};

function buildMonthCells(
	year: number,
	month: number,
	daysInMonth: number,
	intervals: Array<{
		start: string;
		end: string;
		isReservation?: boolean;
	}> = [],
): TestNightCell[] {
	const occupied = new Set<string>();
	const checkouts = new Set<string>();
	const checkins = new Set<string>();

	for (const interval of intervals) {
		if (interval.isReservation !== false) {
			checkins.add(interval.start);
			checkouts.add(interval.end);
		}
		let cursor: string | null = interval.start;
		while (cursor !== null && cursor < interval.end) {
			occupied.add(cursor);
			cursor = addDaysIso(cursor, 1);
		}
	}

	const ym = `${String(year).padStart(4, "0")}-${String(month).padStart(2, "0")}`;
	const cells: TestNightCell[] = [];
	for (let day = 1; day <= daysInMonth; day++) {
		const date = `${ym}-${String(day).padStart(2, "0")}`;
		cells.push({
			date,
			occupied: occupied.has(date),
			hasCheckout: checkouts.has(date),
			hasCheckin: checkins.has(date),
		});
	}
	return cells;
}

test("addDaysIso: handles month-end, year-end, leap-year rollovers and rejects invalid dates", () => {
	assert.equal(addDaysIso("2026-05-08", 1), "2026-05-09");
	assert.equal(addDaysIso("2026-05-31", 1), "2026-06-01");
	assert.equal(addDaysIso("2026-12-31", 1), "2027-01-01");
	assert.equal(addDaysIso("2028-02-28", 1), "2028-02-29");
	assert.equal(addDaysIso("2028-02-29", 1), "2028-03-01");
	assert.equal(addDaysIso("2026-05-01", -1), "2026-04-30");
	assert.equal(addDaysIso("2026-02-29", 1), null);
	assert.equal(addDaysIso("2026-04-31", 1), null);
	assert.equal(addDaysIso("invalid-date", 1), null);
});

test("startNightSelection: single vacant Night cell click selects 1 Night [date, date+1) including month-end", () => {
	const cells = buildMonthCells(2026, 5, 31, [
		{ start: "2026-05-10", end: "2026-05-13" },
	]);

	const single = startNightSelection("1606", cells, "2026-05-08");
	assert.ok(single);
	assert.equal(single.propertyId, "1606");
	assert.equal(single.startDate, "2026-05-08");
	assert.equal(single.endDate, "2026-05-09");
	assert.equal(single.nights, 1);
	assert.deepEqual(single.selectedDates, ["2026-05-08"]);
	assert.equal(single.clamped, false);
	assert.equal(single.startsOnTurnover, false);
	assert.equal(single.endsOnTurnover, false);

	// Month-end 1-Night selection rolls endDate cleanly into June
	const monthEnd = startNightSelection("1707", cells, "2026-05-31");
	assert.ok(monthEnd);
	assert.equal(monthEnd.startDate, "2026-05-31");
	assert.equal(monthEnd.endDate, "2026-06-01");
	assert.equal(monthEnd.nights, 1);

	// Starting on an occupied Night (including Check-in Date May 10) is rejected
	assert.equal(isCellEligibleToStart(cells[9]), false);
	assert.equal(startNightSelection("1606", cells, "2026-05-10"), null);
	assert.equal(startNightSelection("1606", cells, "2026-05-11"), null);
	assert.equal(startNightSelection("1606", cells, "2026-05-12"), null);
});

test("extendNightSelection: forward and reverse multi-Night drags compute half-open [firstNight, lastNight+1)", () => {
	const cells = buildMonthCells(2026, 5, 31);

	// Forward drag May 4..May 6 => 3 Nights [2026-05-04, 2026-05-07)
	const startForward = startNightSelection("1606", cells, "2026-05-04");
	assert.ok(startForward);
	const forward = extendNightSelection(startForward, cells, "2026-05-06");
	assert.ok(forward);
	assert.equal(forward.startDate, "2026-05-04");
	assert.equal(forward.endDate, "2026-05-07");
	assert.equal(forward.nights, 3);
	assert.deepEqual(forward.selectedDates, [
		"2026-05-04",
		"2026-05-05",
		"2026-05-06",
	]);
	assert.equal(forward.clamped, false);

	// Shrinking back to anchor returns 1-Night selection
	const shrunk = extendNightSelection(forward, cells, "2026-05-04");
	assert.ok(shrunk);
	assert.equal(shrunk.startDate, "2026-05-04");
	assert.equal(shrunk.endDate, "2026-05-05");
	assert.equal(shrunk.nights, 1);

	// Reverse drag May 9..May 7 => 3 Nights [2026-05-07, 2026-05-10)
	const startReverse = startNightSelection("1707", cells, "2026-05-09");
	assert.ok(startReverse);
	const reversed = extendNightSelection(startReverse, cells, "2026-05-07");
	assert.ok(reversed);
	assert.equal(reversed.startDate, "2026-05-07");
	assert.equal(reversed.endDate, "2026-05-10");
	assert.equal(reversed.nights, 3);
	assert.deepEqual(reversed.selectedDates, [
		"2026-05-07",
		"2026-05-08",
		"2026-05-09",
	]);
	assert.equal(reversed.clamped, false);

	// Swinging past anchor forward during the same drag updates around anchorDate (May 9)
	const swungForward = extendNightSelection(reversed, cells, "2026-05-11");
	assert.ok(swungForward);
	assert.equal(swungForward.startDate, "2026-05-09");
	assert.equal(swungForward.endDate, "2026-05-12");
	assert.equal(swungForward.nights, 3);
});

test("same-day Turnover eligibility: vacant afternoon on Check-out Date and vacant morning on next Check-in Date", () => {
	// Stay A: [2026-05-04, 2026-05-07) -> May 7 afternoon is vacant (hasCheckout=true, occupied=false)
	// Stay B: [2026-05-10, 2026-05-12) -> May 10 morning is vacant (hasCheckin=true, occupied=true)
	// Prior-month stub checking out on May 1: [2026-04-28, 2026-05-01)
	const cells = buildMonthCells(2026, 5, 31, [
		{ start: "2026-04-28", end: "2026-05-01" },
		{ start: "2026-05-04", end: "2026-05-07" },
		{ start: "2026-05-10", end: "2026-05-12" },
	]);

	// Day-1 Check-out Date (vacant afternoon half) is eligible to start a stay
	const day1Sel = startNightSelection("1606", cells, "2026-05-01");
	assert.ok(day1Sel);
	assert.equal(day1Sel.startDate, "2026-05-01");
	assert.equal(day1Sel.endDate, "2026-05-02");
	assert.equal(day1Sel.startsOnTurnover, true);

	// Starting on Stay A's Check-out Date May 7 and dragging to May 9 produces [May 7, May 10)
	// using May 10's vacant morning half as Check-out Date
	const turnoverStart = startNightSelection("1606", cells, "2026-05-07");
	assert.ok(turnoverStart);
	assert.equal(turnoverStart.startsOnTurnover, true);
	assert.equal(turnoverStart.endsOnTurnover, false);

	const fullGap = extendNightSelection(turnoverStart, cells, "2026-05-09");
	assert.ok(fullGap);
	assert.equal(fullGap.startDate, "2026-05-07");
	assert.equal(fullGap.endDate, "2026-05-10");
	assert.equal(fullGap.nights, 3);
	assert.equal(fullGap.clamped, false);
	assert.equal(fullGap.startsOnTurnover, true);
	assert.equal(fullGap.endsOnTurnover, true);

	// 1-Night gap sandwiched between two stays (only May 12 vacant between [10, 12) and [13, 15))
	const tightCells = buildMonthCells(2026, 5, 31, [
		{ start: "2026-05-10", end: "2026-05-12" },
		{ start: "2026-05-13", end: "2026-05-15" },
	]);
	const oneNightGap = startNightSelection("1606", tightCells, "2026-05-12");
	assert.ok(oneNightGap);
	assert.equal(oneNightGap.startDate, "2026-05-12");
	assert.equal(oneNightGap.endDate, "2026-05-13");
	assert.equal(oneNightGap.nights, 1);
	assert.equal(oneNightGap.startsOnTurnover, true);
	assert.equal(oneNightGap.endsOnTurnover, true);

	// Dragging either direction from the 1-Night gap clamps to [May 12, May 13)
	const clampedRight = extendNightSelection(
		oneNightGap,
		tightCells,
		"2026-05-16",
	);
	assert.ok(clampedRight);
	assert.equal(clampedRight.startDate, "2026-05-12");
	assert.equal(clampedRight.endDate, "2026-05-13");
	assert.equal(clampedRight.clamped, true);

	const clampedLeft = extendNightSelection(
		oneNightGap,
		tightCells,
		"2026-05-08",
	);
	assert.ok(clampedLeft);
	assert.equal(clampedLeft.startDate, "2026-05-12");
	assert.equal(clampedLeft.endDate, "2026-05-13");
	assert.equal(clampedLeft.clamped, true);
});

test("occupied-Night boundary clamping: forward and reverse drags clamp cleanly at Reservation, Maintenance Block, and Channel Block conflicts", () => {
	// Confirmed Reservation [May 4, May 7)
	// Maintenance Block [May 10, May 13) (isReservation=false)
	// Un-onboarded Channel Block [May 16, May 19) (isReservation=false)
	const cells = buildMonthCells(2026, 5, 31, [
		{ start: "2026-05-04", end: "2026-05-07", isReservation: true },
		{ start: "2026-05-10", end: "2026-05-13", isReservation: false },
		{ start: "2026-05-16", end: "2026-05-19", isReservation: false },
	]);

	// Forward drag from May 7 into Maintenance Block (May 10) and beyond (May 15) clamps at May 9 -> [May 7, May 10)
	const start7 = startNightSelection("1606", cells, "2026-05-07");
	assert.ok(start7);

	const hitBlock = extendNightSelection(start7, cells, "2026-05-10");
	assert.ok(hitBlock);
	assert.equal(hitBlock.startDate, "2026-05-07");
	assert.equal(hitBlock.endDate, "2026-05-10");
	assert.equal(hitBlock.nights, 3);
	assert.equal(hitBlock.clamped, true);
	assert.equal(hitBlock.endsOnTurnover, true);

	const pastBlock = extendNightSelection(start7, cells, "2026-05-15");
	assert.ok(pastBlock);
	assert.equal(pastBlock.startDate, "2026-05-07");
	assert.equal(pastBlock.endDate, "2026-05-10");
	assert.equal(pastBlock.nights, 3);
	assert.equal(pastBlock.clamped, true);

	// Reverse drag from May 9 across Stay A (May 4..6) onto vacant May 2 clamps cleanly at May 7 -> [May 7, May 10)
	const start9 = startNightSelection("1606", cells, "2026-05-09");
	assert.ok(start9);
	const clampedReverse = extendNightSelection(start9, cells, "2026-05-02");
	assert.ok(clampedReverse);
	assert.equal(clampedReverse.startDate, "2026-05-07");
	assert.equal(clampedReverse.endDate, "2026-05-10");
	assert.equal(clampedReverse.nights, 3);
	assert.equal(clampedReverse.clamped, true);
	assert.equal(clampedReverse.startsOnTurnover, true);

	// Release date of Maintenance Block (May 13) is vacant & eligible; dragging into Channel Block (May 16..18) clamps at May 15 -> [May 13, May 16)
	const start13 = startNightSelection("1606", cells, "2026-05-13");
	assert.ok(start13);
	const clampedAtChannel = extendNightSelection(start13, cells, "2026-05-20");
	assert.ok(clampedAtChannel);
	assert.equal(clampedAtChannel.startDate, "2026-05-13");
	assert.equal(clampedAtChannel.endDate, "2026-05-16");
	assert.equal(clampedAtChannel.nights, 3);
	assert.equal(clampedAtChannel.clamped, true);
});

test("buildSelectionActionUrls: builds pre-filled /reservations/new and /calendar-blocks/new HTMX modal URLs", () => {
	const urls = buildSelectionActionUrls({
		propertyId: "1707",
		startDate: "2026-05-07",
		endDate: "2026-05-10",
	});
	assert.deepEqual(urls, {
		newReservationUrl:
			"/reservations/new?property_id=1707&check_in=2026-05-07&check_out=2026-05-10",
		newMaintenanceBlockUrl:
			"/calendar-blocks/new?property_id=1707&start_date=2026-05-07&end_date=2026-05-10",
	});

	assert.equal(
		buildSelectionActionUrls({
			propertyId: "1606",
			startDate: "2026-05-10",
			endDate: "2026-05-10",
		}),
		null,
	);
	assert.equal(
		buildSelectionActionUrls({
			propertyId: "",
			startDate: "2026-05-07",
			endDate: "2026-05-10",
		}),
		null,
	);
});

test("clampPopoverPosition: flips vertically near bottom edge and clamps horizontally within viewport", () => {
	// Centered cleanly below anchor in open space
	const below = clampPopoverPosition(
		{ left: 400, right: 520, top: 200, bottom: 256 },
		{ width: 256, height: 168 },
		{ width: 1280, height: 800 },
	);
	assert.equal(below.placement, "bottom");
	assert.equal(below.left, 332);
	assert.equal(below.top, 264);

	// Flips above anchor when bottom overflows viewport
	const flipped = clampPopoverPosition(
		{ left: 400, right: 520, top: 680, bottom: 736 },
		{ width: 256, height: 168 },
		{ width: 1280, height: 800 },
	);
	assert.equal(flipped.placement, "top");
	assert.equal(flipped.top, 504);

	// Clamps to left viewport margin when anchor is near left edge
	const leftClamped = clampPopoverPosition(
		{ left: 4, right: 44, top: 200, bottom: 256 },
		{ width: 256, height: 168 },
		{ width: 1280, height: 800 },
	);
	assert.equal(leftClamped.left, 12);

	// Clamps to right viewport margin when anchor is near right edge
	const rightClamped = clampPopoverPosition(
		{ left: 1220, right: 1276, top: 200, bottom: 256 },
		{ width: 256, height: 168 },
		{ width: 1280, height: 800 },
	);
	assert.equal(rightClamped.left, 1280 - 256 - 12);
});
