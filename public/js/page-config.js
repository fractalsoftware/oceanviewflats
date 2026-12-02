(() => {
	// src/client/page-config-store.ts
	function interpolateTemplate(template, params) {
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
	function parsePageConfigElement(doc) {
		if (!doc || typeof doc.getElementById !== "function") {
			return {};
		}
		try {
			const el = doc.getElementById("ovf-page-config");
			return el?.textContent ? JSON.parse(el.textContent) : {};
		} catch (err) {
			console.error("Failed to parse ovf-page-config", err);
			return {};
		}
	}
	function createPageConfigStore(
		getDoc = () => (typeof document !== "undefined" ? document : null),
	) {
		let cachedConfig = null;
		function getPageConfig() {
			if (!cachedConfig) {
				cachedConfig = parsePageConfigElement(getDoc());
			}
			return cachedConfig;
		}
		function t(key, params, fallback) {
			const cfg = getPageConfig();
			const i18n = cfg.i18n || {};
			const rawVal =
				i18n[key] !== void 0 && i18n[key] !== null
					? i18n[key]
					: fallback !== void 0
						? fallback
						: key;
			return typeof rawVal === "string"
				? interpolateTemplate(rawVal, params)
				: String(rawVal);
		}
		function reset() {
			cachedConfig = null;
		}
		return { getPageConfig, t, reset };
	}

	// src/client/entries/page-config.ts
	var store = createPageConfigStore();
	window.getPageConfig = store.getPageConfig;
	window.t = store.t;
})();
