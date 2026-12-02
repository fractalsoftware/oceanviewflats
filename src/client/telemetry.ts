import { diffCalendarDays, formatYearMonth } from "./calendar";
import { readPageConfig } from "./runtime";
import type {
	AnalyticsFacade,
	AnalyticsPropertyScope,
	ClientPageConfig,
} from "./types";

export const ANALYTICS_MACHINE_CODE_RE = /^[a-z0-9][a-z0-9_-]{1,63}$/i;

export function getAnalyticsFacade(): AnalyticsFacade | null {
	return typeof window !== "undefined" &&
		window.ovfAnalytics &&
		typeof window.ovfAnalytics === "object"
		? window.ovfAnalytics
		: null;
}

export function trackAnalyticsEvent(
	category: string,
	action: string,
	name?: string,
	value?: number,
	options: { allowPaqFallback?: boolean } = { allowPaqFallback: true },
): boolean {
	const analytics = getAnalyticsFacade();
	if (analytics && typeof analytics.trackEvent === "function") {
		return analytics.trackEvent(category, action, name, value);
	}
	if (
		options.allowPaqFallback === false ||
		typeof window === "undefined" ||
		!window._paq ||
		typeof window._paq.push !== "function" ||
		typeof category !== "string" ||
		!category ||
		typeof action !== "string" ||
		!action
	) {
		return false;
	}
	const cmd: unknown[] = ["trackEvent", category, action];
	const hasNumericValue = typeof value === "number" && Number.isFinite(value);
	const hasName =
		name !== undefined && name !== null && String(name).length > 0;
	if (hasNumericValue) {
		cmd.push(hasName ? String(name) : "");
		cmd.push(value);
	} else if (hasName) {
		cmd.push(String(name));
	}
	window._paq.push(cmd);
	return true;
}

export function trackAnalyticsGoal(
	goalKeyOrId: string | number,
	customRevenue?: number,
): boolean {
	const analytics = getAnalyticsFacade();
	if (analytics && typeof analytics.trackGoal === "function") {
		return analytics.trackGoal(goalKeyOrId, customRevenue);
	}
	return false;
}

export function advanceAnalyticsFunnelStage(stage: string): boolean {
	const analytics = getAnalyticsFacade();
	if (analytics && typeof analytics.advanceFunnelStage === "function") {
		return analytics.advanceFunnelStage(stage);
	}
	return false;
}

export function resolvePagePropertyId<
	T extends AnalyticsPropertyScope = "1707",
>(
	pageConfig?: ClientPageConfig | null,
	defaultPropertyId: T = "1707" as T,
): "1707" | "1606" | T {
	const analytics = getAnalyticsFacade();
	if (analytics && typeof analytics.getContext === "function") {
		const ctxProperty = analytics.getContext().propertyId;
		if (ctxProperty === "1707" || ctxProperty === "1606") {
			return ctxProperty;
		}
	}
	const cfg =
		pageConfig && typeof pageConfig === "object"
			? pageConfig
			: readPageConfig();
	const bookingProp = cfg.booking?.propertyId;
	if (bookingProp === "1707" || bookingProp === "1606") {
		return bookingProp;
	}
	const cfgProperty = cfg.analytics?.propertyId;
	if (cfgProperty === "1707" || cfgProperty === "1606") {
		return cfgProperty;
	}
	const pathname =
		typeof window !== "undefined" ? window.location?.pathname || "" : "";
	if (pathname.includes("1606")) return "1606";
	if (pathname.includes("1707")) return "1707";
	return defaultPropertyId;
}

export function normalizePropertyScope(
	rawValue: unknown,
): AnalyticsPropertyScope {
	const text = String(rawValue || "");
	if (text.includes("1707")) return "1707";
	if (text.includes("1606")) return "1606";
	return "portfolio";
}

export function sanitizeAnalyticsSlug(raw: unknown, fallback: string): string {
	if (typeof raw !== "string") return fallback;
	const slug = raw
		.trim()
		.toLowerCase()
		.replace(/[^a-z0-9]+/g, "_")
		.replace(/^_+|_+$/g, "")
		.slice(0, 64);
	return slug || fallback;
}

export function getLeadTimeBucket(
	checkInInput: unknown,
	referenceInput?: unknown,
): "0-7d" | "8-30d" | "31-90d" | "90d+" | null {
	const diff = diffCalendarDays(referenceInput || new Date(), checkInInput);
	if (diff === null) {
		return null;
	}
	const leadDays = Math.max(0, diff);
	if (leadDays <= 7) return "0-7d";
	if (leadDays <= 30) return "8-30d";
	if (leadDays <= 90) return "31-90d";
	return "90d+";
}

export function getStayLengthBucket(
	nights: unknown,
): "1n" | "2-3n" | "4-6n" | "7-13n" | "14n+" | null {
	if (typeof nights !== "number" || !Number.isFinite(nights) || nights < 1) {
		return null;
	}
	const roundedNights = Math.round(nights);
	if (roundedNights <= 1) return "1n";
	if (roundedNights <= 3) return "2-3n";
	if (roundedNights <= 6) return "4-6n";
	if (roundedNights <= 13) return "7-13n";
	return "14n+";
}

export function buildInquiryDemandSignal(
	checkInInput: unknown,
	checkOutInput: unknown,
	referenceInput?: unknown,
): string | null {
	const checkInMonth = formatYearMonth(checkInInput);
	const leadTimeBucket = getLeadTimeBucket(checkInInput, referenceInput);
	const nights = diffCalendarDays(checkInInput, checkOutInput);
	const stayLengthBucket = getStayLengthBucket(nights);
	if (!checkInMonth || !leadTimeBucket || !stayLengthBucket) {
		return null;
	}
	return `${checkInMonth}:${leadTimeBucket}:${stayLengthBucket}`;
}

export type LocalizedErrorReason =
	| "captcha_error"
	| "privacy_consent"
	| "date_conflict"
	| "min_stay_error"
	| "rate_limited"
	| "already_completed"
	| "concluded"
	| "not_found";

const CAPTCHA_ERROR_RE =
	/captcha|security check|verification challenge|security verification|security question|comprobación de seguridad|desafío de verificación|verificación de seguridad|pregunta de verificación|vérification de sécurité|défi de vérification|question de sécurité|sotto-verifica|sfida di verifica|verifica di sicurezza|domanda di verifica|sicherheitsprüfung|sicherheitsfrage|セキュリティ|認証要請|認証問題/;

const PRIVACY_CONSENT_RE =
	/privac|consent|personal data|datos personales|données personnelles|dati personali|personenbezogener|datenschutz|autorizaci[óo]n|autorisation|autorizzazione|個人情報/;

const DATE_CONFLICT_RE =
	/overlap|airbnb|already locked|maintenance|conflict|coinciden|ya están reservadas|chevauchent|déjà bloquées|coincidono|già bloccate|überschneiden|blockiert|重複|既に直接予約/;

const MIN_STAY_RE =
	/minimum stay|estadía mínima|séjour minimum|soggiorno minimo|mindestaufenthalt|最低宿泊日数/;

const RATE_LIMITED_RE =
	/too many|rate limit|demasiadas|trop de|troppe|zu viele|多すぎ/;

const ALREADY_COMPLETED_RE =
	/already.*complet|ya.*complet|déjà.*complét|già.*complet|bereits.*abgeschlossen|既に.*完了/;

const CONCLUDED_RE = /conclud|finaliz|termin[ée]|conclus|abgeschlossen|終了/;

const NOT_FOUND_RE =
	/not found|no confirmed reservation|no.*reservation.*match|no se encontr|introuvable|non trovat|nicht gefunden|見つかりません/;

export function classifyLocalizedErrorReason(
	rawText: unknown,
	options: { includeFulfillmentStates?: boolean } = {},
): LocalizedErrorReason | null {
	if (typeof rawText !== "string" || !rawText.trim()) {
		return null;
	}
	const text = rawText.toLowerCase();
	if (CAPTCHA_ERROR_RE.test(text)) {
		return "captcha_error";
	}
	if (PRIVACY_CONSENT_RE.test(text)) {
		return "privacy_consent";
	}
	if (options.includeFulfillmentStates) {
		if (ALREADY_COMPLETED_RE.test(text)) {
			return "already_completed";
		}
		if (CONCLUDED_RE.test(text)) {
			return "concluded";
		}
		if (NOT_FOUND_RE.test(text)) {
			return "not_found";
		}
	}
	if (DATE_CONFLICT_RE.test(text)) {
		return "date_conflict";
	}
	if (MIN_STAY_RE.test(text)) {
		return "min_stay_error";
	}
	if (RATE_LIMITED_RE.test(text)) {
		return "rate_limited";
	}
	return null;
}

export function normalizeKnownServerCode(rawCode: unknown): string | null {
	if (typeof rawCode !== "string") return null;
	const trimmed = rawCode.trim();
	if (!ANALYTICS_MACHINE_CODE_RE.test(trimmed)) return null;
	const slug = sanitizeAnalyticsSlug(trimmed, "");
	if (!slug) return null;
	if (slug.includes("captcha")) return "captcha_error";
	if (slug.includes("privacy") || slug.includes("consent")) {
		return "privacy_consent";
	}
	if (
		slug.includes("conflict") ||
		slug.includes("overlap") ||
		slug === "dates_unavailable"
	) {
		return "date_conflict";
	}
	if (slug.includes("rate_limit") || slug === "too_many_requests") {
		return "rate_limited";
	}
	if (slug.includes("min_stay") || slug.includes("minimum_stay")) {
		return "min_stay_error";
	}
	return slug;
}

export function classifyContactErrorCode(
	response: { status?: number } | null | undefined,
	result: Record<string, unknown> | null | undefined,
): string {
	const rawCode = result ? result.error_code || result.code : undefined;
	const explicitCode = typeof rawCode === "string" ? rawCode.toLowerCase() : "";
	if (explicitCode) {
		if (explicitCode.includes("rate")) return "rate_limited";
		if (explicitCode.includes("privacy") || explicitCode.includes("consent")) {
			return "privacy_consent";
		}
		if (explicitCode.includes("captcha")) return "captcha_error";
		if (explicitCode.includes("date")) return "invalid_date_range";
		if (explicitCode.includes("valid")) return "validation_error";
		if (explicitCode.includes("server")) return "server_error";
	}

	const status =
		response && typeof response.status === "number" ? response.status : 0;
	if (status === 429) {
		return "rate_limited";
	}
	if (status >= 500) {
		return "server_error";
	}

	const rawMsg = result ? result.error || result.message : undefined;
	const localized = classifyLocalizedErrorReason(rawMsg);
	if (localized === "privacy_consent" || localized === "captcha_error") {
		return localized;
	}

	if (status === 200) {
		return result ? "validation_error" : "server_error";
	}
	if (status >= 400 && status < 500) {
		return "validation_error";
	}
	return "server_error";
}

export function classifyHoldFailureCode(
	response: { status?: number } | null | undefined,
	result: Record<string, unknown> | null | undefined,
): string {
	const structuredCode = result
		? normalizeKnownServerCode(result.error_code || result.code || "")
		: null;
	if (structuredCode) return structuredCode;

	const status =
		response && typeof response.status === "number" ? response.status : 0;
	if (status === 409) return "date_conflict";
	if (status === 429) return "rate_limited";
	if (status === 422) return "min_stay_error";
	if (status >= 500) return "server_error";

	const localizedClass = classifyLocalizedErrorReason(
		result ? result.error || result.message || "" : "",
	);
	if (localizedClass) return localizedClass;

	return "validation_error";
}

export function classifyPaymentFailureCode(
	response: { status?: number } | null | undefined,
	result: Record<string, unknown> | null | undefined,
): string {
	if (result && typeof result === "object") {
		if (
			typeof result.status_detail === "string" &&
			ANALYTICS_MACHINE_CODE_RE.test(result.status_detail.trim())
		) {
			return sanitizeAnalyticsSlug(result.status_detail, "payment_declined");
		}
		const structuredCode = normalizeKnownServerCode(
			result.error_code || result.code || "",
		);
		if (structuredCode) return structuredCode;
		if (result.status === "rejected") {
			return "payment_declined";
		}
	}

	const status =
		response && typeof response.status === "number" ? response.status : 0;
	if (status === 409) return "date_conflict";
	if (status === 429) return "rate_limited";
	if (status === 422) return "min_stay_error";
	if (status >= 500) return "server_error";

	const localizedClass = classifyLocalizedErrorReason(
		result ? result.error || result.message || "" : "",
	);
	if (localizedClass) return localizedClass;

	return "payment_declined";
}

export function classifyBrickErrorCode(error: unknown): string {
	if (error && typeof error === "object") {
		const record = error as Record<string, unknown>;
		const candidate =
			typeof record.cause === "string"
				? record.cause.trim()
				: typeof record.code === "string"
					? record.code.trim()
					: "";
		if (candidate && ANALYTICS_MACHINE_CODE_RE.test(candidate)) {
			return sanitizeAnalyticsSlug(candidate, "brick_init_error");
		}
	}
	return "brick_init_error";
}

export function normalizePaymentMethod(
	selectedPaymentMethod: unknown,
	formData?: Record<string, unknown> | null,
): string {
	const rawSelected =
		typeof selectedPaymentMethod === "string"
			? selectedPaymentMethod.trim().toLowerCase()
			: "";
	const rawFormMethod =
		formData && typeof formData.payment_method_id === "string"
			? formData.payment_method_id.trim().toLowerCase()
			: "";

	if (rawSelected === "pse" || rawFormMethod === "pse") return "pse";
	if (rawSelected === "efecty" || rawFormMethod === "efecty") return "efecty";
	if (rawSelected === "credit_card") return "credit_card";
	if (rawSelected === "debit_card") return "debit_card";
	if (rawSelected === "bank_transfer") {
		return rawFormMethod && ANALYTICS_MACHINE_CODE_RE.test(rawFormMethod)
			? sanitizeAnalyticsSlug(rawFormMethod, "bank_transfer")
			: "bank_transfer";
	}
	if (rawSelected === "ticket") {
		return rawFormMethod && ANALYTICS_MACHINE_CODE_RE.test(rawFormMethod)
			? sanitizeAnalyticsSlug(rawFormMethod, "ticket")
			: "ticket";
	}

	const candidate = rawSelected || rawFormMethod;
	if (candidate && ANALYTICS_MACHINE_CODE_RE.test(candidate)) {
		return sanitizeAnalyticsSlug(candidate, "unknown");
	}
	return "unknown";
}

export function classifyRegistrySubmissionFailure(
	statusCode: number,
	result: Record<string, unknown> | null | undefined,
): string {
	const explicitRaw =
		result && typeof result === "object"
			? result.error_code || result.status || ""
			: "";
	const explicit = String(explicitRaw).trim().toLowerCase();
	if (
		explicit === "captcha_error" ||
		explicit === "invalid_captcha" ||
		explicit === "captcha"
	) {
		return "captcha_error";
	}
	if (explicit === "already_completed") return "already_completed";
	if (explicit === "concluded") return "concluded";
	if (explicit === "not_found" || explicit === "unauthorized") {
		return "not_found";
	}
	if (explicit === "rate_limited" || explicit === "too_many_requests") {
		return "rate_limited";
	}
	if (explicit === "validation_error") return "validation_error";
	if (
		explicit === "server_error" ||
		explicit === "error" ||
		explicit === "service_unavailable"
	) {
		return "server_error";
	}

	if (statusCode === 429) return "rate_limited";
	if (statusCode === 404) return "not_found";
	if (statusCode >= 500) return "server_error";

	const errorParts: string[] = [];
	if (result && typeof result.error === "string") {
		errorParts.push(result.error);
	}
	if (result && typeof result.message === "string") {
		errorParts.push(result.message);
	}
	if (result && Array.isArray(result.errors)) {
		for (const entry of result.errors) {
			if (typeof entry === "string") {
				errorParts.push(entry);
			}
		}
	}
	const combined = errorParts.join(" ");
	const classified = classifyLocalizedErrorReason(combined, {
		includeFulfillmentStates: true,
	});
	if (
		classified === "captcha_error" ||
		classified === "already_completed" ||
		classified === "concluded" ||
		classified === "not_found" ||
		classified === "rate_limited"
	) {
		return classified;
	}
	if (statusCode === 400 || statusCode === 422) {
		return "validation_error";
	}
	return "server_error";
}
