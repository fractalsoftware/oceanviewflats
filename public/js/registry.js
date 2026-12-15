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
	function resolveApiBase(rawConfig) {
		const pageConfig = rawConfig || {};
		const base = pageConfig.apiBase || `${pageConfig.assetPrefix || ""}api/`;
		return base.endsWith("/") ? base : `${base}/`;
	}
	function getTodayCotDateString(now = /* @__PURE__ */ new Date()) {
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

	// src/client/captcha.ts
	function createCaptchaController(options) {
		const { endpointFile, pageConfig, labelEl, challengeInput, responseInput } =
			options;
		let signature = "";
		async function load() {
			if (!labelEl) return;
			options.onReset?.();
			try {
				const currentLang = resolveLang(pageConfig);
				const apiBase = resolveApiBase(pageConfig);
				const response = await fetch(
					`${apiBase}${endpointFile}?action=captcha&lang=${encodeURIComponent(currentLang)}`,
				);
				if (!response.ok) return;
				const data = await response.json();
				const originalText =
					labelEl.getAttribute("data-original") || labelEl.textContent || "";
				if (!labelEl.getAttribute("data-original")) {
					labelEl.setAttribute("data-original", originalText);
				}
				labelEl.textContent = `${originalText} (${data.challenge ?? ""})`;
				if (challengeInput) {
					challengeInput.value = data.challenge ?? "";
				}
				signature = data.signature ?? "";
				if (responseInput) {
					responseInput.value = "";
				}
			} catch (err) {
				console.error("Error loading captcha:", err);
			}
		}
		function getSignature() {
			return signature;
		}
		return {
			load,
			getSignature,
		};
	}

	// src/client/registry-validation.ts
	function extractApiErrorMessage(payload, fallback) {
		if (payload && typeof payload === "object") {
			const record = payload;
			if (typeof record.error === "string" && record.error.trim()) {
				return record.error.trim();
			}
			if (Array.isArray(record.errors)) {
				for (const entry of record.errors) {
					if (typeof entry === "string" && entry.trim()) {
						return entry.trim();
					}
				}
			}
			if (typeof record.message === "string" && record.message.trim()) {
				return record.message.trim();
			}
		}
		return fallback;
	}
	function countCharacters(value) {
		return Array.from(value).length;
	}
	function isValidGuestNameLength(firstName, lastName) {
		const combined = `${firstName.trim()} ${lastName.trim()}`.trim();
		const len = countCharacters(combined);
		return len >= 2 && len <= 100;
	}
	function isValidGuestAge(rawAge) {
		const trimmed = rawAge.trim();
		if (!/^\d{1,3}$/.test(trimmed)) {
			return false;
		}
		const parsed = Number.parseInt(trimmed, 10);
		return parsed >= 0 && parsed <= 120;
	}
	function isValidGuestDocNumLength(docNum) {
		const len = countCharacters(docNum.trim());
		return len >= 2 && len <= 50;
	}
	function isValidGuestPhoneLength(phone) {
		const len = countCharacters(phone.trim());
		return len >= 6 && len <= 30;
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
	function normalizePropertyScope(rawValue) {
		const text = String(rawValue || "");
		if (text.includes("1707")) return "1707";
		if (text.includes("1606")) return "1606";
		return "portfolio";
	}
	var CAPTCHA_ERROR_RE =
		/captcha|security check|verification challenge|security verification|security question|comprobación de seguridad|desafío de verificación|verificación de seguridad|pregunta de verificación|vérification de sécurité|défi de vérification|question de sécurité|sotto-verifica|sfida di verifica|verifica di sicurezza|domanda di verifica|sicherheitsprüfung|sicherheitsfrage|セキュリティ|認証要請|認証問題/;
	var PRIVACY_CONSENT_RE =
		/privac|consent|personal data|datos personales|données personnelles|dati personali|personenbezogener|datenschutz|autorizaci[óo]n|autorisation|autorizzazione|個人情報/;
	var DATE_CONFLICT_RE =
		/overlap|airbnb|already locked|maintenance|conflict|coinciden|ya están reservadas|chevauchent|déjà bloquées|coincidono|già bloccate|überschneiden|blockiert|重複|既に直接予約/;
	var MIN_STAY_RE =
		/minimum stay|estadía mínima|séjour minimum|soggiorno minimo|mindestaufenthalt|最低宿泊日数/;
	var RATE_LIMITED_RE =
		/too many|rate limit|demasiadas|trop de|troppe|zu viele|多すぎ/;
	var ALREADY_COMPLETED_RE =
		/already.*complet|ya.*complet|déjà.*complét|già.*complet|bereits.*abgeschlossen|既に.*完了/;
	var CONCLUDED_RE = /conclud|finaliz|termin[ée]|conclus|abgeschlossen|終了/;
	var NOT_FOUND_RE =
		/not found|no confirmed reservation|no.*reservation.*match|no se encontr|introuvable|non trovat|nicht gefunden|見つかりません/;
	function classifyLocalizedErrorReason(rawText, options = {}) {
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
	function classifyRegistrySubmissionFailure(statusCode, result) {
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
		const errorParts = [];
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

	// src/client/urls.ts
	function sanitizeUrl(rawUrl, origin) {
		if (!rawUrl || typeof rawUrl !== "string") {
			return "#";
		}
		const trimmed = rawUrl.trim();
		if (!trimmed || trimmed.startsWith("//") || trimmed.startsWith("/\\")) {
			return "#";
		}
		if (
			trimmed.startsWith("/") ||
			trimmed.startsWith("./") ||
			trimmed.startsWith("../")
		) {
			return trimmed;
		}
		try {
			const baseOrigin =
				origin ??
				(typeof window !== "undefined" && window.location?.origin
					? window.location.origin
					: "https://www.oceanviewflats.com");
			const parsed = new URL(trimmed, baseOrigin);
			if (parsed.protocol === "http:" || parsed.protocol === "https:") {
				return parsed.href;
			}
		} catch {
			return "#";
		}
		return "#";
	}

	// src/client/entries/registry.ts
	document.addEventListener("DOMContentLoaded", () => {
		const form = document.getElementById("registry-form");
		if (!form) return;
		const formEl = form;
		const btnSubmit = document.getElementById("submit-button");
		const txtSubmit = document.getElementById("submit-text");
		const msgBox = document.getElementById("form-message");
		const successOverlay = document.getElementById("success-overlay");
		const displayProperty = document.getElementById("display-property");
		const displayCheckIn = document.getElementById("display-check-in");
		const displayCheckOut = document.getElementById("display-check-out");
		const hiddenProperty = document.getElementById("hidden-property");
		const hiddenCheckIn = document.getElementById("hidden-check-in");
		const hiddenCheckOut = document.getElementById("hidden-check-out");
		const hiddenReservationUid = document.getElementById(
			"hidden-reservation-code",
		);
		const btnUnlockedGuide = document.getElementById("btn-unlocked-guide");
		const successDesc = document.getElementById("success-desc");
		const pageConfig = readPageConfig();
		const lang = resolveLang(pageConfig);
		const trackRegistryEvent = (action, name, value) => {
			trackAnalyticsEvent("Guest Registry", action, name, value, {
				allowPaqFallback: false,
			});
		};
		const msgLoading = translate("registryLookupLoading");
		const msgNotFound = translate("registryLookupNotFound");
		const msgAlreadyCompleted = translate("registryAlreadyCompleted");
		const msgConcluded = translate("registryConcluded");
		const msgErrEmail = translate("registryErrEmail", {}, "");
		const msgErrPhone = translate("registryErrPhoneRequired", {}, "");
		const msgErrPrivacyConsent = translate("registryErrPrivacyConsent", {}, "");
		const msgErrMinorConsent = translate("registryErrMinorConsent", {}, "");
		const defaultErrorMsg = translate("registryGenericError");
		const submittingMsg = translate("registrySubmitting");
		const defaultDateMsg = translate("registryNotSpecified");
		const defaultPropMsg = translate("registryDefaultProperty");
		const addGuestBtn = document.getElementById("add-guest-button");
		const guestCountInput = document.getElementById("guest-count-input");
		const captchaLabel = document.getElementById("captcha-label");
		const captchaChallenge = document.getElementById("captcha-challenge");
		const captchaResponse = document.getElementById("captcha-response");
		const privacyConsentCheckbox =
			document.getElementById("privacy-consent") ||
			document.getElementById("registry-privacy-consent");
		const minorAttestationContainer = document.getElementById(
			"minor-attestation-container",
		);
		const minorGuardianCheckbox = document.getElementById(
			"minor-guardian-consent",
		);
		const urlParams = new URLSearchParams(window.location?.search || "");
		const checkInVal = urlParams.get("check_in") || "";
		const checkOutVal = urlParams.get("check_out") || "";
		const propertyVal = urlParams.get("property") || "";
		const reservationUidVal =
			urlParams.get("code") || urlParams.get("reservation_code") || "";
		function displayConcludedState(message) {
			if (displayProperty) displayProperty.textContent = "--";
			if (displayCheckIn) displayCheckIn.textContent = "--";
			if (displayCheckOut) displayCheckOut.textContent = "--";
			if (hiddenProperty) hiddenProperty.value = "";
			if (hiddenCheckIn) hiddenCheckIn.value = "";
			if (hiddenCheckOut) hiddenCheckOut.value = "";
			if (hiddenReservationUid) hiddenReservationUid.value = "";
			[
				"guest-name-1",
				"guest-first-name-1",
				"guest-last-name-1",
				"guest-email-1",
				"guest-phone-1",
			].forEach((id) => {
				const el = document.getElementById(id);
				if (el) el.value = "";
			});
			formEl.classList.add("hidden");
			if (successOverlay) successOverlay.classList.add("hidden");
			if (msgBox) {
				msgBox.textContent = message || msgConcluded;
				msgBox.className =
					"p-5 rounded-2xl text-sm font-medium mb-6 bg-amber-50 text-amber-800 border border-amber-200";
				msgBox.classList.remove("hidden");
			}
		}
		const todayCot = getTodayCotDateString();
		const isUrlCheckOutConcluded = Boolean(
			checkOutVal &&
				/^\d{4}-\d{2}-\d{2}$/.test(checkOutVal) &&
				checkOutVal < todayCot,
		);
		if (isUrlCheckOutConcluded) {
			displayConcludedState(msgConcluded);
			trackRegistryEvent("Lookup Failure", "concluded");
			return;
		}
		if (hiddenReservationUid && reservationUidVal) {
			hiddenReservationUid.value = reservationUidVal;
		}
		if (propertyVal) {
			if (displayProperty) {
				displayProperty.textContent = `OceanViewFlats ${propertyVal}`;
			}
			if (hiddenProperty) hiddenProperty.value = propertyVal;
		} else if (reservationUidVal) {
			if (displayProperty) displayProperty.textContent = msgLoading;
			if (hiddenProperty) hiddenProperty.value = "";
		} else {
			if (displayProperty) displayProperty.textContent = defaultPropMsg;
			if (hiddenProperty) hiddenProperty.value = "";
		}
		if (checkInVal) {
			if (displayCheckIn) displayCheckIn.textContent = checkInVal;
			if (hiddenCheckIn) hiddenCheckIn.value = checkInVal;
		} else if (reservationUidVal) {
			if (displayCheckIn) displayCheckIn.textContent = "...";
			if (hiddenCheckIn) hiddenCheckIn.value = "";
		} else {
			if (displayCheckIn) displayCheckIn.textContent = defaultDateMsg;
			if (hiddenCheckIn) hiddenCheckIn.value = "";
		}
		if (checkOutVal) {
			if (displayCheckOut) displayCheckOut.textContent = checkOutVal;
			if (hiddenCheckOut) hiddenCheckOut.value = checkOutVal;
		} else if (reservationUidVal) {
			if (displayCheckOut) displayCheckOut.textContent = "...";
			if (hiddenCheckOut) hiddenCheckOut.value = "";
		} else {
			if (displayCheckOut) displayCheckOut.textContent = defaultDateMsg;
			if (hiddenCheckOut) hiddenCheckOut.value = "";
		}
		let isNameFromSessionFallback = false;
		["guest-first-name-1", "guest-last-name-1"].forEach((inputId) => {
			const el = document.getElementById(inputId);
			if (el) {
				el.addEventListener("input", () => {
					isNameFromSessionFallback = false;
				});
			}
		});
		function populatePrimaryGuestName(rawName, options = {}) {
			if (!rawName || typeof rawName !== "string") return;
			const trimmedName = rawName.trim();
			if (!trimmedName) return;
			const isAuthoritative = Boolean(options.authoritative);
			const isSessionFallback = Boolean(options.fromSessionFallback);
			const canOverwriteFallback = isAuthoritative && isNameFromSessionFallback;
			const guest1NameInput = document.getElementById("guest-name-1");
			const guest1FnInput = document.getElementById("guest-first-name-1");
			const guest1LnInput = document.getElementById("guest-last-name-1");
			if (guest1NameInput && (!guest1NameInput.value || canOverwriteFallback)) {
				guest1NameInput.value = trimmedName;
			}
			if (
				guest1FnInput &&
				guest1LnInput &&
				((!guest1FnInput.value && !guest1LnInput.value) || canOverwriteFallback)
			) {
				const parts = trimmedName.split(/\s+/);
				if (parts.length > 1) {
					guest1FnInput.value = parts.slice(0, -1).join(" ");
					guest1LnInput.value = parts[parts.length - 1];
				} else if (parts.length === 1) {
					guest1FnInput.value = parts[0];
					guest1LnInput.value = "";
				}
				isNameFromSessionFallback = isSessionFallback;
			}
		}
		function prefillFromCheckoutContext(uid) {
			if (!uid) return;
			try {
				const storage =
					typeof sessionStorage !== "undefined"
						? sessionStorage
						: window?.sessionStorage
							? window.sessionStorage
							: null;
				if (!storage || typeof storage.getItem !== "function") return;
				const raw = storage.getItem("ovf_checkout_context");
				if (!raw || typeof raw !== "string") return;
				const ctx = JSON.parse(raw);
				if (!ctx || typeof ctx !== "object" || ctx.code !== uid) return;
				const emailInput = document.getElementById("guest-email-1");
				if (
					emailInput &&
					!emailInput.value &&
					typeof ctx.guest_email === "string" &&
					ctx.guest_email.trim()
				) {
					emailInput.value = ctx.guest_email.trim();
				}
				const phoneInput = document.getElementById("guest-phone-1");
				if (
					phoneInput &&
					!phoneInput.value &&
					typeof ctx.guest_phone === "string" &&
					ctx.guest_phone.trim()
				) {
					phoneInput.value = ctx.guest_phone.trim();
				}
				if (typeof ctx.guest_name === "string" && ctx.guest_name.trim()) {
					populatePrimaryGuestName(ctx.guest_name, {
						fromSessionFallback: true,
					});
				}
			} catch {}
		}
		const ABSOLUTE_MAX_GUESTS = 12;
		const minorDocTypes = Array.isArray(pageConfig.minorDocTypes)
			? pageConfig.minorDocTypes
			: [];
		let maxGuests = 6;
		let currentGuestCount = 1;
		let isRegistryCompleted = false;
		function isGuestCardMinor(num) {
			const ageInput = document.getElementById(`guest-age-${num}`);
			const docTypeSelect = document.getElementById(`guest-doc-type-${num}`);
			if (ageInput) {
				const rawAge = String(ageInput.value || "").trim();
				if (rawAge !== "") {
					const parsedAge = Number.parseInt(rawAge, 10);
					if (!Number.isNaN(parsedAge) && parsedAge >= 0 && parsedAge < 18) {
						return true;
					}
				}
			}
			if (docTypeSelect) {
				const docType = String(docTypeSelect.value || "").trim();
				if (minorDocTypes.includes(docType)) {
					return true;
				}
			}
			return false;
		}
		function evaluateMinorPresence() {
			let hasMinorGuest = false;
			for (let num = 1; num <= currentGuestCount; num++) {
				if (isGuestCardMinor(num)) {
					hasMinorGuest = true;
					break;
				}
			}
			if (minorAttestationContainer && minorGuardianCheckbox) {
				if (hasMinorGuest) {
					minorAttestationContainer.classList.remove("hidden");
					minorGuardianCheckbox.disabled = false;
					minorGuardianCheckbox.required = true;
					minorGuardianCheckbox.removeAttribute("disabled");
					minorGuardianCheckbox.setAttribute("required", "required");
				} else {
					minorAttestationContainer.classList.add("hidden");
					minorGuardianCheckbox.checked = false;
					minorGuardianCheckbox.disabled = true;
					minorGuardianCheckbox.required = false;
					minorGuardianCheckbox.setAttribute("disabled", "disabled");
					minorGuardianCheckbox.removeAttribute("required");
				}
			}
			return hasMinorGuest;
		}
		function updateGuestCards() {
			for (let num = 1; num <= ABSOLUTE_MAX_GUESTS; num++) {
				const card = document.getElementById(`guest-card-${num}`);
				if (!card) continue;
				const inputs = card.querySelectorAll("input, select");
				if (num <= currentGuestCount) {
					card.classList.remove("hidden");
					inputs.forEach((el) => {
						const input = el;
						input.removeAttribute("disabled");
						const isAdditionalGuestPhone =
							Boolean(input.id?.startsWith("guest-phone-")) && num > 1;
						const isHidden = input.type === "hidden";
						if (!isAdditionalGuestPhone && !isHidden) {
							input.setAttribute("required", "required");
						} else {
							input.removeAttribute("required");
						}
					});
				} else {
					card.classList.add("hidden");
					inputs.forEach((el) => {
						const input = el;
						input.setAttribute("disabled", "disabled");
						input.removeAttribute("required");
						if (input.tagName === "INPUT" && input.type !== "hidden") {
							input.value = "";
						}
					});
				}
			}
			if (guestCountInput) {
				guestCountInput.value = String(currentGuestCount);
			}
			if (addGuestBtn) {
				if (currentGuestCount >= maxGuests) {
					addGuestBtn.classList.add("hidden");
				} else {
					addGuestBtn.classList.remove("hidden");
				}
			}
			evaluateMinorPresence();
		}
		async function lookupReservation() {
			if (!reservationUidVal) return;
			const apiBase = resolveApiBase(pageConfig);
			const lookupUrl = `${apiBase}registry-lookup.php?code=${encodeURIComponent(reservationUidVal)}&lang=${encodeURIComponent(lang)}`;
			try {
				const res = await fetch(lookupUrl, {
					headers: { "X-Requested-With": "XMLHttpRequest" },
				});
				const data = await res.json();
				if (res.ok && data.success && data.reservation) {
					const r = data.reservation;
					if (r.property_id) {
						if (displayProperty) {
							displayProperty.textContent = `OceanViewFlats ${r.property_id}`;
						}
						if (hiddenProperty) hiddenProperty.value = r.property_id;
					}
					if (r.check_in) {
						if (displayCheckIn) displayCheckIn.textContent = r.check_in;
						if (hiddenCheckIn) hiddenCheckIn.value = r.check_in;
					}
					if (r.check_out) {
						if (displayCheckOut) displayCheckOut.textContent = r.check_out;
						if (hiddenCheckOut) hiddenCheckOut.value = r.check_out;
					}
					if (r.guest_name) {
						populatePrimaryGuestName(r.guest_name, { authoritative: true });
					}
					if (
						typeof r.max_guests === "number" ||
						(typeof r.max_guests === "string" && r.max_guests !== "")
					) {
						const parsedMax = Number.parseInt(String(r.max_guests), 10);
						if (
							!Number.isNaN(parsedMax) &&
							parsedMax >= 1 &&
							parsedMax <= ABSOLUTE_MAX_GUESTS
						) {
							maxGuests = parsedMax;
							if (currentGuestCount > maxGuests) {
								currentGuestCount = maxGuests;
							}
							updateGuestCards();
						}
					}
					if (r.registry_completed) {
						isRegistryCompleted = true;
						if (btnSubmit) {
							btnSubmit.disabled = true;
						}
						if (btnUnlockedGuide) {
							const rawGuideUrl =
								data.guide_url ||
								resolveGuideUrl(pageConfig, lang, reservationUidVal);
							btnUnlockedGuide.href = sanitizeUrl(rawGuideUrl);
						}
						if (successDesc) {
							successDesc.textContent = msgAlreadyCompleted;
						}
						formEl.classList.add("hidden");
						if (successOverlay) successOverlay.classList.remove("hidden");
						trackRegistryEvent("Lookup Failure", "already_completed");
					}
				} else if (
					(res.status === 403 || !data.success) &&
					data.status === "concluded"
				) {
					displayConcludedState(extractApiErrorMessage(data, msgConcluded));
					trackRegistryEvent("Lookup Failure", "concluded");
				} else if (
					res.status === 404 ||
					res.status === 403 ||
					data.status === "not_found" ||
					data.status === "unauthorized"
				) {
					if (hiddenCheckIn && !hiddenCheckIn.value && displayCheckIn) {
						displayCheckIn.textContent = defaultDateMsg;
					}
					if (hiddenCheckOut && !hiddenCheckOut.value && displayCheckOut) {
						displayCheckOut.textContent = defaultDateMsg;
					}
					if (hiddenProperty && !hiddenProperty.value && displayProperty) {
						displayProperty.textContent = defaultPropMsg;
					}
					if (msgBox) {
						msgBox.textContent = extractApiErrorMessage(data, msgNotFound);
						msgBox.className =
							"p-5 rounded-2xl text-sm font-medium mb-6 bg-amber-50 text-amber-800 border border-amber-200";
						msgBox.classList.remove("hidden");
					}
					trackRegistryEvent("Lookup Failure", "not_found");
				} else if (!res.ok || !data.success) {
					if (hiddenCheckIn && !hiddenCheckIn.value && displayCheckIn) {
						displayCheckIn.textContent = defaultDateMsg;
					}
					if (hiddenCheckOut && !hiddenCheckOut.value && displayCheckOut) {
						displayCheckOut.textContent = defaultDateMsg;
					}
					if (hiddenProperty && !hiddenProperty.value && displayProperty) {
						displayProperty.textContent = defaultPropMsg;
					}
					if (msgBox) {
						msgBox.textContent = extractApiErrorMessage(data, defaultErrorMsg);
						msgBox.className =
							"p-5 rounded-2xl text-sm font-medium mb-6 bg-amber-50 text-amber-800 border border-amber-200";
						msgBox.classList.remove("hidden");
					}
					trackRegistryEvent("Lookup Failure", "network_error");
				}
			} catch (err) {
				console.error("Error looking up reservation details:", err);
				if (hiddenCheckIn && !hiddenCheckIn.value && displayCheckIn) {
					displayCheckIn.textContent = defaultDateMsg;
				}
				if (hiddenCheckOut && !hiddenCheckOut.value && displayCheckOut) {
					displayCheckOut.textContent = defaultDateMsg;
				}
				if (hiddenProperty && !hiddenProperty.value && displayProperty) {
					displayProperty.textContent = defaultPropMsg;
				}
				trackRegistryEvent("Lookup Failure", "network_error");
			}
		}
		if (reservationUidVal) {
			prefillFromCheckoutContext(reservationUidVal);
			lookupReservation();
		}
		if (addGuestBtn) {
			addGuestBtn.addEventListener("click", () => {
				if (isRegistryCompleted) return;
				if (currentGuestCount < maxGuests) {
					currentGuestCount++;
					updateGuestCards();
					const newCard = document.getElementById(
						`guest-card-${currentGuestCount}`,
					);
					if (newCard && typeof newCard.scrollIntoView === "function") {
						newCard.scrollIntoView({ behavior: "smooth", block: "nearest" });
					}
				}
			});
		}
		form.addEventListener("click", (e) => {
			const target = e.target;
			if (!target || typeof target.closest !== "function") return;
			const removeBtn = target.closest("[data-remove-guest]");
			if (!removeBtn) return;
			const numToRemove = Number.parseInt(
				removeBtn.getAttribute("data-remove-guest") || "",
				10,
			);
			if (numToRemove && numToRemove > 1) {
				const fieldPrefixes = [
					"guest-first-name-",
					"guest-last-name-",
					"guest-name-",
					"guest-phone-",
					"guest-country-",
					"guest-age-",
					"guest-doc-type-",
					"guest-doc-num-",
				];
				for (let i = numToRemove; i < currentGuestCount; i++) {
					for (const prefix of fieldPrefixes) {
						const curr = document.getElementById(`${prefix}${i}`);
						const next = document.getElementById(`${prefix}${i + 1}`);
						if (curr && next) {
							curr.value = next.value;
						}
					}
				}
				currentGuestCount--;
				updateGuestCards();
			}
		});
		updateGuestCards();
		const handleMinorFieldChange = (e) => {
			const target = e.target;
			if (
				target?.id &&
				(target.id.startsWith("guest-age-") ||
					target.id.startsWith("guest-doc-type-"))
			) {
				evaluateMinorPresence();
			}
		};
		form.addEventListener("input", handleMinorFieldChange);
		form.addEventListener("change", handleMinorFieldChange);
		const captcha = createCaptchaController({
			endpointFile: "contact-processor.php",
			pageConfig,
			labelEl: captchaLabel,
			challengeInput: captchaChallenge,
			responseInput: captchaResponse,
		});
		captcha.load();
		function showMsg(message, isSuccess = false) {
			if (!msgBox) return;
			msgBox.className = isSuccess
				? "p-4 rounded-2xl text-sm font-medium mb-6 bg-emerald-50 text-emerald-800 border border-emerald-200"
				: "p-4 rounded-2xl text-sm font-medium mb-6 bg-rose-50 text-rose-800 border border-rose-200";
			if (typeof msgBox.setAttribute === "function") {
				msgBox.setAttribute("role", isSuccess ? "status" : "alert");
				msgBox.setAttribute("aria-live", "polite");
			}
			msgBox.textContent = message;
			if (typeof msgBox.scrollIntoView === "function") {
				msgBox.scrollIntoView({ behavior: "smooth", block: "nearest" });
			}
		}
		const NEUTRAL_BORDER_CLASSES = [
			"border-slate-100",
			"border-slate-200",
			"border-slate-300",
			"border-amber-200",
			"border-amber-400",
		];
		const savedFieldBorders = /* @__PURE__ */ new WeakMap();
		function resolveConsentContainer(field) {
			if (
				field.id === "privacy-consent" ||
				field.id === "registry-privacy-consent"
			) {
				return document.getElementById("privacy-consent-container");
			}
			if (field.id === "minor-guardian-consent") {
				return minorAttestationContainer;
			}
			return null;
		}
		function swapNeutralBordersToRed(el) {
			const removed = [];
			for (const borderClass of NEUTRAL_BORDER_CLASSES) {
				if (el.classList.contains(borderClass)) {
					el.classList.remove(borderClass);
					removed.push(borderClass);
				}
			}
			el.classList.add("border-red-400");
			return removed;
		}
		function restoreNeutralBorders(el, removed) {
			el.classList.remove("border-red-400");
			for (const borderClass of removed) {
				el.classList.add(borderClass);
			}
		}
		function markFieldErrorUntilEdited(field, eventName = "input") {
			if (!field) return;
			const isCheckbox = field.type === "checkbox";
			if (!savedFieldBorders.has(field)) {
				const removedBorders = swapNeutralBordersToRed(field);
				const container = isCheckbox ? resolveConsentContainer(field) : null;
				const containerRemovedBorders = container
					? swapNeutralBordersToRed(container)
					: [];
				savedFieldBorders.set(field, {
					removedBorders,
					container,
					containerRemovedBorders,
					isCheckbox,
				});
				const clearRed = () => {
					const state = savedFieldBorders.get(field);
					restoreNeutralBorders(field, state?.removedBorders ?? []);
					if (state?.isCheckbox) {
						field.classList.remove("ring-2", "ring-red-400");
					}
					if (state?.container) {
						restoreNeutralBorders(
							state.container,
							state.containerRemovedBorders,
						);
					}
					savedFieldBorders.delete(field);
					if (typeof field.setAttribute === "function") {
						field.setAttribute("aria-invalid", "false");
					}
					field.removeEventListener(eventName, clearRed);
				};
				field.addEventListener(eventName, clearRed);
			} else {
				field.classList.add("border-red-400");
				const state = savedFieldBorders.get(field);
				if (state?.container) {
					state.container.classList.add("border-red-400");
				}
			}
			if (isCheckbox) {
				field.classList.add("ring-2", "ring-red-400");
			}
			if (typeof field.setAttribute === "function") {
				field.setAttribute("aria-invalid", "true");
			}
		}
		function focusInvalidField(field) {
			if (field && typeof field.focus === "function") {
				field.focus();
			}
		}
		function failValidation(fields, reason, message, eventName = "input") {
			for (const field of fields) {
				markFieldErrorUntilEdited(field, eventName);
			}
			trackRegistryEvent("Validation Error", reason);
			showMsg(message, false);
			focusInvalidField(fields[0] ?? null);
		}
		form.addEventListener("submit", async (e) => {
			e.preventDefault();
			if (isRegistryCompleted) {
				return;
			}
			if (msgBox) {
				msgBox.className = "hidden";
				msgBox.textContent = "";
			}
			const hasMinorGuest = evaluateMinorPresence();
			const visibleInputs = form.querySelectorAll(
				'input:not([disabled]):not([type="hidden"]), select:not([disabled])',
			);
			let isValid = true;
			let missingPrivacyConsent = false;
			let missingMinorConsent = false;
			let firstInvalidField = null;
			visibleInputs.forEach((el) => {
				const input = el;
				if (input.id?.startsWith("guest-age-") && input.validity?.badInput) {
					return;
				}
				const isInvalid =
					input.type === "checkbox"
						? input.hasAttribute("required") && !input.checked
						: input.hasAttribute("required") && !(input.value || "").trim();
				if (isInvalid) {
					if (
						input.id === "privacy-consent" ||
						input.id === "registry-privacy-consent" ||
						input.name === "privacy_consent"
					) {
						missingPrivacyConsent = true;
					} else if (
						input.id === "minor-guardian-consent" ||
						input.name === "minor_guardian_consent"
					) {
						missingMinorConsent = true;
					} else {
						isValid = false;
						if (!firstInvalidField) {
							firstInvalidField = input;
						}
					}
					markFieldErrorUntilEdited(
						input,
						input.type === "checkbox" || input.tagName === "SELECT"
							? "change"
							: "input",
					);
				}
			});
			if (!isValid) {
				trackRegistryEvent("Validation Error", "missing_required");
				showMsg(defaultErrorMsg, false);
				focusInvalidField(firstInvalidField);
				return;
			}
			const emailInput = document.getElementById("guest-email-1");
			const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
			const emailTrimmed = emailInput?.value.trim() || "";
			if (!emailTrimmed || !emailRegex.test(emailTrimmed)) {
				failValidation([emailInput], "email_or_phone", msgErrEmail);
				return;
			}
			const phoneInput = document.getElementById("guest-phone-1");
			const phoneTrimmed = phoneInput?.value.trim() || "";
			if (!isValidGuestPhoneLength(phoneTrimmed)) {
				failValidation(
					[phoneInput],
					"email_or_phone",
					msgErrPhone || defaultErrorMsg,
				);
				return;
			}
			for (let num = 2; num <= currentGuestCount; num++) {
				const additionalPhone = document.getElementById(`guest-phone-${num}`);
				const additionalPhoneTrimmed = additionalPhone?.value.trim() || "";
				if (
					additionalPhoneTrimmed &&
					!isValidGuestPhoneLength(additionalPhoneTrimmed)
				) {
					const phoneErrMsg = translate(
						"registryErrGuestPhone",
						{ num },
						msgErrPhone || defaultErrorMsg,
					);
					failValidation(
						[additionalPhone],
						"email_or_phone",
						phoneErrMsg || msgErrPhone || defaultErrorMsg,
					);
					return;
				}
			}
			for (let num = 1; num <= currentGuestCount; num++) {
				const fnInput = document.getElementById(`guest-first-name-${num}`);
				const lnInput = document.getElementById(`guest-last-name-${num}`);
				if (
					fnInput &&
					lnInput &&
					!isValidGuestNameLength(fnInput.value || "", lnInput.value || "")
				) {
					failValidation(
						[fnInput, lnInput],
						"field_bounds",
						translate("registryErrGuestName", { num }, defaultErrorMsg) ||
							defaultErrorMsg,
					);
					return;
				}
				const ageInput = document.getElementById(`guest-age-${num}`);
				if (
					ageInput &&
					(ageInput.validity?.badInput ||
						!isValidGuestAge(String(ageInput.value ?? "")))
				) {
					failValidation(
						[ageInput],
						"field_bounds",
						translate("registryErrGuestAge", { num }, defaultErrorMsg) ||
							defaultErrorMsg,
					);
					return;
				}
				const docInput = document.getElementById(`guest-doc-num-${num}`);
				if (docInput && !isValidGuestDocNumLength(docInput.value || "")) {
					failValidation(
						[docInput],
						"field_bounds",
						translate("registryErrGuestDoc", { num }, defaultErrorMsg) ||
							defaultErrorMsg,
					);
					return;
				}
			}
			if (missingPrivacyConsent || !privacyConsentCheckbox?.checked) {
				failValidation(
					[privacyConsentCheckbox],
					"privacy_consent",
					msgErrPrivacyConsent || defaultErrorMsg,
					"change",
				);
				return;
			}
			if (
				missingMinorConsent ||
				(hasMinorGuest && !minorGuardianCheckbox?.checked)
			) {
				failValidation(
					[minorGuardianCheckbox],
					"minor_guardian_consent",
					msgErrMinorConsent || defaultErrorMsg,
					"change",
				);
				return;
			}
			for (let num = 1; num <= currentGuestCount; num++) {
				const fn = document.getElementById(`guest-first-name-${num}`);
				const ln = document.getElementById(`guest-last-name-${num}`);
				const legacyName = document.getElementById(`guest-name-${num}`);
				if (fn && ln && legacyName) {
					legacyName.value = `${fn.value.trim()} ${ln.value.trim()}`.trim();
				}
			}
			const formData = new URLSearchParams(new FormData(form));
			formData.append("lang", lang);
			formData.append("captcha_signature", captcha.getSignature());
			if (btnSubmit) {
				btnSubmit.disabled = true;
				btnSubmit.classList.add("opacity-75", "cursor-not-allowed");
			}
			if (txtSubmit) {
				txtSubmit.textContent = submittingMsg;
			}
			try {
				const actionUrl = pageConfig.apiBase
					? `${resolveApiBase(pageConfig)}registry-processor.php`
					: form.getAttribute("action") ||
						`${resolveApiBase(pageConfig)}registry-processor.php`;
				const response = await fetch(actionUrl, {
					method: "POST",
					body: formData,
					headers: {
						"X-Requested-With": "XMLHttpRequest",
					},
				});
				const result = await response.json();
				if (response.ok && result.success) {
					try {
						const cleanPropNo = propertyVal.replace(/\D/g, "");
						const checkInParam =
							urlParams.get("check_in") ||
							urlParams.get("checkin") ||
							"unspecified";
						const checkOutParam =
							urlParams.get("check_out") ||
							urlParams.get("checkout") ||
							"unspecified";
						const stayKey = `stay_reg_${cleanPropNo || "1606"}_${checkInParam.replace(/\s+/g, "_")}_${checkOutParam.replace(/\s+/g, "_")}`;
						if (typeof localStorage !== "undefined") {
							localStorage.setItem(stayKey, "completed");
						}
						const effectiveUid =
							(typeof result.reservation_code === "string"
								? result.reservation_code
								: "") || reservationUidVal;
						if (effectiveUid && typeof localStorage !== "undefined") {
							localStorage.setItem(
								`stay_reg_code_${effectiveUid}`,
								"completed",
							);
						}
					} catch (err) {
						console.error("Error saving stay registration status:", err);
					}
					if (btnUnlockedGuide) {
						const sanitizedGuideUrl =
							typeof result.guide_url === "string" && result.guide_url
								? sanitizeUrl(result.guide_url)
								: "";
						if (sanitizedGuideUrl && sanitizedGuideUrl !== "#") {
							btnUnlockedGuide.href = sanitizedGuideUrl;
						} else if (
							typeof result.guide_url === "string" &&
							result.guide_url
						) {
							btnUnlockedGuide.href = "#";
						} else {
							const effectiveUid =
								(typeof result.reservation_code === "string"
									? result.reservation_code
									: "") || reservationUidVal;
							btnUnlockedGuide.href = resolveGuideUrl(
								pageConfig,
								lang,
								effectiveUid,
							);
						}
					}
					formEl.classList.add("opacity-0");
					setTimeout(() => {
						formEl.classList.add("hidden");
						if (successOverlay) {
							successOverlay.classList.remove("hidden");
							successOverlay.classList.add("animate-fade-in");
						}
						window.scrollTo({ top: 0, behavior: "smooth" });
					}, 300);
					const normalizedProperty = normalizePropertyScope(
						hiddenProperty?.value || propertyVal,
					);
					trackRegistryEvent(
						"Submission Success",
						normalizedProperty,
						currentGuestCount,
					);
					trackAnalyticsGoal("GUEST_REGISTRY_COMPLETED");
				} else {
					const errorVal = extractApiErrorMessage(result, defaultErrorMsg);
					showMsg(errorVal, false);
					const failureCode = classifyRegistrySubmissionFailure(
						response.status,
						result,
					);
					trackRegistryEvent("Submission Failure", failureCode);
					if (btnSubmit) {
						btnSubmit.disabled = false;
						btnSubmit.classList.remove("opacity-75", "cursor-not-allowed");
					}
					if (txtSubmit) {
						txtSubmit.textContent =
							btnSubmit?.getAttribute("data-original-text") ||
							translate("registrySubmit");
					}
					captcha.load();
				}
			} catch (err) {
				console.error("Error submitting form:", err);
				showMsg(defaultErrorMsg, false);
				trackRegistryEvent("Submission Failure", "network_error");
				if (btnSubmit) {
					btnSubmit.disabled = false;
					btnSubmit.classList.remove("opacity-75", "cursor-not-allowed");
				}
				if (txtSubmit) {
					txtSubmit.textContent =
						btnSubmit?.getAttribute("data-original-text") ||
						translate("registrySubmit");
				}
				captcha.load();
			}
		});
		if (btnSubmit && txtSubmit) {
			btnSubmit.setAttribute("data-original-text", txtSubmit.textContent || "");
		}
	});
})();
