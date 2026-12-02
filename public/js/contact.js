(() => {
	// src/constants/shared.ts
	var LANGUAGES = ["en", "es", "fr", "it", "de", "ja"];

	// src/client/calendar.ts
	function parseCalendarDateParts(input) {
		if (input instanceof Date) {
			if (Number.isNaN(input.getTime())) {
				return null;
			}
			return {
				year: input.getFullYear(),
				month: input.getMonth() + 1,
				day: input.getDate(),
			};
		}
		if (typeof input !== "string") {
			return null;
		}
		const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(input.trim());
		if (!match) {
			return null;
		}
		const year = Number.parseInt(match[1], 10);
		const month = Number.parseInt(match[2], 10);
		const day = Number.parseInt(match[3], 10);
		const utcCheck = new Date(Date.UTC(year, month - 1, day));
		if (
			utcCheck.getUTCFullYear() !== year ||
			utcCheck.getUTCMonth() + 1 !== month ||
			utcCheck.getUTCDate() !== day
		) {
			return null;
		}
		return { year, month, day };
	}
	function addCalendarDaysIso(isoDateInput, deltaDays) {
		const parts = parseCalendarDateParts(isoDateInput);
		if (!parts || !Number.isFinite(deltaDays)) {
			return null;
		}
		const shifted = new Date(
			Date.UTC(parts.year, parts.month - 1, parts.day + Math.trunc(deltaDays)),
		);
		const y = shifted.getUTCFullYear();
		const m = String(shifted.getUTCMonth() + 1).padStart(2, "0");
		const d = String(shifted.getUTCDate()).padStart(2, "0");
		return `${y}-${m}-${d}`;
	}
	function formatYearMonth(input) {
		const parts = parseCalendarDateParts(input);
		if (!parts) {
			return null;
		}
		return `${parts.year}-${String(parts.month).padStart(2, "0")}`;
	}
	function diffCalendarDays(startInput, endInput) {
		const startParts = parseCalendarDateParts(startInput);
		const endParts = parseCalendarDateParts(endInput);
		if (!startParts || !endParts) {
			return null;
		}
		const startUtc = Date.UTC(
			startParts.year,
			startParts.month - 1,
			startParts.day,
		);
		const endUtc = Date.UTC(endParts.year, endParts.month - 1, endParts.day);
		return Math.round((endUtc - startUtc) / 864e5);
	}

	// src/client/runtime.ts
	var SUPPORTED_LANGS = LANGUAGES;
	function isSupportedLang(value) {
		return typeof value === "string" && SUPPORTED_LANGS.includes(value);
	}
	function readPageConfig() {
		if (
			typeof window !== "undefined" &&
			typeof window.getPageConfig === "function"
		) {
			return window.getPageConfig() || {};
		}
		if (
			typeof document !== "undefined" &&
			typeof document.getElementById === "function"
		) {
			try {
				const el = document.getElementById("ovf-page-config");
				return el?.textContent ? JSON.parse(el.textContent) : {};
			} catch {
				return {};
			}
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
		const cfgLang = pageConfig?.lang;
		if (isSupportedLang(cfgLang)) {
			return cfgLang;
		}
		const docLang =
			fallbackDocLang ??
			(typeof document !== "undefined" ? document.documentElement?.lang : "");
		if (isSupportedLang(docLang)) {
			return docLang;
		}
		return "en";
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
	function getLeadTimeBucket(checkInInput, referenceInput) {
		const diff = diffCalendarDays(
			referenceInput || /* @__PURE__ */ new Date(),
			checkInInput,
		);
		if (diff === null) {
			return null;
		}
		const leadDays = Math.max(0, diff);
		if (leadDays <= 7) return "0-7d";
		if (leadDays <= 30) return "8-30d";
		if (leadDays <= 90) return "31-90d";
		return "90d+";
	}
	function getStayLengthBucket(nights) {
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
	function buildInquiryDemandSignal(
		checkInInput,
		checkOutInput,
		referenceInput,
	) {
		const checkInMonth = formatYearMonth(checkInInput);
		const leadTimeBucket = getLeadTimeBucket(checkInInput, referenceInput);
		const nights = diffCalendarDays(checkInInput, checkOutInput);
		const stayLengthBucket = getStayLengthBucket(nights);
		if (!checkInMonth || !leadTimeBucket || !stayLengthBucket) {
			return null;
		}
		return `${checkInMonth}:${leadTimeBucket}:${stayLengthBucket}`;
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
	function classifyContactErrorCode(response, result) {
		const rawCode = result ? result.error_code || result.code : void 0;
		const explicitCode =
			typeof rawCode === "string" ? rawCode.toLowerCase() : "";
		if (explicitCode) {
			if (explicitCode.includes("rate")) return "rate_limited";
			if (
				explicitCode.includes("privacy") ||
				explicitCode.includes("consent")
			) {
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
		const rawMsg = result ? result.error || result.message : void 0;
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

	// src/client/entries/contact.ts
	document.addEventListener("DOMContentLoaded", () => {
		const form = document.getElementById("contact-form");
		if (!form) return;
		const pageConfig = readPageConfig();
		const btnSubmit = document.getElementById("submit-button");
		const txtSubmit = document.getElementById("submit-text");
		const msgBox = document.getElementById("form-message");
		const checkInInput = document.getElementById("check-in");
		const checkOutInput = document.getElementById("check-out");
		const captchaLabel = document.getElementById("captcha-label");
		const captchaChallenge = document.getElementById("captcha-challenge");
		const captchaResponse = document.getElementById("captcha-response");
		const msgSuccess = translate("contactSuccess");
		const msgError = translate("contactError");
		const msgPrivacyError = translate("contactErrPrivacyConsent");
		const msgSubmitting = translate("contactSubmitting");
		const msgDefaultSubmit = translate(
			"contactSubmit",
			{},
			txtSubmit?.textContent || "",
		);
		const msgDateError = translate("contactDateError");
		function showMsg(message, isSuccess) {
			if (!msgBox) return;
			msgBox.textContent = message;
			msgBox.className = isSuccess
				? "p-4 rounded-2xl text-sm font-medium mb-6 bg-emerald-50 text-emerald-800 border border-emerald-100"
				: "p-4 rounded-2xl text-sm font-medium mb-6 bg-rose-50 text-rose-800 border border-rose-100";
			window.scrollTo({ top: 0, behavior: "smooth" });
		}
		const urlParams = new URLSearchParams(window.location?.search || "");
		if (urlParams.get("success") === "1") {
			showMsg(msgSuccess, true);
		} else if (urlParams.has("error")) {
			const errorVal = urlParams.get("error");
			showMsg(errorVal ? decodeURIComponent(errorVal) : msgError, false);
		}
		const todayCot = getTodayCotDateString();
		if (checkInInput) {
			checkInInput.min = todayCot;
			checkInInput.addEventListener("change", () => {
				if (!checkOutInput) return;
				if (checkInInput.value) {
					checkOutInput.min = checkInInput.value;
					if (
						checkOutInput.value &&
						checkOutInput.value <= checkInInput.value
					) {
						const nextDay = addCalendarDaysIso(checkInInput.value, 1);
						if (nextDay) {
							checkOutInput.value = nextDay;
						}
					}
				} else {
					checkOutInput.min = todayCot;
				}
			});
		}
		if (checkOutInput) {
			checkOutInput.min = todayCot;
		}
		const captcha = createCaptchaController({
			endpointFile: "contact-processor.php",
			pageConfig,
			labelEl: captchaLabel,
			challengeInput: captchaChallenge,
			responseInput: captchaResponse,
		});
		captcha.load();
		form.addEventListener("submit", async (e) => {
			e.preventDefault();
			if (msgBox) {
				msgBox.className = "hidden";
				msgBox.textContent = "";
			}
			const nameVal = (document.getElementById("name")?.value || "").trim();
			const emailVal = (document.getElementById("email")?.value || "").trim();
			const phoneVal = (
				document.getElementById("phone-number")?.value || ""
			).trim();
			const messageVal = (
				document.getElementById("message")?.value || ""
			).trim();
			const captchaVal = (captchaResponse?.value || "").trim();
			const privacyConsent = document.getElementById("privacy-consent");
			if (!nameVal || !emailVal || !phoneVal || !messageVal || !captchaVal) {
				showMsg(msgError, false);
				trackAnalyticsEvent(
					"Contact Form",
					"Validation Error",
					"validation_error",
				);
				return;
			}
			if (!privacyConsent?.checked) {
				showMsg(msgPrivacyError, false);
				trackAnalyticsEvent(
					"Contact Form",
					"Validation Error",
					"privacy_consent",
				);
				return;
			}
			if (checkInInput?.value && checkOutInput?.value) {
				const stayNights = diffCalendarDays(
					checkInInput.value,
					checkOutInput.value,
				);
				if (stayNights === null || stayNights <= 0) {
					showMsg(msgDateError, false);
					trackAnalyticsEvent(
						"Contact Form",
						"Validation Error",
						"invalid_date_range",
					);
					return;
				}
			}
			const formData = new URLSearchParams(new FormData(form));
			formData.append("lang", resolveLang(pageConfig));
			formData.append("captcha_signature", captcha.getSignature());
			if (btnSubmit) {
				btnSubmit.disabled = true;
				btnSubmit.classList.add("opacity-75", "cursor-not-allowed");
			}
			if (txtSubmit) {
				txtSubmit.textContent = msgSubmitting;
			}
			try {
				const actionUrl = `${resolveApiBase(pageConfig)}contact-processor.php`;
				const response = await fetch(actionUrl, {
					method: "POST",
					body: formData,
					headers: {
						"X-Requested-With": "XMLHttpRequest",
					},
				});
				let result = null;
				try {
					result = await response.json();
				} catch {
					result = null;
				}
				if (response.ok && result?.success) {
					showMsg(msgSuccess, true);
					const hasDates = Boolean(checkInInput?.value && checkOutInput?.value);
					if (hasDates && checkInInput && checkOutInput) {
						const demandSignal = buildInquiryDemandSignal(
							checkInInput.value,
							checkOutInput.value,
						);
						trackAnalyticsEvent(
							"Contact Form",
							"Date Inquiry Submitted",
							demandSignal || void 0,
						);
						trackAnalyticsGoal("CONTACT_DATED");
					} else {
						trackAnalyticsEvent("Contact Form", "General Inquiry Submitted");
						trackAnalyticsGoal("CONTACT_GENERAL");
					}
					form.reset();
					captcha.load();
				} else {
					const rawErr =
						result && typeof (result.error || result.message) === "string"
							? String(result.error || result.message)
							: "";
					showMsg(rawErr || msgError, false);
					trackAnalyticsEvent(
						"Contact Form",
						"Submission Failure",
						classifyContactErrorCode(response, result),
					);
					captcha.load();
				}
			} catch {
				showMsg(msgError, false);
				trackAnalyticsEvent(
					"Contact Form",
					"Submission Error",
					"network_error",
				);
				captcha.load();
			} finally {
				if (btnSubmit) {
					btnSubmit.disabled = false;
					btnSubmit.classList.remove("opacity-75", "cursor-not-allowed");
				}
				if (txtSubmit) {
					txtSubmit.textContent = msgDefaultSubmit;
				}
			}
		});
	});
})();
