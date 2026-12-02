import {
	DEFAULT_MIN_STAY,
	DEFAULT_PROPERTY_RATES_COP,
	PROPERTY_CLEANING_FEES_COP,
} from "../constants/shared";
import { formatDateIso } from "./calendar";
import type {
	ClientBookingConfig,
	ClientPropertyId,
	SupportedLang,
} from "./types";

export interface SeasonalRateTierLike {
	property_id?: string;
	start_date: string;
	end_date: string;
	nightly_rate_cop: number | string;
	minimum_stay?: number | string;
	min_stay?: number | string;
}

export interface StayQuoteDetails {
	nights: number;
	accommodationTotal: number;
	cleaningFee: number;
	totalCOP: number;
	minimumStayRequired: number;
	isValid: boolean;
	violationReason: string | null;
	source: "authoritative" | "fallback";
}

export function extractSeasonalTiers(payload: unknown): SeasonalRateTierLike[] {
	if (Array.isArray(payload)) {
		return payload as SeasonalRateTierLike[];
	}
	if (payload && typeof payload === "object") {
		const record = payload as Record<string, unknown>;
		if (Array.isArray(record.tiers)) {
			return record.tiers as SeasonalRateTierLike[];
		}
		if (
			record.data &&
			typeof record.data === "object" &&
			Array.isArray((record.data as Record<string, unknown>).tiers)
		) {
			return (record.data as Record<string, unknown>)
				.tiers as SeasonalRateTierLike[];
		}
	}
	return [];
}

export function calculateFallbackStayQuote(
	start: Date,
	end: Date,
	options: {
		propertyId: ClientPropertyId;
		pricesData: readonly SeasonalRateTierLike[];
		bookingConfig?: ClientBookingConfig | null;
	},
): StayQuoteDetails {
	const { propertyId, pricesData, bookingConfig } = options;
	const defaultNightlyRate =
		typeof bookingConfig?.defaultNightlyRateCop === "number" &&
		Number.isFinite(bookingConfig.defaultNightlyRateCop) &&
		bookingConfig.defaultNightlyRateCop > 0
			? bookingConfig.defaultNightlyRateCop
			: DEFAULT_PROPERTY_RATES_COP[propertyId];
	const cleaningFee =
		typeof bookingConfig?.cleaningFeeCop === "number" &&
		Number.isFinite(bookingConfig.cleaningFeeCop) &&
		bookingConfig.cleaningFeeCop >= 0
			? bookingConfig.cleaningFeeCop
			: PROPERTY_CLEANING_FEES_COP[propertyId];
	const baseMinStay =
		typeof bookingConfig?.defaultMinStay === "number" &&
		Number.isFinite(bookingConfig.defaultMinStay) &&
		bookingConfig.defaultMinStay >= 1
			? Math.round(bookingConfig.defaultMinStay)
			: DEFAULT_MIN_STAY;

	const current = new Date(start);
	const endLimit = new Date(end);
	let nights = 0;
	let accommodationTotal = 0;
	let maxMinStay = baseMinStay;

	while (current < endLimit) {
		nights++;
		const dateStr = formatDateIso(current);
		const tier = pricesData.find(
			(p) =>
				p.property_id === propertyId &&
				dateStr >= p.start_date &&
				dateStr <= p.end_date,
		);
		const rate = tier
			? Number.parseFloat(String(tier.nightly_rate_cop))
			: defaultNightlyRate;
		const tierMinStay = tier
			? Number.parseInt(
					String(tier.minimum_stay ?? tier.min_stay ?? baseMinStay),
					10,
				)
			: baseMinStay;
		if (!Number.isNaN(tierMinStay) && tierMinStay > maxMinStay) {
			maxMinStay = tierMinStay;
		}
		accommodationTotal += Number.isFinite(rate) ? rate : defaultNightlyRate;
		current.setDate(current.getDate() + 1);
	}

	const totalCOP = accommodationTotal + cleaningFee;
	const isValid = nights >= maxMinStay;

	return {
		nights,
		accommodationTotal,
		cleaningFee,
		totalCOP,
		minimumStayRequired: maxMinStay,
		isValid,
		violationReason: isValid ? null : "min_stay",
		source: "fallback",
	};
}

export function normalizeAuthoritativeQuotePayload(
	result: unknown,
): StayQuoteDetails | null {
	if (!result || typeof result !== "object") {
		return null;
	}
	const root = result as Record<string, unknown>;
	const data =
		root.success && root.data && typeof root.data === "object"
			? (root.data as Record<string, unknown>)
			: typeof root.total_cop === "number"
				? root
				: null;

	if (!data || typeof data.total_cop !== "number") {
		return null;
	}

	return {
		nights: Number(data.nights_count ?? data.nightsCount ?? 0),
		accommodationTotal: Number(
			data.accommodation_total_cop ?? data.accommodationTotalCop ?? 0,
		),
		cleaningFee: Number(data.cleaning_fee_cop ?? data.cleaningFeeCop ?? 0),
		totalCOP: Number(data.total_cop ?? data.totalCop ?? 0),
		minimumStayRequired: Number(
			data.minimum_stay_required ??
				data.minimumStayRequired ??
				DEFAULT_MIN_STAY,
		),
		isValid:
			data.is_valid !== undefined
				? Boolean(data.is_valid)
				: data.isValid !== undefined
					? Boolean(data.isValid)
					: true,
		violationReason:
			typeof data.violation_reason === "string"
				? data.violation_reason
				: typeof data.violationReason === "string"
					? data.violationReason
					: null,
		source: "authoritative",
	};
}

export function formatRateNumberForLocale(
	amount: number | string,
	langCode: string,
): string {
	const num = Math.round(Number(amount) || 0);
	const digits = String(num);
	let sep = ",";
	if (langCode === "es" || langCode === "it" || langCode === "de") {
		sep = ".";
	} else if (langCode === "fr") {
		sep = " ";
	}
	return digits.replace(/\B(?=(\d{3})+(?!\d))/g, sep);
}

const LANG_TO_CURRENCY: Record<SupportedLang, "USD" | "EUR" | "JPY"> = {
	en: "USD",
	es: "USD",
	fr: "EUR",
	de: "EUR",
	it: "EUR",
	ja: "JPY",
};

export function formatConvertedReferenceCurrency(
	totalCOP: number,
	lang: SupportedLang,
	exchangeRates: Record<string, number> | null | undefined,
): string | null {
	if (!exchangeRates || typeof exchangeRates !== "object") {
		return null;
	}
	const targetCurrency = LANG_TO_CURRENCY[lang] || "USD";
	const rate = exchangeRates[targetCurrency];
	if (typeof rate !== "number" || !Number.isFinite(rate) || rate <= 0) {
		return null;
	}
	const converted = totalCOP * rate;
	let formatted = "";
	if (targetCurrency === "JPY") {
		formatted = new Intl.NumberFormat("ja-JP", {
			style: "currency",
			currency: "JPY",
		}).format(converted);
	} else if (targetCurrency === "EUR") {
		formatted = new Intl.NumberFormat("fr-FR", {
			style: "currency",
			currency: "EUR",
		}).format(converted);
	} else {
		formatted = new Intl.NumberFormat("en-US", {
			style: "currency",
			currency: "USD",
		}).format(converted);
	}
	return `${formatted} ${targetCurrency}`;
}

export function resolveAuthoritativeTotalCop(
	explicitAmount?: number,
	lastQuoteDetails?: StayQuoteDetails | null,
	hiddenInputValue?: string | null,
): number | undefined {
	if (
		typeof explicitAmount === "number" &&
		Number.isFinite(explicitAmount) &&
		explicitAmount >= 0
	) {
		return Math.round(explicitAmount);
	}
	if (
		lastQuoteDetails &&
		typeof lastQuoteDetails.totalCOP === "number" &&
		Number.isFinite(lastQuoteDetails.totalCOP) &&
		lastQuoteDetails.totalCOP >= 0
	) {
		return Math.round(lastQuoteDetails.totalCOP);
	}
	if (hiddenInputValue) {
		const parsed = Number.parseFloat(hiddenInputValue);
		if (Number.isFinite(parsed) && parsed >= 0) {
			return Math.round(parsed);
		}
	}
	return undefined;
}
