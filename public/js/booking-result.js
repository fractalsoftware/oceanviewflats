(() => {
	// src/constants/shared.ts
	var LANGUAGES = ["en", "es", "fr", "it", "de", "ja"];
	var GUIDE_PAGE_PATHS = {
		en: "guide/",
		es: "guide/es.html",
		fr: "guide/fr.html",
		it: "guide/it.html",
		de: "guide/de.html",
		ja: "guide/ja.html",
	};
	var REGISTRY_PAGE_PATHS = {
		en: "registry/",
		es: "registry/es.html",
		fr: "registry/fr.html",
		it: "registry/it.html",
		de: "registry/de.html",
		ja: "registry/ja.html",
	};

	// src/client/runtime.ts
	var SUPPORTED_LANGS = LANGUAGES;
	var SAFE_ASSET_PREFIXES = ["./", "../", "../../", "../../../", "/"];
	function matchSupportedLang(value) {
		if (typeof value !== "string") return null;
		return SUPPORTED_LANGS.find((candidate) => candidate === value) ?? null;
	}
	function readPageConfig() {
		if (
			typeof window !== "undefined" &&
			typeof window.getPageConfig === "function"
		) {
			return window.getPageConfig() || {};
		}
		return {};
	}
	function translate(key, params, fallback) {
		if (typeof window !== "undefined" && typeof window.t === "function") {
			return window.t(key, params, fallback);
		}
		return fallback !== void 0 ? fallback : key;
	}
	function resolveLang(pageConfig, fallbackDocLang) {
		const fromConfig = matchSupportedLang(pageConfig?.lang);
		if (fromConfig) {
			return fromConfig;
		}
		const docLang =
			fallbackDocLang ??
			(typeof document !== "undefined" ? document.documentElement?.lang : "");
		return matchSupportedLang(docLang) ?? "en";
	}
	function resolveAssetPrefix(rawConfig, fallbackPrefix = "./") {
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
	function syncLanguageSwitcherQuery(queryString, options = {}) {
		if (!queryString || typeof document === "undefined") return;
		const switcherIds = ["lang-toggle-group", "footer-lang-switcher"];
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
				const link = node;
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

	// src/client/routes.ts
	function pickAllowedRoute(routeMap, configuredRoute, fallbackLang) {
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
	function resolveGuideUrl(rawConfig, lang, reservationUid) {
		const pageConfig = rawConfig || {};
		const safeLang =
			matchSupportedLang(lang) ?? matchSupportedLang(pageConfig.lang) ?? "en";
		const configuredRoute =
			pageConfig.lang === safeLang ? pageConfig.routes?.guide : void 0;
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
	function resolveRegistryUrl(rawConfig, lang, options) {
		const pageConfig = rawConfig || {};
		const safeLang =
			matchSupportedLang(lang) ?? matchSupportedLang(pageConfig.lang) ?? "en";
		const configuredRoute =
			pageConfig.lang === safeLang ? pageConfig.routes?.registry : void 0;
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

	// src/client/urls.ts
	var TRUSTED_PAYMENT_HOST_SUFFIXES = [
		"mercadopago.com",
		"mercadopago.com.co",
		"mercadopago.cl",
		"mercadopago.com.mx",
		"mercadopago.com.ar",
		"mercadopago.com.br",
		"mercadolibre.com",
		"mercadolibre.com.co",
		"pse.com.co",
		"achcolombia.com.co",
		"efecty.com.co",
	];
	function sanitizeTrustedPaymentUrl(rawUrl) {
		if (typeof rawUrl !== "string" || !rawUrl.trim()) {
			return null;
		}
		try {
			const parsed = new URL(rawUrl.trim());
			if (parsed.protocol !== "https:") {
				return null;
			}
			const host = parsed.hostname.toLowerCase();
			const matched = TRUSTED_PAYMENT_HOST_SUFFIXES.some(
				(suffix) => host === suffix || host.endsWith(`.${suffix}`),
			);
			if (!matched) {
				return null;
			}
			const safePath = parsed.pathname.replace(/[^A-Za-z0-9\-._~/%]/g, "");
			const safeParams = new URLSearchParams(parsed.search);
			const safeQuery = safeParams.toString();
			return `https://${host}${safePath}${safeQuery ? `?${safeQuery}` : ""}`;
		} catch {
			return null;
		}
	}

	// src/client/entries/booking-result.ts
	document.addEventListener("DOMContentLoaded", () => {
		const refBox = document.getElementById("booking-reference-box");
		const uidDisplay = document.getElementById("display-reservation-code");
		const copyBtn = document.getElementById("btn-copy-reservation-code");
		const copyFeedback = document.getElementById("copy-code-feedback");
		const btnRegistry = document.getElementById("btn-booking-registry");
		const btnGuide = document.getElementById("btn-booking-guide");
		const voucherBox = document.getElementById("pending-voucher-box");
		const voucherBarcode = document.getElementById("display-voucher-barcode");
		const voucherVerifCode = document.getElementById(
			"display-voucher-verif-code",
		);
		const btnPrintVoucher = document.getElementById("btn-print-voucher");
		if (!refBox && !btnRegistry && !btnGuide && !voucherBox) return;
		const pageConfig = readPageConfig();
		const lang = resolveLang(pageConfig);
		const rawSearch = window.location?.search ? window.location.search : "";
		const urlParams = new URLSearchParams(rawSearch);
		let reservationUid = (
			urlParams.get("code") ||
			urlParams.get("reservation_code") ||
			urlParams.get("external_reference") ||
			urlParams.get("preference_id") ||
			""
		).trim();
		if (!reservationUid && typeof sessionStorage !== "undefined") {
			try {
				reservationUid = (
					sessionStorage.getItem("ovf_last_reservation_code") || ""
				).trim();
			} catch (err) {
				console.warn(
					"Unable to read reservation UID from sessionStorage:",
					err,
				);
			}
		}
		if (reservationUid) {
			if (typeof sessionStorage !== "undefined") {
				try {
					sessionStorage.setItem("ovf_last_reservation_code", reservationUid);
				} catch (err) {
					console.warn(
						"Unable to save reservation UID to sessionStorage:",
						err,
					);
				}
			}
			if (uidDisplay) {
				uidDisplay.textContent = reservationUid;
			}
			if (refBox) {
				refBox.classList.remove("hidden");
			}
			if (copyBtn) {
				copyBtn.addEventListener("click", () => {
					if (
						typeof navigator !== "undefined" &&
						navigator.clipboard &&
						typeof navigator.clipboard.writeText === "function"
					) {
						navigator.clipboard.writeText(reservationUid);
					}
					if (copyFeedback) {
						const copyMsg = translate(
							"guideCopySuccess",
							{},
							copyFeedback.textContent || "",
						);
						if (copyMsg) {
							copyFeedback.textContent = copyMsg;
						}
						copyFeedback.classList.remove("hidden");
						if (typeof setTimeout === "function") {
							setTimeout(() => {
								copyFeedback.classList.add("hidden");
							}, 2e3);
						}
					}
				});
			}
			if (btnRegistry) {
				const nextRegistryHref = resolveRegistryUrl(pageConfig, lang, {
					reservationUid,
				});
				btnRegistry.setAttribute("href", nextRegistryHref);
				btnRegistry.href = nextRegistryHref;
			}
			if (btnGuide) {
				const nextGuideHref = resolveGuideUrl(pageConfig, lang, reservationUid);
				btnGuide.setAttribute("href", nextGuideHref);
				btnGuide.href = nextGuideHref;
			}
		}
		const barcode = (urlParams.get("barcode") || "").trim();
		const verifCode = (
			urlParams.get("verif_code") ||
			urlParams.get("verification_code") ||
			""
		).trim();
		const voucherUrl = (
			urlParams.get("voucher_url") ||
			urlParams.get("printable_voucher_url") ||
			""
		).trim();
		if (voucherBox && (barcode || verifCode || voucherUrl)) {
			voucherBox.classList.remove("hidden");
			if (voucherBarcode) {
				voucherBarcode.textContent = barcode || "—";
			}
			if (voucherVerifCode) {
				voucherVerifCode.textContent = verifCode || "—";
			}
			if (btnPrintVoucher) {
				const safeVoucherUrl = sanitizeTrustedPaymentUrl(voucherUrl);
				if (safeVoucherUrl) {
					btnPrintVoucher.setAttribute("href", safeVoucherUrl);
					btnPrintVoucher.classList.remove("hidden");
					btnPrintVoucher.classList.add("inline-flex");
				} else {
					btnPrintVoucher.classList.add("hidden");
					btnPrintVoucher.classList.remove("inline-flex");
				}
			}
		}
		if (reservationUid || rawSearch.length > 1) {
			let queryToAppend = rawSearch;
			if (reservationUid && (!rawSearch || !urlParams.get("code"))) {
				const nextParams = new URLSearchParams(rawSearch);
				nextParams.set("code", reservationUid);
				queryToAppend = `?${nextParams.toString()}`;
			}
			if (queryToAppend) {
				syncLanguageSwitcherQuery(queryToAppend, { replaceExisting: true });
			}
		}
	});
})();
