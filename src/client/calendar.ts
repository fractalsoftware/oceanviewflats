import {
	CALENDAR_INTERACTIVE_THEMES,
	type CalendarInteractiveTheme,
} from "../constants/shared";
import type {
	ClientPageConfig,
	ClientPropertyId,
	SupportedLang,
} from "./types";

export interface CalendarDateParts {
	year: number;
	month: number;
	day: number;
}

export interface CalendarSelectionState {
	checkIn: Date | null;
	checkOut: Date | null;
}

export interface CalendarDayCellDescriptor {
	day: number;
	date: Date;
	dateStr: string;
	isPast: boolean;
	isBlocked: boolean;
	isCheckIn: boolean;
	isCheckOut: boolean;
	isBetween: boolean;
	isTurnoverCheckoutCandidate: boolean;
	isBeyondFirstBlocked: boolean;
	isUnavailableBooked: boolean;
	isNativeDisabled: boolean;
	bgClass: string;
}

const DATE_LOCALE_MAP: Record<SupportedLang, string> = {
	en: "en-US",
	es: "es-ES",
	fr: "fr-FR",
	it: "it-IT",
	de: "de-DE",
	ja: "ja-JP",
};

export function resolveMonthNames(
	pageConfig: ClientPageConfig | null | undefined,
	lang: SupportedLang,
): readonly string[] {
	const configured = pageConfig?.calendar?.monthNames;
	if (Array.isArray(configured) && configured.length === 12) {
		return configured;
	}
	const formatter = new Intl.DateTimeFormat(DATE_LOCALE_MAP[lang] || "en-US", {
		month: "long",
		timeZone: "UTC",
	});
	return Array.from({ length: 12 }, (_, monthIdx) => {
		const raw = formatter.format(new Date(Date.UTC(2026, monthIdx, 15)));
		return raw.charAt(0).toUpperCase() + raw.slice(1);
	});
}

export function resolveCalendarTheme(
	propertyId: ClientPropertyId,
	pageConfig?: ClientPageConfig | null,
): CalendarInteractiveTheme {
	return (
		pageConfig?.booking?.theme ||
		CALENDAR_INTERACTIVE_THEMES[propertyId] ||
		CALENDAR_INTERACTIVE_THEMES["1707"]
	);
}

export function parseCalendarDateParts(
	input: unknown,
): CalendarDateParts | null {
	if (input instanceof Date) {
		if (Number.isNaN(input.getTime())) {
			return null;
		}
		return {
			year: input.getFullYear(),
			month: input.getMonth() + 1,
			day: input.getDate(),
		};
	}
	if (typeof input !== "string") {
		return null;
	}
	const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(input.trim());
	if (!match) {
		return null;
	}
	const year = Number.parseInt(match[1], 10);
	const month = Number.parseInt(match[2], 10);
	const day = Number.parseInt(match[3], 10);
	const utcCheck = new Date(Date.UTC(year, month - 1, day));
	if (
		utcCheck.getUTCFullYear() !== year ||
		utcCheck.getUTCMonth() + 1 !== month ||
		utcCheck.getUTCDate() !== day
	) {
		return null;
	}
	return { year, month, day };
}

export function formatDateIso(date: Date): string {
	const y = date.getFullYear();
	const m = String(date.getMonth() + 1).padStart(2, "0");
	const day = String(date.getDate()).padStart(2, "0");
	return `${y}-${m}-${day}`;
}

export function addCalendarDaysIso(
	isoDateInput: unknown,
	deltaDays: number,
): string | null {
	const parts = parseCalendarDateParts(isoDateInput);
	if (!parts || !Number.isFinite(deltaDays)) {
		return null;
	}
	const shifted = new Date(
		Date.UTC(parts.year, parts.month - 1, parts.day + Math.trunc(deltaDays)),
	);
	const y = shifted.getUTCFullYear();
	const m = String(shifted.getUTCMonth() + 1).padStart(2, "0");
	const d = String(shifted.getUTCDate()).padStart(2, "0");
	return `${y}-${m}-${d}`;
}

export function formatYearMonth(input: unknown): string | null {
	const parts = parseCalendarDateParts(input);
	if (!parts) {
		return null;
	}
	return `${parts.year}-${String(parts.month).padStart(2, "0")}`;
}

export function diffCalendarDays(
	startInput: unknown,
	endInput: unknown,
): number | null {
	const startParts = parseCalendarDateParts(startInput);
	const endParts = parseCalendarDateParts(endInput);
	if (!startParts || !endParts) {
		return null;
	}
	const startUtc = Date.UTC(
		startParts.year,
		startParts.month - 1,
		startParts.day,
	);
	const endUtc = Date.UTC(endParts.year, endParts.month - 1, endParts.day);
	return Math.round((endUtc - startUtc) / 86400000);
}

export function formatLocalizedShortDate(
	date: Date | null,
	lang: SupportedLang,
	emptyLabel: string,
): string {
	if (!date) {
		return emptyLabel;
	}
	return date.toLocaleDateString(DATE_LOCALE_MAP[lang] || "en-US", {
		month: "short",
		day: "numeric",
		year: "numeric",
	});
}

export function hasBlockedRangeOverlap(
	checkIn: Date,
	candidateCheckOut: Date,
	blockedDates: readonly string[],
): boolean {
	const cursor = new Date(checkIn);
	cursor.setDate(cursor.getDate() + 1);
	while (cursor < candidateCheckOut) {
		if (blockedDates.includes(formatDateIso(cursor))) {
			return true;
		}
		cursor.setDate(cursor.getDate() + 1);
	}
	return false;
}

export function selectCalendarDateRange(
	state: CalendarSelectionState,
	clickedDate: Date,
	blockedDates: readonly string[],
): CalendarSelectionState {
	const { checkIn, checkOut } = state;
	if (!checkIn || (checkIn && checkOut)) {
		return { checkIn: clickedDate, checkOut: null };
	}
	if (clickedDate > checkIn) {
		if (hasBlockedRangeOverlap(checkIn, clickedDate, blockedDates)) {
			return { checkIn: clickedDate, checkOut: null };
		}
		return { checkIn, checkOut: clickedDate };
	}
	return { checkIn: clickedDate, checkOut: null };
}

export function computeCalendarMonthCells(
	year: number,
	month: number,
	options: {
		today: Date;
		checkIn: Date | null;
		checkOut: Date | null;
		blockedDates: readonly string[];
		propertyId?: ClientPropertyId;
		theme?: CalendarInteractiveTheme;
	},
): {
	firstDayOffset: number;
	days: CalendarDayCellDescriptor[];
} {
	const {
		today,
		checkIn,
		checkOut,
		blockedDates,
		propertyId = "1707",
		theme = CALENDAR_INTERACTIVE_THEMES[propertyId],
	} = options;
	const normalizedToday = new Date(today);
	normalizedToday.setHours(0, 0, 0, 0);

	const firstDayOffset = new Date(year, month, 1).getDay();
	const daysInMonth = new Date(year, month + 1, 0).getDate();

	const isCheckoutSelectionMode = Boolean(checkIn && !checkOut);
	const checkInDateStr = checkIn ? formatDateIso(checkIn) : null;
	const firstBlockedAfterCheckIn =
		isCheckoutSelectionMode && checkInDateStr
			? blockedDates.toSorted().find((dStr) => dStr > checkInDateStr) || null
			: null;

	const defaultAvailableClass = `bg-white ${theme.calendarDayHoverBg} ${theme.calendarDayText}`;
	const days: CalendarDayCellDescriptor[] = [];

	for (let day = 1; day <= daysInMonth; day++) {
		const thisDate = new Date(year, month, day);
		const dateStr = formatDateIso(thisDate);

		const isPast = thisDate < normalizedToday;
		const isBlocked = blockedDates.includes(dateStr);
		const isCheckIn = Boolean(
			checkIn && thisDate.getTime() === checkIn.getTime(),
		);
		const isCheckOut = Boolean(
			checkOut && thisDate.getTime() === checkOut.getTime(),
		);
		const isBetween = Boolean(
			checkIn && checkOut && thisDate > checkIn && thisDate < checkOut,
		);
		const isTurnoverCheckoutCandidate = Boolean(
			isCheckoutSelectionMode &&
				firstBlockedAfterCheckIn &&
				dateStr === firstBlockedAfterCheckIn,
		);
		const isBeyondFirstBlocked = Boolean(
			isCheckoutSelectionMode &&
				firstBlockedAfterCheckIn &&
				dateStr > firstBlockedAfterCheckIn,
		);
		const isUnavailableBooked = Boolean(
			!isPast && isBlocked && !isTurnoverCheckoutCandidate && !isCheckOut,
		);
		const isNativeDisabled = Boolean(
			isPast ||
				(isBeyondFirstBlocked && !isBlocked) ||
				(isBlocked && isCheckOut),
		);

		let bgClass = defaultAvailableClass;
		if (isPast) {
			bgClass = "bg-transparent text-slate-300 cursor-not-allowed";
		} else if (isCheckIn || isCheckOut) {
			bgClass = `${theme.calendarDaySelected} font-medium`;
		} else if (isTurnoverCheckoutCandidate) {
			bgClass = defaultAvailableClass;
		} else if (isBlocked) {
			bgClass =
				"bg-slate-50 text-slate-300 cursor-not-allowed line-through relative after:content-[''] after:absolute after:w-full after:h-[1px] after:bg-slate-300 after:rotate-[-45deg]";
		} else if (isBeyondFirstBlocked) {
			bgClass = "bg-transparent text-slate-300 cursor-not-allowed";
		} else if (isBetween) {
			bgClass = `${theme.calendarDayInRange} font-medium`;
		}

		days.push({
			day,
			date: thisDate,
			dateStr,
			isPast,
			isBlocked,
			isCheckIn,
			isCheckOut,
			isBetween,
			isTurnoverCheckoutCandidate,
			isBeyondFirstBlocked,
			isUnavailableBooked,
			isNativeDisabled,
			bgClass,
		});
	}

	return { firstDayOffset, days };
}
