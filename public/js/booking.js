(() => {
	// src/constants/shared.ts
	var LANGUAGES = ["en", "es", "fr", "it", "de", "ja"];
	var AIRBNB_URLS = {
		1707: "https://www.airbnb.com/rooms/1500108514798091235",
		1606: "https://www.airbnb.com/rooms/1584825560087571592",
	};
	var PRIVACY_POLICY_VERSION = "2026-11";
	var DEFAULT_PROPERTY_RATES_COP = {
		1707: 45e4,
		1606: 35e4,
	};
	var DEFAULT_MIN_STAY = 2;
	var PROPERTY_CLEANING_FEES_COP = {
		1707: 1e5,
		1606: 8e4,
	};
	var BOOKING_SUCCESS_PATHS = {
		en: "booking-success/",
		es: "booking-success/es.html",
		fr: "booking-success/fr.html",
		it: "booking-success/it.html",
		de: "booking-success/de.html",
		ja: "booking-success/ja.html",
	};
	var BOOKING_PENDING_PATHS = {
		en: "booking-pending/",
		es: "booking-pending/es.html",
		fr: "booking-pending/fr.html",
		it: "booking-pending/it.html",
		de: "booking-pending/de.html",
		ja: "booking-pending/ja.html",
	};
	var CALENDAR_INTERACTIVE_THEMES = {
		1707: {
			bookingInputValSelected: "text-slate-900",
			bookingInputValPlaceholder: "text-slate-300",
			calendarDayText: "text-slate-700",
			calendarDayHoverBg: "hover:bg-slate-100",
			calendarDaySelected: "bg-[#FF5A5F] text-white",
			calendarDayInRange: "bg-[#FF5A5F]/10 text-[#FF5A5F]",
		},
		1606: {
			bookingInputValSelected: "text-stone-900",
			bookingInputValPlaceholder: "text-stone-300",
			calendarDayText: "text-stone-700",
			calendarDayHoverBg: "hover:bg-stone-100",
			calendarDaySelected: "bg-rose-600 text-white",
			calendarDayInRange: "bg-rose-600/10 text-rose-600",
		},
	};

	// src/client/calendar.ts
	var DATE_LOCALE_MAP = {
		en: "en-US",
		es: "es-ES",
		fr: "fr-FR",
		it: "it-IT",
		de: "de-DE",
		ja: "ja-JP",
	};
	function resolveMonthNames(pageConfig, lang) {
		const configured = pageConfig?.calendar?.monthNames;
		if (Array.isArray(configured) && configured.length === 12) {
			return configured;
		}
		const formatter = new Intl.DateTimeFormat(
			DATE_LOCALE_MAP[lang] || "en-US",
			{
				month: "long",
				timeZone: "UTC",
			},
		);
		return Array.from({ length: 12 }, (_, monthIdx) => {
			const raw = formatter.format(new Date(Date.UTC(2026, monthIdx, 15)));
			return raw.charAt(0).toUpperCase() + raw.slice(1);
		});
	}
	function resolveCalendarTheme(propertyId, pageConfig) {
		return (
			pageConfig?.booking?.theme ||
			CALENDAR_INTERACTIVE_THEMES[propertyId] ||
			CALENDAR_INTERACTIVE_THEMES["1707"]
		);
	}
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
	function formatDateIso(date) {
		const y = date.getFullYear();
		const m = String(date.getMonth() + 1).padStart(2, "0");
		const day = String(date.getDate()).padStart(2, "0");
		return `${y}-${m}-${day}`;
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
	function formatLocalizedShortDate(date, lang, emptyLabel) {
		if (!date) {
			return emptyLabel;
		}
		return date.toLocaleDateString(DATE_LOCALE_MAP[lang] || "en-US", {
			month: "short",
			day: "numeric",
			year: "numeric",
		});
	}
	function hasBlockedRangeOverlap(checkIn, candidateCheckOut, blockedDates) {
		const cursor = new Date(checkIn);
		cursor.setDate(cursor.getDate() + 1);
		while (cursor < candidateCheckOut) {
			if (blockedDates.includes(formatDateIso(cursor))) {
				return true;
			}
			cursor.setDate(cursor.getDate() + 1);
		}
		return false;
	}
	function selectCalendarDateRange(state, clickedDate, blockedDates) {
		const { checkIn, checkOut } = state;
		if (!checkIn || (checkIn && checkOut)) {
			return { checkIn: clickedDate, checkOut: null };
		}
		if (clickedDate > checkIn) {
			if (hasBlockedRangeOverlap(checkIn, clickedDate, blockedDates)) {
				return { checkIn: clickedDate, checkOut: null };
			}
			return { checkIn, checkOut: clickedDate };
		}
		return { checkIn: clickedDate, checkOut: null };
	}
	function computeCalendarMonthCells(year, month, options) {
		const {
			today,
			checkIn,
			checkOut,
			blockedDates,
			propertyId = "1707",
			theme = CALENDAR_INTERACTIVE_THEMES[propertyId],
		} = options;
		const normalizedToday = new Date(today);
		normalizedToday.setHours(0, 0, 0, 0);
		const firstDayOffset = new Date(year, month, 1).getDay();
		const daysInMonth = new Date(year, month + 1, 0).getDate();
		const isCheckoutSelectionMode = Boolean(checkIn && !checkOut);
		const checkInDateStr = checkIn ? formatDateIso(checkIn) : null;
		const firstBlockedAfterCheckIn =
			isCheckoutSelectionMode && checkInDateStr
				? blockedDates.toSorted().find((dStr) => dStr > checkInDateStr) || null
				: null;
		const defaultAvailableClass = `bg-white ${theme.calendarDayHoverBg} ${theme.calendarDayText}`;
		const days = [];
		for (let day = 1; day <= daysInMonth; day++) {
			const thisDate = new Date(year, month, day);
			const dateStr = formatDateIso(thisDate);
			const isPast = thisDate < normalizedToday;
			const isBlocked = blockedDates.includes(dateStr);
			const isCheckIn = Boolean(
				checkIn && thisDate.getTime() === checkIn.getTime(),
			);
			const isCheckOut = Boolean(
				checkOut && thisDate.getTime() === checkOut.getTime(),
			);
			const isBetween = Boolean(
				checkIn && checkOut && thisDate > checkIn && thisDate < checkOut,
			);
			const isTurnoverCheckoutCandidate = Boolean(
				isCheckoutSelectionMode &&
					firstBlockedAfterCheckIn &&
					dateStr === firstBlockedAfterCheckIn,
			);
			const isBeyondFirstBlocked = Boolean(
				isCheckoutSelectionMode &&
					firstBlockedAfterCheckIn &&
					dateStr > firstBlockedAfterCheckIn,
			);
			const isUnavailableBooked = Boolean(
				!isPast && isBlocked && !isTurnoverCheckoutCandidate && !isCheckOut,
			);
			const isNativeDisabled = Boolean(
				isPast ||
					(isBeyondFirstBlocked && !isBlocked) ||
					(isBlocked && isCheckOut),
			);
			let bgClass = defaultAvailableClass;
			if (isPast) {
				bgClass = "bg-transparent text-slate-300 cursor-not-allowed";
			} else if (isCheckIn || isCheckOut) {
				bgClass = `${theme.calendarDaySelected} font-medium`;
			} else if (isTurnoverCheckoutCandidate) {
				bgClass = defaultAvailableClass;
			} else if (isBlocked) {
				bgClass =
					"bg-slate-50 text-slate-300 cursor-not-allowed line-through relative after:content-[''] after:absolute after:w-full after:h-[1px] after:bg-slate-300 after:rotate-[-45deg]";
			} else if (isBeyondFirstBlocked) {
				bgClass = "bg-transparent text-slate-300 cursor-not-allowed";
			} else if (isBetween) {
				bgClass = `${theme.calendarDayInRange} font-medium`;
			}
			days.push({
				day,
				date: thisDate,
				dateStr,
				isPast,
				isBlocked,
				isCheckIn,
				isCheckOut,
				isBetween,
				isTurnoverCheckoutCandidate,
				isBeyondFirstBlocked,
				isUnavailableBooked,
				isNativeDisabled,
				bgClass,
			});
		}
		return { firstDayOffset, days };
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

	// src/client/quote.ts
	function extractSeasonalTiers(payload) {
		if (Array.isArray(payload)) {
			return payload;
		}
		if (payload && typeof payload === "object") {
			const record = payload;
			if (Array.isArray(record.tiers)) {
				return record.tiers;
			}
			if (
				record.data &&
				typeof record.data === "object" &&
				Array.isArray(record.data.tiers)
			) {
				return record.data.tiers;
			}
		}
		return [];
	}
	function calculateFallbackStayQuote(start, end, options) {
		const { propertyId, pricesData, bookingConfig } = options;
		const defaultNightlyRate =
			typeof bookingConfig?.defaultNightlyRateCop === "number" &&
			Number.isFinite(bookingConfig.defaultNightlyRateCop) &&
			bookingConfig.defaultNightlyRateCop > 0
				? bookingConfig.defaultNightlyRateCop
				: DEFAULT_PROPERTY_RATES_COP[propertyId];
		const cleaningFee =
			typeof bookingConfig?.cleaningFeeCop === "number" &&
			Number.isFinite(bookingConfig.cleaningFeeCop) &&
			bookingConfig.cleaningFeeCop >= 0
				? bookingConfig.cleaningFeeCop
				: PROPERTY_CLEANING_FEES_COP[propertyId];
		const baseMinStay =
			typeof bookingConfig?.defaultMinStay === "number" &&
			Number.isFinite(bookingConfig.defaultMinStay) &&
			bookingConfig.defaultMinStay >= 1
				? Math.round(bookingConfig.defaultMinStay)
				: DEFAULT_MIN_STAY;
		const current = new Date(start);
		const endLimit = new Date(end);
		let nights = 0;
		let accommodationTotal = 0;
		let maxMinStay = baseMinStay;
		while (current < endLimit) {
			nights++;
			const dateStr = formatDateIso(current);
			const tier = pricesData.find(
				(p) =>
					p.property_id === propertyId &&
					dateStr >= p.start_date &&
					dateStr <= p.end_date,
			);
			const rate = tier
				? Number.parseFloat(String(tier.nightly_rate_cop))
				: defaultNightlyRate;
			const tierMinStay = tier
				? Number.parseInt(
						String(tier.minimum_stay ?? tier.min_stay ?? baseMinStay),
						10,
					)
				: baseMinStay;
			if (!Number.isNaN(tierMinStay) && tierMinStay > maxMinStay) {
				maxMinStay = tierMinStay;
			}
			accommodationTotal += Number.isFinite(rate) ? rate : defaultNightlyRate;
			current.setDate(current.getDate() + 1);
		}
		const totalCOP = accommodationTotal + cleaningFee;
		const isValid = nights >= maxMinStay;
		return {
			nights,
			accommodationTotal,
			cleaningFee,
			totalCOP,
			minimumStayRequired: maxMinStay,
			isValid,
			violationReason: isValid ? null : "min_stay",
			source: "fallback",
		};
	}
	function normalizeAuthoritativeQuotePayload(result) {
		if (!result || typeof result !== "object") {
			return null;
		}
		const root = result;
		const data =
			root.success && root.data && typeof root.data === "object"
				? root.data
				: typeof root.total_cop === "number"
					? root
					: null;
		if (!data || typeof data.total_cop !== "number") {
			return null;
		}
		return {
			nights: Number(data.nights_count ?? data.nightsCount ?? 0),
			accommodationTotal: Number(
				data.accommodation_total_cop ?? data.accommodationTotalCop ?? 0,
			),
			cleaningFee: Number(data.cleaning_fee_cop ?? data.cleaningFeeCop ?? 0),
			totalCOP: Number(data.total_cop ?? data.totalCop ?? 0),
			minimumStayRequired: Number(
				data.minimum_stay_required ??
					data.minimumStayRequired ??
					DEFAULT_MIN_STAY,
			),
			isValid:
				data.is_valid !== void 0
					? Boolean(data.is_valid)
					: data.isValid !== void 0
						? Boolean(data.isValid)
						: true,
			violationReason:
				typeof data.violation_reason === "string"
					? data.violation_reason
					: typeof data.violationReason === "string"
						? data.violationReason
						: null,
			source: "authoritative",
		};
	}
	var LANG_TO_CURRENCY = {
		en: "USD",
		es: "USD",
		fr: "EUR",
		de: "EUR",
		it: "EUR",
		ja: "JPY",
	};
	function formatConvertedReferenceCurrency(totalCOP, lang, exchangeRates) {
		if (!exchangeRates || typeof exchangeRates !== "object") {
			return null;
		}
		const targetCurrency = LANG_TO_CURRENCY[lang] || "USD";
		const rate = exchangeRates[targetCurrency];
		if (typeof rate !== "number" || !Number.isFinite(rate) || rate <= 0) {
			return null;
		}
		const converted = totalCOP * rate;
		let formatted = "";
		if (targetCurrency === "JPY") {
			formatted = new Intl.NumberFormat("ja-JP", {
				style: "currency",
				currency: "JPY",
			}).format(converted);
		} else if (targetCurrency === "EUR") {
			formatted = new Intl.NumberFormat("fr-FR", {
				style: "currency",
				currency: "EUR",
			}).format(converted);
		} else {
			formatted = new Intl.NumberFormat("en-US", {
				style: "currency",
				currency: "USD",
			}).format(converted);
		}
		return `${formatted} ${targetCurrency}`;
	}
	function resolveAuthoritativeTotalCop(
		explicitAmount,
		lastQuoteDetails,
		hiddenInputValue,
	) {
		if (
			typeof explicitAmount === "number" &&
			Number.isFinite(explicitAmount) &&
			explicitAmount >= 0
		) {
			return Math.round(explicitAmount);
		}
		if (
			lastQuoteDetails &&
			typeof lastQuoteDetails.totalCOP === "number" &&
			Number.isFinite(lastQuoteDetails.totalCOP) &&
			lastQuoteDetails.totalCOP >= 0
		) {
			return Math.round(lastQuoteDetails.totalCOP);
		}
		if (hiddenInputValue) {
			const parsed = Number.parseFloat(hiddenInputValue);
			if (Number.isFinite(parsed) && parsed >= 0) {
				return Math.round(parsed);
			}
		}
		return void 0;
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
	function resolveBookingRedirectPrefix(pageConfig) {
		if (pageConfig?.assetPrefix === "./") return "./";
		if (pageConfig?.assetPrefix === "/") return "/";
		return "../";
	}
	function resolveBookingResultUrl(kind, pageConfig, lang, queryParams) {
		const safeLang =
			matchSupportedLang(lang) ?? matchSupportedLang(pageConfig?.lang) ?? "en";
		const routeMap =
			kind === "bookingSuccess" ? BOOKING_SUCCESS_PATHS : BOOKING_PENDING_PATHS;
		const configuredRoute =
			pageConfig?.lang === safeLang ? pageConfig?.routes?.[kind] : void 0;
		const relativePage = pickAllowedRoute(routeMap, configuredRoute, safeLang);
		const prefix = resolveBookingRedirectPrefix(pageConfig);
		const search = new URLSearchParams(queryParams).toString();
		return `${prefix}${relativePage}${search ? `?${search}` : ""}`;
	}

	// src/client/telemetry.ts
	var ANALYTICS_MACHINE_CODE_RE = /^[a-z0-9][a-z0-9_-]{1,63}$/i;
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
	function advanceAnalyticsFunnelStage(stage) {
		const analytics = getAnalyticsFacade();
		if (analytics && typeof analytics.advanceFunnelStage === "function") {
			return analytics.advanceFunnelStage(stage);
		}
		return false;
	}
	function resolvePagePropertyId(pageConfig, defaultPropertyId = "1707") {
		const analytics = getAnalyticsFacade();
		if (analytics && typeof analytics.getContext === "function") {
			const ctxProperty = analytics.getContext().propertyId;
			if (ctxProperty === "1707" || ctxProperty === "1606") {
				return ctxProperty;
			}
		}
		const cfg =
			pageConfig && typeof pageConfig === "object"
				? pageConfig
				: readPageConfig();
		const bookingProp = cfg.booking?.propertyId;
		if (bookingProp === "1707" || bookingProp === "1606") {
			return bookingProp;
		}
		const cfgProperty = cfg.analytics?.propertyId;
		if (cfgProperty === "1707" || cfgProperty === "1606") {
			return cfgProperty;
		}
		const pathname =
			typeof window !== "undefined" ? window.location?.pathname || "" : "";
		if (pathname.includes("1606")) return "1606";
		if (pathname.includes("1707")) return "1707";
		return defaultPropertyId;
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
	function normalizeKnownServerCode(rawCode) {
		if (typeof rawCode !== "string") return null;
		const trimmed = rawCode.trim();
		if (!ANALYTICS_MACHINE_CODE_RE.test(trimmed)) return null;
		const slug = sanitizeAnalyticsSlug(trimmed, "");
		if (!slug) return null;
		if (slug.includes("captcha")) return "captcha_error";
		if (slug.includes("privacy") || slug.includes("consent")) {
			return "privacy_consent";
		}
		if (
			slug.includes("conflict") ||
			slug.includes("overlap") ||
			slug === "dates_unavailable"
		) {
			return "date_conflict";
		}
		if (slug.includes("rate_limit") || slug === "too_many_requests") {
			return "rate_limited";
		}
		if (slug.includes("min_stay") || slug.includes("minimum_stay")) {
			return "min_stay_error";
		}
		return slug;
	}
	function classifyHoldFailureCode(response, result) {
		const structuredCode = result
			? normalizeKnownServerCode(result.error_code || result.code || "")
			: null;
		if (structuredCode) return structuredCode;
		const status =
			response && typeof response.status === "number" ? response.status : 0;
		if (status === 409) return "date_conflict";
		if (status === 429) return "rate_limited";
		if (status === 422) return "min_stay_error";
		if (status >= 500) return "server_error";
		const localizedClass = classifyLocalizedErrorReason(
			result ? result.error || result.message || "" : "",
		);
		if (localizedClass) return localizedClass;
		return "validation_error";
	}
	function classifyPaymentFailureCode(response, result) {
		if (result && typeof result === "object") {
			if (
				typeof result.status_detail === "string" &&
				ANALYTICS_MACHINE_CODE_RE.test(result.status_detail.trim())
			) {
				return sanitizeAnalyticsSlug(result.status_detail, "payment_declined");
			}
			const structuredCode = normalizeKnownServerCode(
				result.error_code || result.code || "",
			);
			if (structuredCode) return structuredCode;
			if (result.status === "rejected") {
				return "payment_declined";
			}
		}
		const status =
			response && typeof response.status === "number" ? response.status : 0;
		if (status === 409) return "date_conflict";
		if (status === 429) return "rate_limited";
		if (status === 422) return "min_stay_error";
		if (status >= 500) return "server_error";
		const localizedClass = classifyLocalizedErrorReason(
			result ? result.error || result.message || "" : "",
		);
		if (localizedClass) return localizedClass;
		return "payment_declined";
	}
	function classifyBrickErrorCode(error) {
		if (error && typeof error === "object") {
			const record = error;
			const candidate =
				typeof record.cause === "string"
					? record.cause.trim()
					: typeof record.code === "string"
						? record.code.trim()
						: "";
			if (candidate && ANALYTICS_MACHINE_CODE_RE.test(candidate)) {
				return sanitizeAnalyticsSlug(candidate, "brick_init_error");
			}
		}
		return "brick_init_error";
	}
	function normalizePaymentMethod(selectedPaymentMethod, formData) {
		const rawSelected =
			typeof selectedPaymentMethod === "string"
				? selectedPaymentMethod.trim().toLowerCase()
				: "";
		const rawFormMethod =
			formData && typeof formData.payment_method_id === "string"
				? formData.payment_method_id.trim().toLowerCase()
				: "";
		if (rawSelected === "pse" || rawFormMethod === "pse") return "pse";
		if (rawSelected === "efecty" || rawFormMethod === "efecty") return "efecty";
		if (rawSelected === "credit_card") return "credit_card";
		if (rawSelected === "debit_card") return "debit_card";
		if (rawSelected === "bank_transfer") {
			return rawFormMethod && ANALYTICS_MACHINE_CODE_RE.test(rawFormMethod)
				? sanitizeAnalyticsSlug(rawFormMethod, "bank_transfer")
				: "bank_transfer";
		}
		if (rawSelected === "ticket") {
			return rawFormMethod && ANALYTICS_MACHINE_CODE_RE.test(rawFormMethod)
				? sanitizeAnalyticsSlug(rawFormMethod, "ticket")
				: "ticket";
		}
		const candidate = rawSelected || rawFormMethod;
		if (candidate && ANALYTICS_MACHINE_CODE_RE.test(candidate)) {
			return sanitizeAnalyticsSlug(candidate, "unknown");
		}
		return "unknown";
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
	function buildSafeAirbnbBookingUrl(rawUrl, checkInDate, checkOutDate) {
		if (typeof rawUrl !== "string" || !rawUrl.trim()) {
			return null;
		}
		try {
			const parsed = new URL(rawUrl.trim());
			const host = parsed.hostname.toLowerCase();
			if (
				parsed.protocol !== "https:" ||
				(host !== "airbnb.com" && !host.endsWith(".airbnb.com"))
			) {
				return null;
			}
			const safePath = parsed.pathname.replace(/[^A-Za-z0-9\-._~/]/g, "");
			const params = new URLSearchParams({
				check_in: String(checkInDate),
				check_out: String(checkOutDate),
			});
			return `https://${host}${safePath}?${params.toString()}`;
		} catch {
			return null;
		}
	}

	// src/client/entries/booking.ts
	document.addEventListener("DOMContentLoaded", () => {
		const widget = document.getElementById("calendar-widget");
		if (!widget) return;
		const pageConfig = readPageConfig();
		const lang = resolveLang(pageConfig);
		const monthNames = resolveMonthNames(pageConfig, lang);
		const propertyId = resolvePagePropertyId(pageConfig);
		const bookingConfig = pageConfig.booking || {};
		const calendarTheme = resolveCalendarTheme(propertyId, pageConfig);
		const currentDate = /* @__PURE__ */ new Date();
		let checkIn = null;
		let checkOut = null;
		let blockedDates = [];
		const btnPrev = document.getElementById("btn-prev-month");
		const btnNext = document.getElementById("btn-next-month");
		const monthLabel = document.getElementById("month-label");
		const grid = document.getElementById("calendar-grid");
		const dpIn = document.getElementById("check-in-display");
		const dpOut = document.getElementById("check-out-display");
		const btnBook = document.getElementById("btn-book");
		const btnBookText = document.getElementById("btn-book-text");
		const airbnbUrl = bookingConfig.airbnbUrl || AIRBNB_URLS[propertyId];
		const txtReady = translate(
			"bookBtnReady",
			{},
			btnBookText?.textContent || "",
		);
		const txtAddDate = translate("addDate", {}, dpIn?.textContent || "");
		let pricesData = [];
		let exchangeRates = null;
		let activeQuoteRequestId = 0;
		let lastQuoteDetails = null;
		let lastTrackedQuoteKey = null;
		let bookingPaymentToken = "";
		const bookingCaptchaLabel = document.getElementById(
			"booking-captcha-label",
		);
		const bookingCaptchaChallenge = document.getElementById(
			"booking-captcha-challenge",
		);
		const bookingCaptchaResponse = document.getElementById(
			"booking-captcha-response",
		);
		const bookingCaptcha = createCaptchaController({
			endpointFile: "book-request.php",
			pageConfig,
			labelEl: bookingCaptchaLabel,
			challengeInput: bookingCaptchaChallenge,
			responseInput: bookingCaptchaResponse,
			onReset: () => {
				bookingPaymentToken = "";
			},
		});
		if (bookingCaptchaLabel) {
			bookingCaptcha.load();
		}
		async function fetchBlockedDates() {
			try {
				const availBase = resolveApiBase(pageConfig);
				const response = await fetch(
					`${availBase}availability.php?property=${propertyId}`,
				);
				if (response.ok) {
					const payload = await response.json();
					if (Array.isArray(payload)) {
						blockedDates = payload.map(String);
					}
					renderCalendar();
				}
			} catch (err) {
				console.error(
					"Error retrieving live Airbnb calendar blocked dates:",
					err,
				);
			}
		}
		function renderCalendar() {
			if (!grid || !monthLabel) return;
			const year = currentDate.getFullYear();
			const month = currentDate.getMonth();
			const monthName = monthNames[month] || "";
			monthLabel.textContent = `${monthName} ${year}`;
			const { firstDayOffset, days } = computeCalendarMonthCells(year, month, {
				today: /* @__PURE__ */ new Date(),
				checkIn,
				checkOut,
				blockedDates,
				propertyId,
				theme: calendarTheme,
			});
			const cellNodes = [];
			for (let i = 0; i < firstDayOffset; i++) {
				const empty = document.createElement("div");
				empty.className = "w-8 h-8 md:w-10 md:h-10";
				cellNodes.push(empty);
			}
			const bookedTitle = translate("calendarBookedTitle");
			for (const cell of days) {
				const btn = document.createElement("button");
				btn.type = "button";
				btn.className = `calendar-day w-8 h-8 md:w-10 md:h-10 rounded-full flex items-center justify-center text-sm transition-all relative overflow-hidden ${cell.bgClass}`;
				btn.textContent = String(cell.day);
				btn.disabled = cell.isNativeDisabled;
				btn.setAttribute("data-date", cell.dateStr);
				if (cell.isUnavailableBooked) {
					btn.setAttribute("aria-disabled", "true");
					btn.setAttribute("title", bookedTitle);
					btn.setAttribute(
						"aria-label",
						translate("calendarBookedAriaLabel", {
							day: cell.day,
							month: monthName,
						}),
					);
					btn.addEventListener("click", (e) => {
						if (e && typeof e.preventDefault === "function") {
							e.preventDefault();
						}
						const clickedMonth = formatYearMonth(cell.date);
						if (clickedMonth) {
							trackAnalyticsEvent(
								"Demand",
								"Unavailable Date Clicked",
								`${propertyId}:${clickedMonth}`,
							);
						}
					});
				} else if (!cell.isNativeDisabled) {
					btn.addEventListener("click", () => {
						const nextSelection = selectCalendarDateRange(
							{ checkIn, checkOut },
							cell.date,
							blockedDates,
						);
						checkIn = nextSelection.checkIn;
						checkOut = nextSelection.checkOut;
						renderCalendar();
						updateBookingDisplay();
					});
				}
				cellNodes.push(btn);
			}
			if (typeof grid.replaceChildren === "function") {
				grid.replaceChildren(...cellNodes);
			} else {
				grid.innerHTML = "";
				for (const node of cellNodes) {
					grid.appendChild(node);
				}
			}
		}
		function trackQuoteDemandSignal(start, end, details) {
			const checkInStr = formatDateIso(start);
			const checkOutStr = formatDateIso(end);
			const checkInMonth = formatYearMonth(start);
			const nightsCount =
				typeof details.nights === "number" && details.nights > 0
					? Math.round(details.nights)
					: diffCalendarDays(start, end);
			const stayLengthBucket = getStayLengthBucket(nightsCount);
			if (!checkInMonth || !stayLengthBucket) {
				return;
			}
			const isMinStayBlocked = details.isValid === false;
			const outcomeKey = isMinStayBlocked
				? "min_stay_blocked"
				: "quote_generated";
			const dedupeKey = `${propertyId}|${checkInStr}|${checkOutStr}|${outcomeKey}`;
			if (dedupeKey === lastTrackedQuoteKey) {
				return;
			}
			lastTrackedQuoteKey = dedupeKey;
			if (isMinStayBlocked) {
				const minStayRequired =
					typeof details.minimumStayRequired === "number" &&
					Number.isFinite(details.minimumStayRequired) &&
					details.minimumStayRequired > 0
						? Math.round(details.minimumStayRequired)
						: DEFAULT_MIN_STAY;
				trackAnalyticsEvent(
					"Demand",
					"min_stay_blocked",
					`${propertyId}:${checkInMonth}:${stayLengthBucket}:min_${minStayRequired}n`,
				);
				return;
			}
			advanceAnalyticsFunnelStage("quote_generated");
			const leadTimeBucket = getLeadTimeBucket(start);
			if (!leadTimeBucket) {
				return;
			}
			const quoteSource =
				details.source === "authoritative" ? "authoritative" : "fallback";
			const roundedTotalCop = Math.round(Number(details.totalCOP));
			const copEventValue =
				Number.isFinite(roundedTotalCop) && roundedTotalCop >= 0
					? roundedTotalCop
					: void 0;
			trackAnalyticsEvent(
				"Demand",
				"Quote Generated",
				`${propertyId}:${checkInMonth}:${leadTimeBucket}:${stayLengthBucket}:${quoteSource}`,
				copEventValue,
			);
		}
		async function fetchPrices() {
			try {
				const prefix = pageConfig.assetPrefix || "/";
				const normalizedPrefix = prefix.endsWith("/") ? prefix : `${prefix}/`;
				const response = await fetch(`${normalizedPrefix}cache/prices.json`);
				if (response.ok) {
					const payload = await response.json();
					pricesData = extractSeasonalTiers(payload);
					if (
						checkIn &&
						checkOut &&
						lastQuoteDetails &&
						lastQuoteDetails.source === "fallback"
					) {
						const fallbackDetails = calculateFallbackStayQuote(
							checkIn,
							checkOut,
							{
								propertyId,
								pricesData,
								bookingConfig,
							},
						);
						lastQuoteDetails = fallbackDetails;
						renderQuoteDetails(fallbackDetails);
					}
				}
			} catch (err) {
				console.error("Error fetching seasonal prices:", err);
			}
		}
		async function fetchExchangeRates() {
			try {
				const cachedRates =
					typeof localStorage !== "undefined"
						? localStorage.getItem("cop_exchange_rates")
						: null;
				const cachedTime =
					typeof localStorage !== "undefined"
						? localStorage.getItem("cop_exchange_rates_time")
						: null;
				if (
					cachedRates &&
					cachedTime &&
					Date.now() - Number.parseInt(cachedTime, 10) < 36e5
				) {
					exchangeRates = JSON.parse(cachedRates);
					return;
				}
				const response = await fetch("https://open.er-api.com/v6/latest/COP");
				if (response.ok) {
					const data = await response.json();
					if (data?.rates) {
						exchangeRates = data.rates;
						if (typeof localStorage !== "undefined") {
							localStorage.setItem(
								"cop_exchange_rates",
								JSON.stringify(data.rates),
							);
							localStorage.setItem(
								"cop_exchange_rates_time",
								Date.now().toString(),
							);
						}
						if (checkIn && checkOut) {
							if (lastQuoteDetails) {
								renderQuoteDetails(lastQuoteDetails);
							} else {
								updateBookingDisplay();
							}
						}
					}
				}
			} catch (err) {
				console.error("Error fetching currency exchange rates:", err);
			}
		}
		fetchPrices();
		fetchExchangeRates();
		function setAirbnbButtonDisabled(disabled) {
			if (!btnBook) return;
			if (disabled) {
				btnBook.removeAttribute("href");
				btnBook.setAttribute("aria-disabled", "true");
				btnBook.setAttribute("tabindex", "-1");
				btnBook.classList.add(
					"opacity-50",
					"cursor-not-allowed",
					"pointer-events-none",
				);
				btnBook.classList.remove("hover:scale-[1.02]");
			} else {
				btnBook.setAttribute("aria-disabled", "false");
				btnBook.removeAttribute("tabindex");
				btnBook.classList.remove(
					"opacity-50",
					"cursor-not-allowed",
					"pointer-events-none",
				);
				btnBook.classList.add("hover:scale-[1.02]");
			}
			if (btnBookText && txtReady) {
				btnBookText.textContent = txtReady;
			}
		}
		function renderQuoteDetails(details) {
			const breakdownCard = document.getElementById("price-breakdown-card");
			const directForm = document.getElementById("direct-booking-form");
			const minStayWarning = document.getElementById("min-stay-warning");
			const btnSubmit = document.getElementById("btn-direct-submit");
			const formCheckIn = document.getElementById("form-check-in-date");
			const formCheckOut = document.getElementById("form-check-out-date");
			const formTotalPrice = document.getElementById("form-total-price-cop");
			if (formCheckIn && checkIn) formCheckIn.value = formatDateIso(checkIn);
			if (formCheckOut && checkOut)
				formCheckOut.value = formatDateIso(checkOut);
			if (formTotalPrice) formTotalPrice.value = String(details.totalCOP);
			const accommodationValue = document.getElementById(
				"rate-breakdown-value",
			);
			const cleaningValue = document.getElementById("cleaning-fee-value");
			const totalValue = document.getElementById("total-cop-value");
			const copFormatter = new Intl.NumberFormat("es-CO", {
				style: "currency",
				currency: "COP",
				maximumFractionDigits: 0,
			});
			if (accommodationValue) {
				const nightsText = translate(
					"dbNightsFormat",
					{ nights: details.nights },
					"",
				);
				accommodationValue.textContent =
					copFormatter.format(details.accommodationTotal) +
					(nightsText ? ` ${nightsText}` : "");
			}
			if (cleaningValue) {
				cleaningValue.textContent = copFormatter.format(details.cleaningFee);
			}
			if (totalValue) {
				totalValue.textContent = `${copFormatter.format(details.totalCOP)} COP`;
			}
			const currencyBox = document.getElementById("converted-currency-box");
			const currencyValue = document.getElementById("converted-currency-value");
			if (currencyBox && currencyValue && exchangeRates) {
				const convertedText = formatConvertedReferenceCurrency(
					details.totalCOP,
					lang,
					exchangeRates,
				);
				if (convertedText) {
					currencyValue.textContent = convertedText;
					currencyBox.classList.remove("hidden");
				} else {
					currencyBox.classList.add("hidden");
				}
			}
			if (breakdownCard) breakdownCard.classList.remove("hidden");
			if (details.isValid === false) {
				if (minStayWarning) {
					const minStayVal = details.minimumStayRequired || DEFAULT_MIN_STAY;
					minStayWarning.textContent = translate(
						"dbMinStayNotice",
						{ minStay: minStayVal },
						"",
					);
					minStayWarning.classList.remove("hidden");
				}
				if (directForm) directForm.classList.add("hidden");
				if (btnSubmit) btnSubmit.disabled = true;
				setAirbnbButtonDisabled(true);
			} else {
				if (minStayWarning) {
					minStayWarning.classList.add("hidden");
					minStayWarning.textContent = "";
				}
				if (btnBook && checkIn && checkOut) {
					const safeAirbnbHref = buildSafeAirbnbBookingUrl(
						airbnbUrl,
						formatDateIso(checkIn),
						formatDateIso(checkOut),
					);
					if (safeAirbnbHref) {
						btnBook.setAttribute("href", safeAirbnbHref);
					}
				}
				setAirbnbButtonDisabled(false);
				if (btnSubmit) btnSubmit.disabled = false;
				if (directForm) {
					directForm.classList.remove("hidden");
					loadMercadoPagoSDK().catch((err) =>
						console.warn("Background SDK load error:", err),
					);
				}
			}
			if (checkIn && checkOut) {
				trackQuoteDemandSignal(checkIn, checkOut, details);
			}
		}
		async function fetchAuthoritativeQuote(start, end) {
			const requestId = ++activeQuoteRequestId;
			const checkInStr = formatDateIso(start);
			const checkOutStr = formatDateIso(end);
			if (typeof fetch !== "function") {
				const fallbackDetails = calculateFallbackStayQuote(start, end, {
					propertyId,
					pricesData,
					bookingConfig,
				});
				lastQuoteDetails = fallbackDetails;
				renderQuoteDetails(fallbackDetails);
				return;
			}
			try {
				const quoteBase = resolveApiBase(pageConfig);
				const url = `${quoteBase}quote.php?property_id=${encodeURIComponent(propertyId)}&check_in=${encodeURIComponent(checkInStr)}&check_out=${encodeURIComponent(checkOutStr)}`;
				const response = await fetch(url);
				if (requestId !== activeQuoteRequestId || !checkIn || !checkOut) return;
				if (response?.ok) {
					const result = await response.json();
					if (requestId !== activeQuoteRequestId || !checkIn || !checkOut)
						return;
					const authoritativeDetails =
						normalizeAuthoritativeQuotePayload(result);
					if (authoritativeDetails) {
						lastQuoteDetails = authoritativeDetails;
						renderQuoteDetails(authoritativeDetails);
						return;
					}
				}
				const fallbackDetails = calculateFallbackStayQuote(start, end, {
					propertyId,
					pricesData,
					bookingConfig,
				});
				lastQuoteDetails = fallbackDetails;
				renderQuoteDetails(fallbackDetails);
			} catch (err) {
				console.error("Error fetching authoritative quote:", err);
				if (requestId === activeQuoteRequestId && checkIn && checkOut) {
					const fallbackDetails = calculateFallbackStayQuote(start, end, {
						propertyId,
						pricesData,
						bookingConfig,
					});
					lastQuoteDetails = fallbackDetails;
					renderQuoteDetails(fallbackDetails);
				}
			}
		}
		function updateBookingDisplay() {
			const selectedClass = calendarTheme.bookingInputValSelected;
			const placeholderClass = calendarTheme.bookingInputValPlaceholder;
			if (dpIn) {
				dpIn.textContent = formatLocalizedShortDate(checkIn, lang, txtAddDate);
				dpIn.className = `font-semibold text-lg ${checkIn ? selectedClass : placeholderClass}`;
			}
			if (dpOut) {
				dpOut.textContent = formatLocalizedShortDate(
					checkOut,
					lang,
					txtAddDate,
				);
				dpOut.className = `font-semibold text-lg ${checkOut ? selectedClass : placeholderClass}`;
			}
			const breakdownCard = document.getElementById("price-breakdown-card");
			const directForm = document.getElementById("direct-booking-form");
			const minStayWarning = document.getElementById("min-stay-warning");
			if (checkIn && checkOut) {
				const formCheckIn = document.getElementById("form-check-in-date");
				const formCheckOut = document.getElementById("form-check-out-date");
				if (formCheckIn) formCheckIn.value = formatDateIso(checkIn);
				if (formCheckOut) formCheckOut.value = formatDateIso(checkOut);
				fetchAuthoritativeQuote(checkIn, checkOut);
			} else {
				activeQuoteRequestId++;
				lastQuoteDetails = null;
				lastTrackedQuoteKey = null;
				if (minStayWarning) {
					minStayWarning.classList.add("hidden");
					minStayWarning.textContent = "";
				}
				setAirbnbButtonDisabled(true);
				if (breakdownCard) breakdownCard.classList.add("hidden");
				if (directForm) directForm.classList.add("hidden");
			}
		}
		let mpInstance = null;
		let paymentBrickController = null;
		function loadMercadoPagoSDK() {
			return new Promise((resolve, reject) => {
				if (window.MercadoPago) {
					resolve();
					return;
				}
				const existing =
					typeof document.querySelector === "function"
						? document.querySelector(
								'script[src="https://sdk.mercadopago.com/js/v2"]',
							)
						: null;
				if (existing) {
					existing.addEventListener("load", () => resolve());
					existing.addEventListener("error", () =>
						reject(new Error("Failed to load MercadoPago SDK")),
					);
					return;
				}
				const script = document.createElement("script");
				script.src = "https://sdk.mercadopago.com/js/v2";
				script.async = true;
				script.onload = () => {
					if (window.MercadoPago) {
						resolve();
					} else {
						reject(
							new Error(
								"MercadoPago SDK loaded but window.MercadoPago is missing",
							),
						);
					}
				};
				script.onerror = () => {
					reject(new Error("Failed to load MercadoPago SDK"));
				};
				document.head.appendChild(script);
			});
		}
		async function initPaymentBrick(
			publicKey,
			totalAmount,
			reservationUid,
			guestEmail,
			guestName,
		) {
			if (!window.MercadoPago) {
				try {
					await loadMercadoPagoSDK();
				} catch (err) {
					console.error("Failed to load MercadoPago SDK:", err);
					trackAnalyticsEvent(
						"Booking Funnel",
						"Payment Brick Error",
						"sdk_load_error",
					);
					const msgBox = document.getElementById("booking-form-message");
					if (msgBox) {
						msgBox.textContent = translate("dbGatewayError");
						msgBox.className =
							"p-3 rounded-xl text-sm font-semibold mb-4 bg-red-50 text-red-800 border border-red-200 block";
					}
					const btnSubmit = document.getElementById("btn-direct-submit");
					const btnSubmitText = document.getElementById(
						"btn-direct-submit-text",
					);
					const msgSubmitDefault = translate(
						"dbSubmit",
						{},
						btnSubmitText?.textContent || "",
					);
					if (btnSubmit) btnSubmit.disabled = false;
					if (btnSubmitText && msgSubmitDefault) {
						btnSubmitText.textContent = msgSubmitDefault;
					}
					return;
				}
			}
			const brickPropertyId = resolvePagePropertyId(pageConfig);
			try {
				if (!mpInstance && window.MercadoPago) {
					mpInstance = new window.MercadoPago(publicKey, { locale: "es-CO" });
				}
				if (!mpInstance) return;
				if (paymentBrickController) {
					try {
						await paymentBrickController.unmount();
					} catch (unmountErr) {
						console.warn(
							"Unmount failed or container already empty:",
							unmountErr,
						);
					}
				}
				const bricksBuilder = mpInstance.bricks();
				const container = document.getElementById("payment-brick-container");
				if (container) {
					container.classList.remove("hidden");
				}
				paymentBrickController = await bricksBuilder.create(
					"payment",
					"payment-brick-container",
					{
						initialization: {
							amount: totalAmount,
							payer: {
								email: guestEmail,
								firstName: guestName.split(" ")[0] || "",
								lastName: guestName.split(" ").slice(1).join(" ") || "",
							},
						},
						customization: {
							visual: {
								style: {
									theme: "default",
									customVariables: {
										borderRadiusStyle: "16px",
										colorPrimary: "#10b981",
									},
								},
							},
							paymentMethods: {
								creditCard: "all",
								debitCard: "all",
								bankTransfer: ["pse"],
								ticket: ["efecty"],
								maxInstallments: 12,
							},
						},
						callbacks: {
							onReady: () => {
								advanceAnalyticsFunnelStage("payment_brick_ready");
								trackAnalyticsEvent(
									"Booking Funnel",
									"Payment Brick Ready",
									brickPropertyId,
								);
								const btnSubmit = document.getElementById("btn-direct-submit");
								if (btnSubmit) btnSubmit.style.display = "none";
							},
							onSubmit: ({ selectedPaymentMethod, formData }) =>
								processBricksPayment({
									selectedPaymentMethod,
									formData,
									reservationUid,
									guestEmail,
									guestName,
									propertyId: brickPropertyId,
									authoritativeTotalAmount: totalAmount,
								}),
							onError: (error) => {
								console.error("Payment Brick initialization error:", error);
								trackAnalyticsEvent(
									"Booking Funnel",
									"Payment Brick Error",
									classifyBrickErrorCode(error),
								);
							},
						},
					},
				);
			} catch (brickErr) {
				console.error("Error creating Payment Brick:", brickErr);
				trackAnalyticsEvent(
					"Booking Funnel",
					"Payment Brick Error",
					classifyBrickErrorCode(brickErr),
				);
			}
		}
		async function processBricksPayment(ctx) {
			const {
				selectedPaymentMethod,
				formData,
				reservationUid,
				guestEmail,
				guestName,
				propertyId: propId,
				authoritativeTotalAmount,
			} = ctx;
			const paymentMethod = normalizePaymentMethod(
				selectedPaymentMethod,
				formData,
			);
			advanceAnalyticsFunnelStage("payment_submitted");
			trackAnalyticsEvent("Booking Funnel", "Payment Submitted", paymentMethod);
			const privacyCheckboxEl = document.getElementById(
				"booking-privacy-consent",
			);
			const privacyVersionEl = document.getElementById(
				"booking-privacy-policy-version",
			);
			const phoneEl = document.getElementById("booking-guest-phone");
			const formCheckInEl = document.getElementById("form-check-in-date");
			const formCheckOutEl = document.getElementById("form-check-out-date");
			const payload = {
				reservation_uid: reservationUid,
				property_id: propId,
				guest_name: guestName,
				guest_email: guestEmail,
				guest_phone: (phoneEl?.value || "").trim(),
				check_in: formCheckInEl?.value || "",
				check_out: formCheckOutEl?.value || "",
				payment_method_id: selectedPaymentMethod,
				lang: resolveLang(pageConfig),
				privacy_consent: Boolean(privacyCheckboxEl?.checked),
				privacy_policy_version:
					privacyVersionEl?.value ||
					bookingConfig.privacyPolicyVersion ||
					PRIVACY_POLICY_VERSION,
				captcha_challenge: bookingCaptchaChallenge?.value || "",
				captcha_response: (bookingCaptchaResponse?.value || "").trim(),
				captcha_signature: bookingCaptcha.getSignature(),
				payment_token: bookingPaymentToken || "",
				...formData,
			};
			bookingPaymentToken = "";
			const msgBox = document.getElementById("booking-form-message");
			const msgDeclined = translate("dbDeclined");
			let paymentFailureTracked = false;
			try {
				const paymentEndpoint = `${resolveApiBase(pageConfig)}payment.php`;
				const response = await fetch(paymentEndpoint, {
					method: "POST",
					headers: {
						"Content-Type": "application/json",
					},
					body: JSON.stringify(payload),
				});
				const result = await response.json();
				if (response.ok && result.success) {
					const resolvedUid =
						typeof result.reservation_code === "string"
							? result.reservation_code
							: "";
					if (resolvedUid && typeof sessionStorage !== "undefined") {
						try {
							sessionStorage.setItem("ovf_last_reservation_code", resolvedUid);
							sessionStorage.setItem(
								"ovf_checkout_context",
								JSON.stringify({
									code: resolvedUid,
									guest_name: guestName,
									guest_email: guestEmail,
									guest_phone: payload.guest_phone,
									property_id: propId,
									check_in: payload.check_in,
									check_out: payload.check_out,
								}),
							);
						} catch (storageErr) {
							console.warn(
								"Unable to persist checkout context in sessionStorage:",
								storageErr,
							);
						}
					}
					const safePseUrl =
						selectedPaymentMethod === "pse"
							? sanitizeTrustedPaymentUrl(result.external_resource_url)
							: null;
					if (result.status === "approved") {
						const hiddenTotalEl = document.getElementById(
							"form-total-price-cop",
						);
						const revenueCop = resolveAuthoritativeTotalCop(
							authoritativeTotalAmount,
							lastQuoteDetails,
							hiddenTotalEl?.value,
						);
						advanceAnalyticsFunnelStage("confirmed");
						trackAnalyticsEvent(
							"Booking Funnel",
							"Direct Reservation Confirmed",
							`${propId}:${paymentMethod}`,
							revenueCop,
						);
						trackAnalyticsGoal("DIRECT_RESERVATION_CONFIRMED", revenueCop);
						window.location.href = resolveBookingResultUrl(
							"bookingSuccess",
							pageConfig,
							lang,
							{
								id: String(result.payment_id || ""),
								code: resolvedUid,
								status: "approved",
							},
						);
					} else if (safePseUrl) {
						trackAnalyticsEvent(
							"Booking Funnel",
							"PSE Redirect Initiated",
							propId,
						);
						window.location.href = safePseUrl;
					} else if (
						selectedPaymentMethod === "efecty" ||
						paymentMethod === "efecty"
					) {
						trackAnalyticsEvent(
							"Booking Funnel",
							"Cash Voucher Issued",
							propId,
						);
						window.location.href = resolveBookingResultUrl(
							"bookingPending",
							pageConfig,
							lang,
							{
								id: String(result.payment_id || ""),
								code: resolvedUid,
								status: "pending",
								method: "efecty",
								barcode: String(result.barcode || ""),
								verif_code: String(result.verification_code || ""),
								voucher_url: String(result.printable_voucher_url || ""),
							},
						);
					} else {
						trackAnalyticsEvent(
							"Booking Funnel",
							"Payment Pending",
							`${propId}:${paymentMethod}`,
						);
						window.location.href = resolveBookingResultUrl(
							"bookingPending",
							pageConfig,
							lang,
							{
								id: String(result.payment_id || ""),
								code: resolvedUid,
								status: String(result.status || "pending"),
							},
						);
					}
				} else {
					const failureCode = classifyPaymentFailureCode(response, result);
					paymentFailureTracked = true;
					trackAnalyticsEvent("Booking Funnel", "Payment Failed", failureCode);
					bookingCaptcha.load();
					const errText =
						typeof result.error === "string" && result.error
							? result.error
							: msgDeclined;
					throw new Error(errText);
				}
			} catch (err) {
				console.error("Transparent Payment Error:", err);
				if (!paymentFailureTracked) {
					trackAnalyticsEvent(
						"Booking Funnel",
						"Payment Failed",
						"network_error",
					);
				}
				if (msgBox) {
					msgBox.textContent =
						(err instanceof Error && err.message) || msgDeclined;
					msgBox.className =
						"p-3 rounded-xl text-sm font-semibold mb-4 bg-red-50 text-red-800 border border-red-200 block";
				}
				throw err;
			}
		}
		const directFormElement = document.getElementById("direct-booking-form");
		if (directFormElement) {
			directFormElement.addEventListener("submit", async (e) => {
				e.preventDefault();
				const btnSubmit = document.getElementById("btn-direct-submit");
				const btnSubmitText = document.getElementById("btn-direct-submit-text");
				const msgBox = document.getElementById("booking-form-message");
				const msgVerifying = translate("dbVerifying");
				const msgSecured = translate("dbSecured");
				const msgFillFields = translate("dbFillFields");
				const msgPrivacyConsent = translate("dbErrPrivacyConsent");
				const msgSubmitDefault = translate(
					"dbSubmit",
					{},
					btnSubmitText?.textContent || "",
				);
				const msgNetworkError = translate("dbNetworkError");
				const name = (
					document.getElementById("booking-guest-name")?.value || ""
				).trim();
				const email = (
					document.getElementById("booking-guest-email")?.value || ""
				).trim();
				const phone = (
					document.getElementById("booking-guest-phone")?.value || ""
				).trim();
				const captchaVal = (bookingCaptchaResponse?.value || "").trim();
				const privacyCheckbox = document.getElementById(
					"booking-privacy-consent",
				);
				if (!name || !email || !phone || !captchaVal || !checkIn || !checkOut) {
					if (msgBox) {
						msgBox.textContent = msgFillFields;
						msgBox.className =
							"p-3 rounded-xl text-sm font-semibold mb-4 bg-red-50 text-red-800 border border-red-200 block";
					}
					trackAnalyticsEvent(
						"Booking Funnel",
						"Hold Failed",
						"validation_error",
					);
					return;
				}
				if (!privacyCheckbox?.checked) {
					if (msgBox) {
						msgBox.textContent = msgPrivacyConsent;
						msgBox.className =
							"p-3 rounded-xl text-sm font-semibold mb-4 bg-red-50 text-red-800 border border-red-200 block";
					}
					trackAnalyticsEvent(
						"Booking Funnel",
						"Hold Failed",
						"privacy_consent",
					);
					return;
				}
				if (btnSubmit) btnSubmit.disabled = true;
				if (btnSubmitText) btnSubmitText.textContent = msgVerifying;
				let holdSucceeded = false;
				try {
					const formData = new URLSearchParams(new FormData(directFormElement));
					formData.append("lang", resolveLang(pageConfig));
					formData.append("captcha_signature", bookingCaptcha.getSignature());
					formData.append("captcha_response", captchaVal);
					const bookEndpoint = `${resolveApiBase(pageConfig)}book-request.php`;
					const response = await fetch(bookEndpoint, {
						method: "POST",
						body: formData,
					});
					const result = await response.json();
					if (response.ok && result.success) {
						holdSucceeded = true;
						advanceAnalyticsFunnelStage("hold_created");
						trackAnalyticsEvent(
							"Booking Funnel",
							"Pending Reservation Created",
							propertyId,
						);
						trackAnalyticsGoal("PENDING_RESERVATION_CREATED");
						if (msgBox) {
							msgBox.textContent = msgSecured;
							msgBox.className =
								"p-4 rounded-xl text-sm font-semibold mb-4 bg-emerald-50 text-emerald-800 border border-emerald-200 block leading-relaxed";
						}
						const publicKey = bookingConfig.mpPublicKey || "";
						const totalAmount = Number.parseFloat(
							String(result.total_price ?? 0),
						);
						const reservationUid = String(result.reservation_uid ?? "");
						bookingPaymentToken =
							typeof result.payment_token === "string"
								? result.payment_token
								: "";
						await initPaymentBrick(
							publicKey,
							totalAmount,
							reservationUid,
							email,
							name,
						);
					} else {
						trackAnalyticsEvent(
							"Booking Funnel",
							"Hold Failed",
							classifyHoldFailureCode(response, result),
						);
						if (msgBox) {
							msgBox.textContent =
								(typeof result.error === "string" && result.error) ||
								msgNetworkError;
							msgBox.className =
								"p-3 rounded-xl text-sm font-semibold mb-4 bg-red-50 text-red-800 border border-red-200 block";
						}
						if (btnSubmit) btnSubmit.disabled = false;
						if (btnSubmitText && msgSubmitDefault) {
							btnSubmitText.textContent = msgSubmitDefault;
						}
						bookingCaptcha.load();
					}
				} catch (err) {
					console.error("Error submitting direct booking hold:", err);
					if (!holdSucceeded) {
						trackAnalyticsEvent(
							"Booking Funnel",
							"Hold Failed",
							"network_error",
						);
					}
					if (msgBox) {
						msgBox.textContent = msgNetworkError;
						msgBox.className =
							"p-3 rounded-xl text-sm font-semibold mb-4 bg-red-50 text-red-800 border border-red-200 block";
					}
					if (btnSubmit) btnSubmit.disabled = false;
					if (btnSubmitText && msgSubmitDefault) {
						btnSubmitText.textContent = msgSubmitDefault;
					}
				}
			});
		}
		if (btnPrev) {
			btnPrev.addEventListener("click", () => {
				currentDate.setDate(1);
				currentDate.setMonth(currentDate.getMonth() - 1);
				renderCalendar();
				const targetMonth = formatYearMonth(currentDate);
				if (targetMonth) {
					trackAnalyticsEvent(
						"Demand",
						"Calendar Month Browsed",
						`${propertyId}:${targetMonth}`,
					);
				}
			});
		}
		if (btnNext) {
			btnNext.addEventListener("click", () => {
				currentDate.setDate(1);
				currentDate.setMonth(currentDate.getMonth() + 1);
				renderCalendar();
				const targetMonth = formatYearMonth(currentDate);
				if (targetMonth) {
					trackAnalyticsEvent(
						"Demand",
						"Calendar Month Browsed",
						`${propertyId}:${targetMonth}`,
					);
				}
			});
		}
		if (btnBook) {
			btnBook.addEventListener("click", (e) => {
				if (
					!checkIn ||
					!checkOut ||
					btnBook.getAttribute("aria-disabled") === "true"
				) {
					if (e && typeof e.preventDefault === "function") {
						e.preventDefault();
					}
					return;
				}
				const propId = resolvePagePropertyId(pageConfig);
				trackAnalyticsEvent("Booking", "Redirect to Airbnb", propId);
				trackAnalyticsGoal("AIRBNB_REDIRECT");
			});
		}
		updateBookingDisplay();
		renderCalendar();
		fetchBlockedDates();
	});
})();
