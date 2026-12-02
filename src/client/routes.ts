import {
	BOOKING_PENDING_PATHS,
	BOOKING_SUCCESS_PATHS,
	GUIDE_PAGE_PATHS,
	REGISTRY_PAGE_PATHS,
} from "../constants/shared";
import { matchSupportedLang, resolveAssetPrefix } from "./runtime";
import type { ClientPageConfig, SupportedLang } from "./types";

const ROUTE_MAPS = {
	"booking-success": BOOKING_SUCCESS_PATHS,
	"booking-pending": BOOKING_PENDING_PATHS,
	guide: GUIDE_PAGE_PATHS,
	registry: REGISTRY_PAGE_PATHS,
} as const;

function pickAllowedRoute(
	routeMap: Record<string, string>,
	configuredRoute: unknown,
	fallbackLang: SupportedLang,
): string {
	if (typeof configuredRoute === "string" && configuredRoute) {
		const matched = Object.values(routeMap).find(
			(allowed) => allowed === configuredRoute,
		);
		if (matched) {
			return matched;
		}
	}
	return routeMap[fallbackLang] || routeMap.en;
}

export function resolveLocalizedSubpage(
	slug: keyof typeof ROUTE_MAPS,
	lang: unknown,
): string {
	const safeLang: SupportedLang = matchSupportedLang(lang) ?? "en";
	return ROUTE_MAPS[slug][safeLang] || ROUTE_MAPS[slug].en;
}

export function resolveBookingRedirectPrefix(
	pageConfig?: ClientPageConfig | null,
): "./" | "../" | "/" {
	if (pageConfig?.assetPrefix === "./") return "./";
	if (pageConfig?.assetPrefix === "/") return "/";
	return "../";
}

export function resolveBookingResultUrl(
	kind: "bookingSuccess" | "bookingPending",
	pageConfig: ClientPageConfig | null | undefined,
	lang: unknown,
	queryParams: Record<string, string>,
): string {
	const safeLang: SupportedLang =
		matchSupportedLang(lang) ?? matchSupportedLang(pageConfig?.lang) ?? "en";
	const routeMap =
		kind === "bookingSuccess" ? BOOKING_SUCCESS_PATHS : BOOKING_PENDING_PATHS;
	const configuredRoute =
		pageConfig?.lang === safeLang ? pageConfig?.routes?.[kind] : undefined;
	const relativePage = pickAllowedRoute(routeMap, configuredRoute, safeLang);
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
	const safeLang: SupportedLang =
		matchSupportedLang(lang) ?? matchSupportedLang(pageConfig.lang) ?? "en";
	const configuredRoute =
		pageConfig.lang === safeLang ? pageConfig.routes?.guide : undefined;
	const relativeGuide = pickAllowedRoute(
		GUIDE_PAGE_PATHS,
		configuredRoute,
		safeLang,
	);
	const inferredPrefix =
		!pageConfig.assetPrefix && typeof pageConfig.apiBase === "string"
			? pageConfig.apiBase.replace(/api\/?$/, "")
			: pageConfig.assetPrefix;
	const prefix = inferredPrefix
		? resolveAssetPrefix({ assetPrefix: inferredPrefix }, "../")
		: "";
	const query = reservationUid
		? `?code=${encodeURIComponent(reservationUid)}`
		: "";
	return `${prefix}${relativeGuide}${query}`;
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
	const safeLang: SupportedLang =
		matchSupportedLang(lang) ?? matchSupportedLang(pageConfig.lang) ?? "en";
	const configuredRoute =
		pageConfig.lang === safeLang ? pageConfig.routes?.registry : undefined;
	const relativeRegistry = pickAllowedRoute(
		REGISTRY_PAGE_PATHS,
		configuredRoute,
		safeLang,
	);
	const prefix = resolveAssetPrefix(pageConfig, "../");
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
	return `${prefix}${relativeRegistry}${query ? `?${query}` : ""}`;
}
