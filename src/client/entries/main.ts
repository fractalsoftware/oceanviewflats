import { bindDisclosure } from "../disclosure";
import { formatRateNumberForLocale } from "../quote";
import {
	readPageConfig,
	resolveApiBase,
	resolveLang,
	syncLanguageSwitcherQuery,
	translate,
} from "../runtime";
import {
	getAnalyticsFacade,
	sanitizeAnalyticsSlug,
	trackAnalyticsEvent,
	trackAnalyticsGoal,
} from "../telemetry";

// State-driven scroll effect for navbar (#329)
function syncNavbarScrollState(): void {
	const nav = document.getElementById("navbar");
	if (!nav || typeof nav.setAttribute !== "function") return;
	nav.setAttribute("data-scrolled", window.scrollY > 50 ? "true" : "false");
}

window.addEventListener("scroll", syncNavbarScrollState);
document.addEventListener("DOMContentLoaded", syncNavbarScrollState);

// Delegated Matomo CTA tracking for Destination Guide -> Property links (#311, #345)
// and Homepage / Discovery CTAs (#345)
document.addEventListener("click", (e) => {
	const target = (e?.target as Element | null) ?? null;
	if (!target || typeof target.closest !== "function") return;

	const ctaLink = target.closest("[data-guide-cta-property][data-guide-slug]");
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

// FAQ <details> accordion open tracking by stable ID (#345)
(() => {
	const faqOpenState = new WeakMap<object, boolean>();
	const SAFE_FAQ_ID = /^[a-z0-9][a-z0-9_-]*$/i;

	document.addEventListener("DOMContentLoaded", () => {
		if (typeof document.querySelectorAll !== "function") return;
		const items = document.querySelectorAll("details[id]");
		items.forEach((details) => {
			if (details && typeof details === "object") {
				faqOpenState.set(
					details,
					Boolean((details as HTMLDetailsElement).open),
				);
			}
		});
	});

	document.addEventListener(
		"toggle",
		(e) => {
			const target = e?.target as Partial<HTMLDetailsElement> | null;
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

// Unified delegated Matomo tracking for public WhatsApp CTAs (Goal 4) (#343)
document.addEventListener("click", (e) => {
	const target = (e?.target as Element | null) ?? null;
	if (!target || typeof target.closest !== "function") return;
	const whatsappLink = target.closest("[data-analytics-whatsapp]");
	if (!whatsappLink || typeof whatsappLink.getAttribute !== "function") return;
	const placement = sanitizeAnalyticsSlug(
		whatsappLink.getAttribute("data-analytics-whatsapp"),
		"",
	);
	if (!placement) return;
	trackAnalyticsEvent("Contact", "WhatsApp Click", placement);
	trackAnalyticsGoal("WHATSAPP_CONTACT");
});

// Delegated Matomo tracking for Airbnb review-verification links (non-Goal trust event) (#343)
document.addEventListener("click", (e) => {
	const target = (e?.target as Element | null) ?? null;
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

// Language Dropdown Mobile & Keyboard Toggle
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
		(container): container is HTMLElement =>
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
			? (langToggleGroup.querySelector(
					".absolute.right-0.top-full",
				) as HTMLElement | null)
			: null);
	if (!dropdownMenu) return;

	bindDisclosure({
		group: langToggleGroup,
		toggle: langToggle,
		panel: dropdownMenu,
	});
});

// Accessible Mobile Navigation Drawer (#319)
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

// Home Page Property Card & Comparison Table Rate Hydration
document.addEventListener("DOMContentLoaded", () => {
	const badge1707 = document.getElementById("home-rate-badge-1707");
	const badge1606 = document.getElementById("home-rate-badge-1606");
	const compare1707 = document.getElementById("home-compare-rate-1707");
	const compare1606 = document.getElementById("home-compare-rate-1606");
	if (!badge1707 && !badge1606 && !compare1707 && !compare1606) return;

	const pageConfig = readPageConfig();
	const lang = resolveLang(pageConfig);

	async function hydrateHomeRateBadges(): Promise<void> {
		try {
			const quoteBase = resolveApiBase(pageConfig);
			const response = await fetch(`${quoteBase}quote.php?action=rates`);
			if (!response.ok) return;
			const result = (await response.json()) as {
				success?: boolean;
				data?: {
					properties?: Record<
						string,
						{
							current_nightly_rate_cop?: number;
							currentNightlyRate?: number;
							default_nightly_rate_cop?: number;
						}
					>;
				};
			};
			if (result?.success && result.data?.properties) {
				const properties = result.data.properties;
				(["1707", "1606"] as const).forEach((propId) => {
					const badgeEl = document.getElementById(`home-rate-badge-${propId}`);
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
