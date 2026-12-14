/**
 * Pure, side-effect-free Night-range selection and boundary-clamping helper
 * for the Admin Console Reservation Calendar.
 *
 * Implements half-open Night semantics [startDate, endDate):
 * - Clicking a single vacant Night cell selects 1 Night: [date, date + 1 day).
 * - Dragging forward or backward across contiguous vacant Nights within one
 *   Property row selects [firstNight, lastNight + 1 day).
 * - A Check-out Date whose Night is vacant (occupied === false, hasCheckout === true)
 *   remains eligible to start a new stay or Maintenance Block (same-day Turnover).
 * - Dragging toward or across an occupied Night clamps cleanly at the last
 *   contiguous vacant Night before the conflict, so endDate naturally lands on
 *   the vacant morning half of the next stay's Check-in Date.
 */
(() => {
	const ISO_DATE_RE = /^(\d{4})-(\d{2})-(\d{2})$/;

	/**
	 * Adds a signed integer number of days to an ISO YYYY-MM-DD date string using
	 * UTC calendar arithmetic (DST-safe and timezone-independent).
	 *
	 * @param {string} dateStr
	 * @param {number} deltaDays
	 * @returns {string | null}
	 */
	function addDaysIso(dateStr, deltaDays) {
		if (
			typeof dateStr !== "string" ||
			typeof deltaDays !== "number" ||
			!Number.isInteger(deltaDays)
		) {
			return null;
		}

		const match = ISO_DATE_RE.exec(dateStr);
		if (!match) {
			return null;
		}

		const year = Number(match[1]);
		const month = Number(match[2]);
		const day = Number(match[3]);
		const base = new Date(Date.UTC(year, month - 1, day));

		// Reject rolled-over invalid dates like 2026-02-29 or 2026-04-31
		if (
			base.getUTCFullYear() !== year ||
			base.getUTCMonth() !== month - 1 ||
			base.getUTCDate() !== day
		) {
			return null;
		}

		base.setUTCDate(base.getUTCDate() + deltaDays);
		const outYear = String(base.getUTCFullYear()).padStart(4, "0");
		const outMonth = String(base.getUTCMonth() + 1).padStart(2, "0");
		const outDay = String(base.getUTCDate()).padStart(2, "0");
		return `${outYear}-${outMonth}-${outDay}`;
	}

	/**
	 * Determines whether a calendar Night cell is eligible to start a new stay or
	 * Maintenance Block. Vacant afternoon halves on Check-out Dates have
	 * occupied === false and return true. Occupied Nights (including Check-in Dates
	 * whose afternoon/Night is already taken) return false.
	 *
	 * @param {{ date?: unknown, occupied?: unknown, hasCheckout?: unknown, hasCheckin?: unknown } | null | undefined} cell
	 * @returns {boolean}
	 */
	function isCellEligibleToStart(cell) {
		if (!cell || typeof cell !== "object") {
			return false;
		}
		if (typeof cell.date !== "string" || addDaysIso(cell.date, 0) === null) {
			return false;
		}
		return !cell.occupied;
	}

	/**
	 * Builds a normalized immutable NightRangeSelection snapshot from cell indices.
	 *
	 * @param {string} propertyId
	 * @param {Array<{ date: string, occupied: boolean, hasCheckout?: boolean, hasCheckin?: boolean }>} cells
	 * @param {number} anchorIndex
	 * @param {number} startIndex
	 * @param {number} endIndex
	 * @param {boolean} clamped
	 */
	function buildSelectionSnapshot(
		propertyId,
		cells,
		anchorIndex,
		startIndex,
		endIndex,
		clamped,
	) {
		const startCell = cells[startIndex];
		const endCell = cells[endIndex];
		const endDate = addDaysIso(endCell.date, 1);
		if (!endDate) {
			return null;
		}

		const selectedDates = [];
		for (let i = startIndex; i <= endIndex; i++) {
			selectedDates.push(cells[i].date);
		}

		const nextCell = cells[endIndex + 1] || null;
		const endsOnTurnover = Boolean(
			nextCell &&
				nextCell.date === endDate &&
				(nextCell.hasCheckin || nextCell.occupied),
		);

		return {
			propertyId: String(propertyId),
			anchorDate: cells[anchorIndex].date,
			anchorIndex,
			startIndex,
			endIndex,
			startDate: startCell.date,
			endDate,
			nights: endIndex - startIndex + 1,
			selectedDates,
			clamped: Boolean(clamped),
			startsOnTurnover: Boolean(startCell.hasCheckout),
			endsOnTurnover,
		};
	}

	/**
	 * Starts a 1-Night half-open selection [anchorDate, anchorDate + 1) on a single
	 * Property row if the anchor cell is vacant.
	 *
	 * @param {string} propertyId
	 * @param {Array<{ date: string, occupied: boolean, hasCheckout?: boolean, hasCheckin?: boolean }>} cells
	 * @param {string} anchorDate
	 */
	function startNightSelection(propertyId, cells, anchorDate) {
		if (
			typeof propertyId !== "string" ||
			propertyId.trim() === "" ||
			!Array.isArray(cells) ||
			cells.length === 0 ||
			typeof anchorDate !== "string"
		) {
			return null;
		}

		const anchorIndex = cells.findIndex((cell) => cell?.date === anchorDate);
		if (anchorIndex === -1 || !isCellEligibleToStart(cells[anchorIndex])) {
			return null;
		}

		return buildSelectionSnapshot(
			propertyId.trim(),
			cells,
			anchorIndex,
			anchorIndex,
			anchorIndex,
			false,
		);
	}

	/**
	 * Extends (or shrinks/reverses) an active Night selection toward targetDate
	 * within the same Property row, clamping cleanly at the first occupied-Night
	 * conflict boundary (or non-contiguous date gap).
	 *
	 * @param {ReturnType<typeof startNightSelection>} selection
	 * @param {Array<{ date: string, occupied: boolean, hasCheckout?: boolean, hasCheckin?: boolean }>} cells
	 * @param {string} targetDate
	 */
	function extendNightSelection(selection, cells, targetDate) {
		if (!selection || !Array.isArray(cells) || cells.length === 0) {
			return selection || null;
		}
		if (typeof targetDate !== "string") {
			return selection;
		}

		let anchorIndex = selection.anchorIndex;
		if (
			typeof anchorIndex !== "number" ||
			anchorIndex < 0 ||
			anchorIndex >= cells.length ||
			cells[anchorIndex]?.date !== selection.anchorDate
		) {
			anchorIndex = cells.findIndex(
				(cell) => cell?.date === selection.anchorDate,
			);
		}

		if (anchorIndex === -1 || !isCellEligibleToStart(cells[anchorIndex])) {
			return null;
		}

		const targetIndex = cells.findIndex((cell) => cell?.date === targetDate);
		if (targetIndex === -1) {
			return selection;
		}

		if (targetIndex === anchorIndex) {
			return buildSelectionSnapshot(
				selection.propertyId,
				cells,
				anchorIndex,
				anchorIndex,
				anchorIndex,
				false,
			);
		}

		if (targetIndex > anchorIndex) {
			let lastValidIndex = anchorIndex;
			let clamped = false;
			for (let i = anchorIndex + 1; i <= targetIndex; i++) {
				const cell = cells[i];
				const expectedDate = addDaysIso(cells[i - 1].date, 1);
				if (
					!isCellEligibleToStart(cell) ||
					!expectedDate ||
					cell.date !== expectedDate
				) {
					clamped = true;
					break;
				}
				lastValidIndex = i;
			}

			return buildSelectionSnapshot(
				selection.propertyId,
				cells,
				anchorIndex,
				anchorIndex,
				lastValidIndex,
				clamped,
			);
		}

		// Reverse drag (targetIndex < anchorIndex)
		let firstValidIndex = anchorIndex;
		let clamped = false;
		for (let i = anchorIndex - 1; i >= targetIndex; i--) {
			const cell = cells[i];
			const expectedDate = addDaysIso(cells[i + 1].date, -1);
			if (
				!isCellEligibleToStart(cell) ||
				!expectedDate ||
				cell.date !== expectedDate
			) {
				clamped = true;
				break;
			}
			firstValidIndex = i;
		}

		return buildSelectionSnapshot(
			selection.propertyId,
			cells,
			anchorIndex,
			firstValidIndex,
			anchorIndex,
			clamped,
		);
	}

	/**
	 * Builds the pre-filled HTMX modal URLs for a completed Night-range selection.
	 *
	 * @param {{ propertyId: string, startDate: string, endDate: string } | null | undefined} selection
	 * @returns {{ newReservationUrl: string, newMaintenanceBlockUrl: string } | null}
	 */
	function buildSelectionActionUrls(selection) {
		if (
			!selection ||
			typeof selection.propertyId !== "string" ||
			selection.propertyId.trim() === "" ||
			typeof selection.startDate !== "string" ||
			typeof selection.endDate !== "string" ||
			addDaysIso(selection.startDate, 0) === null ||
			addDaysIso(selection.endDate, 0) === null ||
			selection.endDate <= selection.startDate
		) {
			return null;
		}

		const propertyId = selection.propertyId.trim();
		const resParams = new URLSearchParams({
			property_id: propertyId,
			check_in: selection.startDate,
			check_out: selection.endDate,
		});
		const blockParams = new URLSearchParams({
			property_id: propertyId,
			start_date: selection.startDate,
			end_date: selection.endDate,
		});

		return {
			newReservationUrl: `/reservations/new?${resParams.toString()}`,
			newMaintenanceBlockUrl: `/calendar-blocks/new?${blockParams.toString()}`,
		};
	}

	/**
	 * Computes viewport-clamped fixed coordinates (left, top) for a contextual
	 * action popover anchored to a selected Night-range bounding rect.
	 * Prefers below the anchor, flips above when overflowing bottom, and clamps
	 * strictly inside [margin, viewport - size - margin].
	 *
	 * @param {{ left: number, right: number, top: number, bottom: number }} anchorRect
	 * @param {{ width: number, height: number }} popoverSize
	 * @param {{ width: number, height: number }} viewportSize
	 * @param {number} [margin=12]
	 * @param {number} [gap=8]
	 * @returns {{ left: number, top: number, placement: "bottom" | "top" }}
	 */
	function clampPopoverPosition(
		anchorRect,
		popoverSize,
		viewportSize,
		margin = 12,
		gap = 8,
	) {
		const popWidth = Math.max(0, Number(popoverSize?.width || 0));
		const popHeight = Math.max(0, Number(popoverSize?.height || 0));
		const vpWidth = Math.max(0, Number(viewportSize?.width || 0));
		const vpHeight = Math.max(0, Number(viewportSize?.height || 0));

		const anchorCenterX = (anchorRect.left + anchorRect.right) / 2;
		const maxLeft = Math.max(margin, vpWidth - popWidth - margin);
		const left = Math.max(
			margin,
			Math.min(anchorCenterX - popWidth / 2, maxLeft),
		);

		let placement = "bottom";
		let top = anchorRect.bottom + gap;
		if (top + popHeight > vpHeight - margin) {
			const flippedTop = anchorRect.top - popHeight - gap;
			if (flippedTop >= margin) {
				top = flippedTop;
				placement = "top";
			} else {
				top = Math.max(margin, vpHeight - popHeight - margin);
				placement = flippedTop > margin - popHeight ? "top" : "bottom";
			}
		}

		return {
			left: Math.round(left),
			top: Math.round(top),
			placement,
		};
	}

	const api = {
		addDaysIso,
		isCellEligibleToStart,
		startNightSelection,
		extendNightSelection,
		buildSelectionActionUrls,
		clampPopoverPosition,
	};

	if (typeof globalThis !== "undefined") {
		globalThis.OvfCalendarSelection = api;
	}
	if (typeof module !== "undefined" && module.exports) {
		module.exports = api;
	}
})();
