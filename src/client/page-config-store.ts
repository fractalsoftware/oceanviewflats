import type { ClientPageConfig } from "./types";

export function interpolateTemplate(
	template: string,
	params?: Record<string, string | number> | null,
): string {
	if (!params || typeof params !== "object") {
		return template;
	}
	let result = template;
	for (const placeholder in params) {
		if (Object.hasOwn(params, placeholder)) {
			result = result
				.split(`{${placeholder}}`)
				.join(String(params[placeholder]));
		}
	}
	return result;
}

export function parsePageConfigElement(
	doc: Pick<Document, "getElementById"> | null | undefined,
): ClientPageConfig {
	if (!doc || typeof doc.getElementById !== "function") {
		return {};
	}
	try {
		const el = doc.getElementById("ovf-page-config");
		return el?.textContent
			? (JSON.parse(el.textContent) as ClientPageConfig)
			: {};
	} catch (err) {
		console.error("Failed to parse ovf-page-config", err);
		return {};
	}
}

export function createPageConfigStore(
	getDoc: () => Pick<Document, "getElementById"> | null | undefined = () =>
		typeof document !== "undefined" ? document : null,
) {
	let cachedConfig: ClientPageConfig | null = null;

	function getPageConfig(): ClientPageConfig {
		if (!cachedConfig) {
			cachedConfig = parsePageConfigElement(getDoc());
		}
		return cachedConfig;
	}

	function t(
		key: string,
		params?: Record<string, string | number>,
		fallback?: string,
	): string {
		const cfg = getPageConfig();
		const i18n = cfg.i18n || {};
		const rawVal =
			i18n[key] !== undefined && i18n[key] !== null
				? i18n[key]
				: fallback !== undefined
					? fallback
					: key;
		return typeof rawVal === "string"
			? interpolateTemplate(rawVal, params)
			: String(rawVal);
	}

	function reset(): void {
		cachedConfig = null;
	}

	return { getPageConfig, t, reset };
}
