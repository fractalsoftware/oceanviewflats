import type { Lang } from "../types";

export type PropertyId = "1707" | "1606";

export const LANGUAGES: readonly Lang[] = ["en", "es", "fr", "it", "de", "ja"];

export const AIRBNB_URLS: Readonly<Record<PropertyId, string>> = {
	"1707": "https://www.airbnb.com/rooms/1500108514798091235",
	"1606": "https://www.airbnb.com/rooms/1584825560087571592",
};

export const PRIVACY_POLICY_VERSION = "2026-11";

export const DEFAULT_PROPERTY_RATES_COP: Readonly<Record<PropertyId, number>> =
	{
		"1707": 450000,
		"1606": 350000,
	};

export const DEFAULT_MIN_STAY = 2;

export const PROPERTY_CLEANING_FEES_COP: Readonly<Record<PropertyId, number>> =
	{
		"1707": 100000,
		"1606": 80000,
	};

export interface CalendarInteractiveTheme {
	readonly bookingInputValSelected: string;
	readonly bookingInputValPlaceholder: string;
	readonly calendarDayText: string;
	readonly calendarDayHoverBg: string;
	readonly calendarDaySelected: string;
	readonly calendarDayInRange: string;
}

export const CALENDAR_INTERACTIVE_THEMES: Readonly<
	Record<PropertyId, CalendarInteractiveTheme>
> = {
	"1707": {
		bookingInputValSelected: "text-slate-900",
		bookingInputValPlaceholder: "text-slate-300",
		calendarDayText: "text-slate-700",
		calendarDayHoverBg: "hover:bg-slate-100",
		calendarDaySelected: "bg-[#FF5A5F] text-white",
		calendarDayInRange: "bg-[#FF5A5F]/10 text-[#FF5A5F]",
	},
	"1606": {
		bookingInputValSelected: "text-stone-900",
		bookingInputValPlaceholder: "text-stone-300",
		calendarDayText: "text-stone-700",
		calendarDayHoverBg: "hover:bg-stone-100",
		calendarDaySelected: "bg-rose-600 text-white",
		calendarDayInRange: "bg-rose-600/10 text-rose-600",
	},
};
