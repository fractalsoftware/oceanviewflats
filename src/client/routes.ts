import { isSupportedLang } from "./runtime";
import type { ClientPageConfig, SupportedLang } from "./types";

export function resolveLocalizedSubpage(
	slug: "booking-success" | "booking-pending" | "guide" | "registry",
	lang: unknown,
): string {
	const safeLang: SupportedLang = isSupportedLang(lang) ? lang : "en";
	return safeLang === "en" ? `${slug}/` : `${slug}/${safeLang}.html`;
}

export function resolveBookingRedirectPrefix(
	pageConfig?: ClientPageConfig | null,
): string {
	return pageConfig?.assetPrefix === "./" || pageConfig?.assetPrefix === "/"
		? pageConfig.assetPrefix
		: "../";
}

export function resolveBookingResultUrl(
	kind: "bookingSuccess" | "bookingPending",
	pageConfig: ClientPageConfig | null | undefined,
	lang: unknown,
	queryParams: Record<string, string>,
): string {
	const safeLang: SupportedLang = isSupportedLang(lang)
		? lang
		: isSupportedLang(pageConfig?.lang)
			? pageConfig.lang
			: "en";
	const configuredRoute =
		pageConfig?.lang === safeLang ? pageConfig?.routes?.[kind] : undefined;
	const slug =
		kind === "bookingSuccess" ? "booking-success" : "booking-pending";
	const relativePage =
		typeof configuredRoute === "string" && configuredRoute
			? configuredRoute
			: resolveLocalizedSubpage(slug, safeLang);
	const prefix = resolveBookingRedirectPrefix(pageConfig);
	const search = new URLSearchParams(queryParams).toString();
	return `${prefix}${relativePage}${search ? `?${search}` : ""}`;
}

export function resolveGuideUrl(
	rawConfig: ClientPageConfig | null | undefined,
	lang: unknown,
	reservationUid?: string,
): string {
	const pageConfig = rawConfig || {};
	const safeLang: SupportedLang = isSupportedLang(lang)
		? lang
		: isSupportedLang(pageConfig.lang)
			? pageConfig.lang
			: "en";
	const configuredRoute =
		pageConfig.lang === safeLang ? pageConfig.routes?.guide : undefined;
	const relativeGuide =
		typeof configuredRoute === "string" && configuredRoute
			? configuredRoute
			: resolveLocalizedSubpage("guide", safeLang);
	const cfgApiBase =
		typeof pageConfig.apiBase === "string" ? pageConfig.apiBase : "";
	const assetPrefix =
		pageConfig.assetPrefix ||
		(cfgApiBase ? cfgApiBase.replace(/api\/?$/, "") : "");
	const query = reservationUid
		? `?code=${encodeURIComponent(reservationUid)}`
		: "";
	return `${assetPrefix}${relativeGuide}${query}`;
}

export function resolveRegistryUrl(
	rawConfig: ClientPageConfig | null | undefined,
	lang: unknown,
	options: {
		property?: string;
		reservationUid?: string;
		checkIn?: string;
		checkOut?: string;
	},
): string {
	const pageConfig = rawConfig || {};
	const safeLang: SupportedLang = isSupportedLang(lang)
		? lang
		: isSupportedLang(pageConfig.lang)
			? pageConfig.lang
			: "en";
	const configuredRoute =
		pageConfig.lang === safeLang ? pageConfig.routes?.registry : undefined;
	const relativeRegistry =
		typeof configuredRoute === "string" && configuredRoute
			? configuredRoute
			: resolveLocalizedSubpage("registry", safeLang);
	const assetPrefix =
		typeof pageConfig.assetPrefix === "string" && pageConfig.assetPrefix
			? pageConfig.assetPrefix
			: "../";
	const regParams = new URLSearchParams();
	if (options.property) {
		regParams.set("property", options.property);
	}
	if (options.reservationUid) {
		regParams.set("code", options.reservationUid);
	}
	if (options.checkIn) {
		regParams.set("check_in", options.checkIn);
	}
	if (options.checkOut) {
		regParams.set("check_out", options.checkOut);
	}
	const query = regParams.toString();
	return `${assetPrefix}${relativeRegistry}${query ? `?${query}` : ""}`;
}
