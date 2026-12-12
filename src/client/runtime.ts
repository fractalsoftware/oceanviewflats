import { LANGUAGES } from "../constants/shared";
import type { ClientPageConfig, SupportedLang } from "./types";

export const SUPPORTED_LANGS: readonly SupportedLang[] = LANGUAGES;

const SAFE_ASSET_PREFIXES = ["./", "../", "../../", "../../../", "/"] as const;

export function isSupportedLang(value: unknown): value is SupportedLang {
	return (
		typeof value === "string" &&
		SUPPORTED_LANGS.includes(value as SupportedLang)
	);
}

export function matchSupportedLang(value: unknown): SupportedLang | null {
	if (typeof value !== "string") return null;
	return SUPPORTED_LANGS.find((candidate) => candidate === value) ?? null;
}

export function readPageConfig(): ClientPageConfig {
	if (
		typeof window !== "undefined" &&
		typeof window.getPageConfig === "function"
	) {
		return window.getPageConfig() || {};
	}
	return {};
}

export function translate(
	key: string,
	params?: Record<string, string | number>,
	fallback?: string,
): string {
	if (typeof window !== "undefined" && typeof window.t === "function") {
		return window.t(key, params, fallback);
	}
	return fallback !== undefined ? fallback : key;
}

export function resolveLang(
	pageConfig?: ClientPageConfig | null,
	fallbackDocLang?: string,
): SupportedLang {
	const fromConfig = matchSupportedLang(pageConfig?.lang);
	if (fromConfig) {
		return fromConfig;
	}
	const docLang =
		fallbackDocLang ??
		(typeof document !== "undefined" ? document.documentElement?.lang : "");
	return matchSupportedLang(docLang) ?? "en";
}

export function resolveAssetPrefix(
	rawConfig?: ClientPageConfig | null,
	fallbackPrefix: (typeof SAFE_ASSET_PREFIXES)[number] = "./",
): string {
	const pageConfig = rawConfig || {};
	const raw =
		typeof pageConfig.assetPrefix === "string" && pageConfig.assetPrefix
			? pageConfig.assetPrefix.endsWith("/")
				? pageConfig.assetPrefix
				: `${pageConfig.assetPrefix}/`
			: "";
	return (
		SAFE_ASSET_PREFIXES.find((allowed) => allowed === raw) ?? fallbackPrefix
	);
}

export function resolveApiBase(rawConfig?: ClientPageConfig | null): string {
	const pageConfig = rawConfig || {};
	const base = pageConfig.apiBase || `${pageConfig.assetPrefix || ""}api/`;
	return base.endsWith("/") ? base : `${base}/`;
}

export function getTodayCotDateString(now: Date = new Date()): string {
	try {
		const formatter = new Intl.DateTimeFormat("en-CA", {
			timeZone: "America/Bogota",
			year: "numeric",
			month: "2-digit",
			day: "2-digit",
		});
		return formatter.format(now);
	} catch {
		return now.toISOString().slice(0, 10);
	}
}

/**
 * Synchronizes query parameters onto `#lang-toggle-group` and `#footer-lang-switcher`
 * locale switcher anchors.
 * When `replaceExisting` is true, replaces any prior query string on each anchor.
 */
export function syncLanguageSwitcherQuery(
	queryString: string,
	options: { replaceExisting?: boolean } = {},
): void {
	if (!queryString || typeof document === "undefined") return;
	const switcherIds = ["lang-toggle-group", "footer-lang-switcher"] as const;
	const normalizedQuery = queryString.startsWith("?")
		? queryString
		: `?${queryString}`;
	for (const id of switcherIds) {
		const container = document.getElementById(id);
		if (!container || typeof container.querySelectorAll !== "function") {
			continue;
		}
		const langLinks = container.querySelectorAll("a");
		langLinks.forEach((node) => {
			const link = node as HTMLAnchorElement;
			const rawHref = link.getAttribute("href") || link.href || "";
			if (
				!rawHref ||
				/^\s*(?:javascript|data|vbscript):/i.test(rawHref) ||
				rawHref.startsWith("//")
			) {
				return;
			}
			if (!options.replaceExisting && rawHref.includes("?")) {
				return;
			}
			const baseHref = rawHref.split("?")[0];
			if (!baseHref) return;
			const nextHref = `${baseHref}${normalizedQuery}`;
			link.setAttribute("href", nextHref);
			if ("href" in link) {
				link.href = nextHref;
			}
		});
	}
}
