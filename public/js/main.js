(() => {
	// src/client/disclosure.ts
	function bindDisclosure({
		group,
		toggle,
		panel,
		closeButton = null,
		focusOutContainer = null,
		mode = "visibility",
		openAriaLabel = "",
		closeAriaLabel = "",
		closeOnLinkClick = false,
		focusFirstOnOpen = false,
	}) {
		if (!group || !panel) return null;
		const groupEl = group;
		const panelEl = panel;
		const trigger = toggle || groupEl;
		function isOpen() {
			if (mode === "hidden") {
				return (
					Boolean(toggle && toggle.getAttribute("aria-expanded") === "true") &&
					!panelEl.classList.contains("hidden")
				);
			}
			if (toggle && toggle.getAttribute("aria-expanded") === "true") {
				return true;
			}
			return (
				panelEl.classList.contains("opacity-100") &&
				!panelEl.classList.contains("invisible")
			);
		}
		function isInside(node) {
			if (!node) return false;
			return (
				node === groupEl ||
				node === toggle ||
				node === panelEl ||
				(typeof groupEl.contains === "function" && groupEl.contains(node)) ||
				Boolean(
					toggle &&
						typeof toggle.contains === "function" &&
						toggle.contains(node),
				) ||
				(typeof panelEl.contains === "function" && panelEl.contains(node))
			);
		}
		function close(restoreFocus = false) {
			if (mode === "hidden") {
				panelEl.classList.add("hidden");
				if (typeof panelEl.setAttribute === "function") {
					panelEl.setAttribute("hidden", "");
				}
				panelEl.hidden = true;
			} else {
				panelEl.classList.remove("opacity-100", "visible");
				panelEl.classList.add("opacity-0", "invisible");
			}
			if (toggle) {
				toggle.setAttribute("aria-expanded", "false");
				if (openAriaLabel) {
					toggle.setAttribute("aria-label", openAriaLabel);
				}
				if (restoreFocus && typeof toggle.focus === "function") {
					toggle.focus();
				}
			}
		}
		function open() {
			if (mode === "hidden") {
				panelEl.classList.remove("hidden");
				if (typeof panelEl.removeAttribute === "function") {
					panelEl.removeAttribute("hidden");
				}
				panelEl.hidden = false;
			} else {
				panelEl.classList.remove("hidden", "opacity-0", "invisible");
				panelEl.classList.add("opacity-100", "visible");
			}
			if (toggle) {
				toggle.setAttribute("aria-expanded", "true");
				if (closeAriaLabel) {
					toggle.setAttribute("aria-label", closeAriaLabel);
				}
			}
			if (focusFirstOnOpen) {
				const firstFocusable =
					closeButton ||
					(typeof panelEl.querySelector === "function"
						? panelEl.querySelector("a, button")
						: null);
				if (firstFocusable && typeof firstFocusable.focus === "function") {
					firstFocusable.focus();
				}
			}
		}
		trigger.addEventListener("click", (e) => {
			if (e && typeof e.stopPropagation === "function") {
				e.stopPropagation();
			}
			if (isOpen()) {
				close(false);
			} else {
				open();
			}
		});
		if (closeButton) {
			closeButton.addEventListener("click", (e) => {
				if (e && typeof e.stopPropagation === "function") {
					e.stopPropagation();
				}
				close(true);
			});
		}
		if (closeOnLinkClick && typeof panelEl.querySelectorAll === "function") {
			const links = panelEl.querySelectorAll("a");
			links.forEach((link) => {
				link.addEventListener("click", () => {
					close(false);
				});
			});
		}
		document.addEventListener("click", (e) => {
			const target = e?.target ?? null;
			if (isOpen() && !isInside(target)) {
				close(false);
			}
		});
		const handleKeydown = (e) => {
			if (e && (e.key === "Escape" || e.key === "Esc") && isOpen()) {
				if (typeof e.preventDefault === "function") {
					e.preventDefault();
				}
				close(true);
			}
		};
		document.addEventListener("keydown", handleKeydown);
		if (toggle) {
			toggle.addEventListener("keydown", handleKeydown);
		}
		panelEl.addEventListener("keydown", handleKeydown);
		const focusTarget = focusOutContainer || groupEl;
		focusTarget.addEventListener("focusout", (e) => {
			const relatedTarget = e?.relatedTarget ?? null;
			if (isOpen() && relatedTarget && !isInside(relatedTarget)) {
				close(false);
			}
		});
		return { isOpen, open, close };
	}

	// src/constants/shared.ts
	var LANGUAGES = ["en", "es", "fr", "it", "de", "ja"];

	// src/client/quote.ts
	function formatRateNumberForLocale(amount, langCode) {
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

	// src/client/runtime.ts
	var SUPPORTED_LANGS = LANGUAGES;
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
	function resolveApiBase(rawConfig) {
		const pageConfig = rawConfig || {};
		const base = pageConfig.apiBase || `${pageConfig.assetPrefix || ""}api/`;
		return base.endsWith("/") ? base : `${base}/`;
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

	// src/client/telemetry.ts
	function getAnalyticsFacade() {
		return typeof window !== "undefined" &&
			window.ovfAnalytics &&
			typeof window.ovfAnalytics === "object"
			? window.ovfAnalytics
			: null;
	}
	function trackAnalyticsEvent(
		category,
		action,
		name,
		value,
		options = { allowPaqFallback: true },
	) {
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
		const cmd = ["trackEvent", category, action];
		const hasNumericValue = typeof value === "number" && Number.isFinite(value);
		const hasName = name !== void 0 && name !== null && String(name).length > 0;
		if (hasNumericValue) {
			cmd.push(hasName ? String(name) : "");
			cmd.push(value);
		} else if (hasName) {
			cmd.push(String(name));
		}
		window._paq.push(cmd);
		return true;
	}
	function trackAnalyticsGoal(goalKeyOrId, customRevenue) {
		const analytics = getAnalyticsFacade();
		if (analytics && typeof analytics.trackGoal === "function") {
			return analytics.trackGoal(goalKeyOrId, customRevenue);
		}
		return false;
	}
	function sanitizeAnalyticsSlug(raw, fallback) {
		if (typeof raw !== "string") return fallback;
		const slug = raw
			.trim()
			.toLowerCase()
			.replace(/[^a-z0-9]+/g, "_")
			.replace(/^_+|_+$/g, "")
			.slice(0, 64);
		return slug || fallback;
	}

	// src/client/entries/main.ts
	function syncNavbarScrollState() {
		const nav = document.getElementById("navbar");
		if (!nav || typeof nav.setAttribute !== "function") return;
		nav.setAttribute("data-scrolled", window.scrollY > 50 ? "true" : "false");
	}
	window.addEventListener("scroll", syncNavbarScrollState);
	document.addEventListener("DOMContentLoaded", syncNavbarScrollState);
	document.addEventListener("click", (e) => {
		const target = e?.target ?? null;
		if (!target || typeof target.closest !== "function") return;
		const ctaLink = target.closest(
			"[data-guide-cta-property][data-guide-slug]",
		);
		if (ctaLink && typeof ctaLink.getAttribute === "function") {
			const propertyId = ctaLink.getAttribute("data-guide-cta-property");
			const slug = ctaLink.getAttribute("data-guide-slug");
			if (propertyId && slug) {
				trackAnalyticsEvent(
					"DestinationGuide",
					"PropertyCTA",
					`${slug}:${propertyId}`,
				);
			}
			return;
		}
		const discoveryCta = target.closest(
			"[data-analytics-cta][data-analytics-target]",
		);
		if (discoveryCta && typeof discoveryCta.getAttribute === "function") {
			const placement = discoveryCta.getAttribute("data-analytics-cta");
			const ctaTarget = discoveryCta.getAttribute("data-analytics-target");
			if (placement && ctaTarget) {
				trackAnalyticsEvent(
					"Discovery",
					"CTA Click",
					`${placement}:${ctaTarget}`,
				);
			}
		}
	});
	(() => {
		const faqOpenState = /* @__PURE__ */ new WeakMap();
		const SAFE_FAQ_ID = /^[a-z0-9][a-z0-9_-]*$/i;
		document.addEventListener("DOMContentLoaded", () => {
			if (typeof document.querySelectorAll !== "function") return;
			const items = document.querySelectorAll("details[id]");
			items.forEach((details) => {
				if (details && typeof details === "object") {
					faqOpenState.set(details, Boolean(details.open));
				}
			});
		});
		document.addEventListener(
			"toggle",
			(e) => {
				const target = e?.target;
				if (!target || typeof target !== "object") return;
				const tagName = String(target.tagName || "").toUpperCase();
				if (tagName !== "DETAILS") return;
				const faqId =
					(typeof target.getAttribute === "function"
						? target.getAttribute("id")
						: null) ||
					target.id ||
					"";
				if (!faqId || !SAFE_FAQ_ID.test(faqId)) return;
				const isOpen = Boolean(target.open);
				const wasOpen = faqOpenState.get(target) === true;
				faqOpenState.set(target, isOpen);
				if (!isOpen || wasOpen) return;
				trackAnalyticsEvent("FAQ", "Open", faqId);
			},
			true,
		);
	})();
	document.addEventListener("click", (e) => {
		const target = e?.target ?? null;
		if (!target || typeof target.closest !== "function") return;
		const whatsappLink = target.closest("[data-analytics-whatsapp]");
		if (!whatsappLink || typeof whatsappLink.getAttribute !== "function")
			return;
		const placement = sanitizeAnalyticsSlug(
			whatsappLink.getAttribute("data-analytics-whatsapp"),
			"",
		);
		if (!placement) return;
		trackAnalyticsEvent("Contact", "WhatsApp Click", placement);
		trackAnalyticsGoal("WHATSAPP_CONTACT");
	});
	document.addEventListener("click", (e) => {
		const target = e?.target ?? null;
		if (!target || typeof target.closest !== "function") return;
		const reviewLink = target.closest("[data-analytics-airbnb-review]");
		if (!reviewLink || typeof reviewLink.getAttribute !== "function") return;
		const placement = sanitizeAnalyticsSlug(
			reviewLink.getAttribute("data-analytics-airbnb-review"),
			"",
		);
		if (!placement) return;
		trackAnalyticsEvent("Trust", "Airbnb Review Verification Click", placement);
	});
	document.addEventListener("DOMContentLoaded", () => {
		const currentLang = document.documentElement?.lang || "";
		if (currentLang && typeof localStorage !== "undefined") {
			localStorage.setItem("lang-pref", currentLang);
		}
		const langToggleGroup = document.getElementById("lang-toggle-group");
		const footerLangSwitcher = document.getElementById("footer-lang-switcher");
		if (!langToggleGroup && !footerLangSwitcher) return;
		const searchParams = window.location?.search ? window.location.search : "";
		if (searchParams) {
			syncLanguageSwitcherQuery(searchParams, { replaceExisting: false });
		}
		const switcherContainers = [langToggleGroup, footerLangSwitcher].filter(
			(container) =>
				Boolean(container && typeof container.querySelectorAll === "function"),
		);
		for (const container of switcherContainers) {
			const langLinks = container.querySelectorAll("a");
			langLinks.forEach((link) => {
				link.addEventListener("click", () => {
					const dataLangTarget =
						typeof link.getAttribute === "function"
							? link.getAttribute("data-lang-target") ||
								link.getAttribute("data-lang")
							: null;
					const href =
						typeof link.getAttribute === "function"
							? link.getAttribute("href") || ""
							: "";
					let clickedLang = "en";
					if (dataLangTarget) {
						clickedLang = dataLangTarget;
					} else if (
						href.includes(".html") &&
						!href.includes("index.html") &&
						!href.includes("404.html")
					) {
						clickedLang =
							href.split("?")[0].replace(".html", "").split("/").pop() || "en";
					}
					if (typeof localStorage !== "undefined") {
						localStorage.setItem("lang-pref", clickedLang);
					}
					const analytics = getAnalyticsFacade();
					if (analytics) {
						const fromLang =
							(typeof analytics.getContext === "function" &&
								analytics.getContext().lang) ||
							readPageConfig().lang ||
							currentLang ||
							"en";
						if (clickedLang && clickedLang !== fromLang) {
							if (typeof analytics.setLanguageAcquisition === "function") {
								analytics.setLanguageAcquisition("manual_switched");
							}
							trackAnalyticsEvent(
								"Language",
								"Manual Switch",
								`${fromLang}->${clickedLang}`,
							);
						}
					}
				});
			});
		}
		if (!langToggleGroup) return;
		const langToggle = document.getElementById("lang-toggle");
		const dropdownMenu =
			document.getElementById("lang-dropdown") ||
			(typeof langToggleGroup.querySelector === "function"
				? langToggleGroup.querySelector(".absolute.right-0.top-full")
				: null);
		if (!dropdownMenu) return;
		bindDisclosure({
			group: langToggleGroup,
			toggle: langToggle,
			panel: dropdownMenu,
		});
	});
	document.addEventListener("DOMContentLoaded", () => {
		const mobileToggle = document.getElementById("mobile-nav-toggle");
		const mobileDrawer = document.getElementById("mobile-nav-drawer");
		if (!mobileToggle || !mobileDrawer) return;
		const mobileClose = document.getElementById("mobile-nav-close");
		const navbar = document.getElementById("navbar");
		const openLabel = translate(
			"navMenuOpenAriaLabel",
			{},
			mobileToggle.getAttribute("aria-label") || "",
		);
		const closeLabel = translate(
			"navMenuCloseAriaLabel",
			{},
			mobileClose?.getAttribute("aria-label") || openLabel,
		);
		bindDisclosure({
			group: mobileToggle,
			toggle: mobileToggle,
			panel: mobileDrawer,
			closeButton: mobileClose,
			focusOutContainer: navbar || mobileDrawer,
			mode: "hidden",
			openAriaLabel: openLabel,
			closeAriaLabel: closeLabel,
			closeOnLinkClick: true,
			focusFirstOnOpen: true,
		});
	});
	document.addEventListener("DOMContentLoaded", () => {
		const badge1707 = document.getElementById("home-rate-badge-1707");
		const badge1606 = document.getElementById("home-rate-badge-1606");
		const compare1707 = document.getElementById("home-compare-rate-1707");
		const compare1606 = document.getElementById("home-compare-rate-1606");
		if (!badge1707 && !badge1606 && !compare1707 && !compare1606) return;
		const pageConfig = readPageConfig();
		const lang = resolveLang(pageConfig);
		async function hydrateHomeRateBadges() {
			try {
				const quoteBase = resolveApiBase(pageConfig);
				const response = await fetch(`${quoteBase}quote.php?action=rates`);
				if (!response.ok) return;
				const result = await response.json();
				if (result?.success && result.data?.properties) {
					const properties = result.data.properties;
					["1707", "1606"].forEach((propId) => {
						const badgeEl = document.getElementById(
							`home-rate-badge-${propId}`,
						);
						const compareEl = document.getElementById(
							`home-compare-rate-${propId}`,
						);
						const propInfo = properties[propId];
						const rateVal =
							propInfo &&
							(propInfo.current_nightly_rate_cop ||
								propInfo.currentNightlyRate ||
								propInfo.default_nightly_rate_cop);
						if ((badgeEl || compareEl) && rateVal) {
							const formattedRate = formatRateNumberForLocale(rateVal, lang);
							const localizedBadge = translate(
								"homeCardRateFormat",
								{ rate: formattedRate },
								"",
							);
							if (localizedBadge) {
								if (badgeEl) {
									badgeEl.textContent = localizedBadge;
								}
								if (compareEl) {
									compareEl.textContent = localizedBadge;
								}
							}
						}
					});
				}
			} catch (err) {
				console.error("Error hydrating home property rates:", err);
			}
		}
		hydrateHomeRateBadges();
	});
})();
