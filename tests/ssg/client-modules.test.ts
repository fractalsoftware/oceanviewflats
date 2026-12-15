import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import test from "node:test";
import {
	addCalendarDaysIso,
	computeCalendarMonthCells,
	diffCalendarDays,
	formatDateIso,
	formatLocalizedShortDate,
	formatYearMonth,
	parseCalendarDateParts,
	resolveMonthNames,
	selectCalendarDateRange,
} from "../../src/client/calendar";
import {
	createPageConfigStore,
	interpolateTemplate,
} from "../../src/client/page-config-store";
import {
	calculateFallbackStayQuote,
	extractSeasonalTiers,
	formatConvertedReferenceCurrency,
	formatRateNumberForLocale,
	normalizeAuthoritativeQuotePayload,
	resolveAuthoritativeTotalCop,
} from "../../src/client/quote";
import {
	countCharacters,
	extractApiErrorMessage,
	isValidGuestAge,
	isValidGuestDocNumLength,
	isValidGuestNameLength,
	isValidGuestPhoneLength,
} from "../../src/client/registry-validation";
import {
	resolveBookingResultUrl,
	resolveGuideUrl,
	resolveRegistryUrl,
} from "../../src/client/routes";
import {
	getTodayCotDateString,
	resolveApiBase,
	resolveAssetPrefix,
	resolveLang,
} from "../../src/client/runtime";
import {
	buildInquiryDemandSignal,
	classifyBrickErrorCode,
	classifyContactErrorCode,
	classifyHoldFailureCode,
	classifyLocalizedErrorReason,
	classifyPaymentFailureCode,
	classifyRegistrySubmissionFailure,
	getLeadTimeBucket,
	getStayLengthBucket,
	normalizePaymentMethod,
	normalizePropertyScope,
} from "../../src/client/telemetry";
import {
	buildSafeAirbnbBookingUrl,
	sanitizeTrustedPaymentUrl,
	sanitizeUrl,
} from "../../src/client/urls";
import {
	getClientDictionaryForPage,
	getClientExtraConfigForPage,
	LANGUAGES,
	pages,
} from "../../src/config/pages";
import { dict } from "../../src/i18n/dict";

test("src/client/page-config-store & runtime: caches #ovf-page-config, interpolates tokens via Object.hasOwn, and resolves paths cleanly", () => {
	let readCount = 0;
	const store = createPageConfigStore(() => ({
		getElementById: (id: string) => {
			if (id !== "ovf-page-config") return null;
			readCount++;
			return {
				textContent: JSON.stringify({
					pageId: "Oceanview1707",
					lang: "es",
					assetPrefix: "../",
					apiBase: "../api/",
					i18n: {
						greeting: "Hola {guestName}, {nights} noches",
					},
				}),
			} as unknown as HTMLElement;
		},
	}));

	assert.equal(store.getPageConfig().lang, "es");
	assert.equal(store.getPageConfig().apiBase, "../api/");
	assert.equal(
		readCount,
		1,
		"#ovf-page-config must be parsed once and cached across subsequent calls",
	);

	// Prototype-safe interpolation (ignores inherited Object.prototype keys)
	const protoObj = Object.create({ inherited: "POLLUTED" }) as Record<
		string,
		string | number
	>;
	protoObj.guestName = "Camila";
	protoObj.nights = 4;
	assert.equal(store.t("greeting", protoObj), "Hola Camila, 4 noches");
	assert.equal(
		interpolateTemplate("{inherited} {own}", protoObj),
		"{inherited} {own}",
	);
	assert.equal(store.t("missingKey", {}, "Fallback copy"), "Fallback copy");
	assert.equal(store.t("missingKeyNoFallback"), "missingKeyNoFallback");

	assert.equal(resolveLang({ lang: "ja" }), "ja");
	assert.equal(resolveLang({}, "fr"), "fr");
	assert.equal(resolveLang({}, "xx"), "en");
	assert.equal(resolveAssetPrefix({ assetPrefix: ".." }), "../");
	assert.equal(resolveAssetPrefix(null, "./"), "./");
	assert.equal(resolveApiBase({ apiBase: "../api" }), "../api/");
	assert.equal(resolveApiBase({ assetPrefix: "./" }), "./api/");
	assert.match(
		getTodayCotDateString(new Date("2026-12-02T15:00:00Z")),
		/^\d{4}-\d{2}-\d{2}$/,
	);
});

test("src/client/routes: localized route builders honor pageConfig.routes and assetPrefix across all 6 locales", () => {
	const esBookingCfg = {
		lang: "es" as const,
		assetPrefix: "../",
		routes: {
			bookingSuccess: "booking-success/es.html",
			bookingPending: "booking-pending/es.html",
		},
	};
	assert.equal(
		resolveBookingResultUrl("bookingSuccess", esBookingCfg, "es", {
			id: "pay_1",
			code: "ovf_123",
			status: "approved",
		}),
		"../booking-success/es.html?id=pay_1&code=ovf_123&status=approved",
	);
	assert.equal(
		resolveBookingResultUrl("bookingPending", { assetPrefix: "./" }, "en", {
			code: "ovf_999",
			status: "pending",
		}),
		"./booking-pending/?code=ovf_999&status=pending",
	);
	assert.equal(
		resolveGuideUrl(
			{ lang: "ja", assetPrefix: "../", routes: { guide: "guide/ja.html" } },
			"ja",
			"ovf_jp_1",
		),
		"../guide/ja.html?code=ovf_jp_1",
	);
	assert.equal(
		resolveRegistryUrl(
			{
				lang: "de",
				assetPrefix: "../",
				routes: { registry: "registry/de.html" },
			},
			"de",
			{
				property: "1707",
				reservationUid: "ovf_de_7",
				checkIn: "2027-02-01",
				checkOut: "2027-02-05",
			},
		),
		"../registry/de.html?property=1707&code=ovf_de_7&check_in=2027-02-01&check_out=2027-02-05",
	);
	assert.equal(
		resolveRegistryUrl(
			{
				lang: "es",
				assetPrefix: "../",
				routes: { registry: "registry/es.html" },
			},
			"es",
			{ reservationUid: "ovf_only_uid" },
		),
		"../registry/es.html?code=ovf_only_uid",
	);
});

test("src/client/urls: URL sanitizers enforce HTTPS payment allowlist, Airbnb host bounds, and block script/protocol-relative vectors", () => {
	assert.equal(sanitizeUrl("javascript:alert(1)"), "#");
	assert.equal(sanitizeUrl("data:text/html,<script>alert(1)</script>"), "#");
	assert.equal(sanitizeUrl("//evil.example.com/phish"), "#");
	assert.equal(sanitizeUrl("/\\evil.example.com"), "#");
	assert.equal(
		sanitizeUrl("../guide/es.html?code=ovf_1"),
		"../guide/es.html?code=ovf_1",
	);
	assert.equal(
		sanitizeUrl("https://www.oceanviewflats.com/guide/"),
		"https://www.oceanviewflats.com/guide/",
	);

	assert.equal(
		sanitizeTrustedPaymentUrl(
			"https://www.mercadopago.com.co/payments/123/ticket?caller_id=456",
		),
		"https://www.mercadopago.com.co/payments/123/ticket?caller_id=456",
	);
	assert.equal(
		sanitizeTrustedPaymentUrl("https://registro.pse.com.co/PSEUserRegister/"),
		"https://registro.pse.com.co/PSEUserRegister/",
	);
	assert.equal(
		sanitizeTrustedPaymentUrl("http://www.mercadopago.com.co/insecure"),
		null,
		"Plain HTTP payment URLs must be rejected",
	);
	assert.equal(
		sanitizeTrustedPaymentUrl("https://mercadopago.com.evil.test/steal"),
		null,
		"Attacker suffix lookalike domains must be rejected",
	);

	assert.equal(
		buildSafeAirbnbBookingUrl(
			"https://www.airbnb.com/rooms/1500108514798091235",
			"2027-03-10",
			"2027-03-15",
		),
		"https://www.airbnb.com/rooms/1500108514798091235?check_in=2027-03-10&check_out=2027-03-15",
	);
	assert.equal(
		buildSafeAirbnbBookingUrl(
			"https://evil-airbnb.com/rooms/123",
			"2027-03-10",
			"2027-03-15",
		),
		null,
	);
});

test("src/client/calendar: pure calendar engine enforces Turnover Check-out, Property Temperature themes, timezone-safe addCalendarDaysIso, and Intl month fallback", () => {
	assert.equal(resolveMonthNames(null, "it")[9], "Ottobre");
	assert.equal(parseCalendarDateParts("2027-02-29"), null);
	assert.deepEqual(parseCalendarDateParts("2027-03-14"), {
		year: 2027,
		month: 3,
		day: 14,
	});
	assert.equal(addCalendarDaysIso("2027-01-31", 1), "2027-02-01");
	assert.equal(addCalendarDaysIso("2028-02-28", 1), "2028-02-29");
	assert.equal(addCalendarDaysIso("invalid", 1), null);
	assert.equal(formatYearMonth("2027-03-14"), "2027-03");
	assert.equal(diffCalendarDays("2027-03-10", "2027-03-15"), 5);
	assert.equal(formatLocalizedShortDate(null, "en", "Add date"), "Add date");

	const blocked = ["2027-04-15", "2027-04-10"];
	const today = new Date(2027, 3, 5);

	// Before check-in selection: booked date 2027-04-10 is aria-disabled (unavailable booked), not native disabled
	const initialGrid = computeCalendarMonthCells(2027, 3, {
		today,
		checkIn: null,
		checkOut: null,
		blockedDates: blocked,
		propertyId: "1707",
	});
	const day4 = initialGrid.days.find((d) => d.dateStr === "2027-04-04");
	const day10 = initialGrid.days.find((d) => d.dateStr === "2027-04-10");
	assert.equal(day4?.isPast, true);
	assert.equal(day4?.isNativeDisabled, true);
	assert.equal(day10?.isUnavailableBooked, true);
	assert.equal(day10?.isNativeDisabled, false);

	// Select check-in on 2027-04-08 -> 2027-04-10 becomes same-day Turnover Check-out candidate, and 2027-04-12 is disabled beyond first block
	const s1 = selectCalendarDateRange(
		{ checkIn: null, checkOut: null },
		new Date(2027, 3, 8),
		blocked,
	);
	assert.equal(s1.checkIn ? formatDateIso(s1.checkIn) : null, "2027-04-08");
	assert.equal(s1.checkOut, null);

	const checkoutModeGrid = computeCalendarMonthCells(2027, 3, {
		today,
		checkIn: s1.checkIn,
		checkOut: null,
		blockedDates: blocked,
		propertyId: "1707",
	});
	const turnoverDay10 = checkoutModeGrid.days.find(
		(d) => d.dateStr === "2027-04-10",
	);
	const beyondDay12 = checkoutModeGrid.days.find(
		(d) => d.dateStr === "2027-04-12",
	);
	assert.equal(turnoverDay10?.isTurnoverCheckoutCandidate, true);
	assert.equal(turnoverDay10?.isUnavailableBooked, false);
	assert.equal(turnoverDay10?.isNativeDisabled, false);
	assert.equal(beyondDay12?.isBeyondFirstBlocked, true);
	assert.equal(beyondDay12?.isNativeDisabled, true);

	// Selecting Turnover Check-out 2027-04-10 succeeds cleanly and preserves Property Temperature classes (1707 Coral vs 1606 Rose)
	const s2 = selectCalendarDateRange(s1, new Date(2027, 3, 10), blocked);
	const grid1707 = computeCalendarMonthCells(2027, 3, {
		today,
		checkIn: s2.checkIn,
		checkOut: s2.checkOut,
		blockedDates: blocked,
		propertyId: "1707",
	});
	const grid1606 = computeCalendarMonthCells(2027, 3, {
		today,
		checkIn: s2.checkIn,
		checkOut: s2.checkOut,
		blockedDates: blocked,
		propertyId: "1606",
	});
	assert.ok(
		grid1707.days
			.find((d) => d.dateStr === "2027-04-08")
			?.bgClass.includes("bg-[#FF5A5F]"),
	);
	assert.ok(
		grid1707.days
			.find((d) => d.dateStr === "2027-04-09")
			?.bgClass.includes("bg-[#FF5A5F]/10"),
	);
	assert.ok(
		grid1606.days
			.find((d) => d.dateStr === "2027-04-08")
			?.bgClass.includes("bg-rose-600"),
	);
	assert.ok(
		grid1606.days
			.find((d) => d.dateStr === "2027-04-09")
			?.bgClass.includes("bg-rose-600/10"),
	);

	// Attempting to span across a blocked date resets checkIn to the clicked date
	const overlapAttempt = selectCalendarDateRange(
		s1,
		new Date(2027, 3, 12),
		blocked,
	);
	assert.equal(
		overlapAttempt.checkIn ? formatDateIso(overlapAttempt.checkIn) : null,
		"2027-04-12",
	);
	assert.equal(overlapAttempt.checkOut, null);
});

test("src/client/quote: pure Quote engine computes seasonal tiers, enforces minimum stay, normalizes API payloads, and formats currencies", () => {
	const tiers = extractSeasonalTiers({
		data: {
			tiers: [
				{
					property_id: "1707",
					start_date: "2027-12-20",
					end_date: "2027-12-31",
					nightly_rate_cop: 650000,
					minimum_stay: 4,
				},
			],
		},
	});
	assert.equal(tiers.length, 1);

	const shortPeakStay = calculateFallbackStayQuote(
		new Date(2027, 11, 22),
		new Date(2027, 11, 24),
		{
			propertyId: "1707",
			pricesData: tiers,
		},
	);
	assert.equal(shortPeakStay.nights, 2);
	assert.equal(shortPeakStay.accommodationTotal, 1300000);
	assert.equal(shortPeakStay.cleaningFee, 100000);
	assert.equal(shortPeakStay.totalCOP, 1400000);
	assert.equal(shortPeakStay.minimumStayRequired, 4);
	assert.equal(shortPeakStay.isValid, false);
	assert.equal(shortPeakStay.violationReason, "min_stay");

	const authoritative = normalizeAuthoritativeQuotePayload({
		success: true,
		data: {
			nights_count: 5,
			accommodation_total_cop: 2250000,
			cleaning_fee_cop: 100000,
			total_cop: 2350000,
			minimum_stay_required: 2,
			is_valid: true,
		},
	});
	assert.equal(authoritative?.source, "authoritative");
	assert.equal(authoritative?.totalCOP, 2350000);
	assert.equal(
		resolveAuthoritativeTotalCop(undefined, authoritative, "999"),
		2350000,
	);

	assert.equal(formatRateNumberForLocale(450000, "en"), "450,000");
	assert.equal(formatRateNumberForLocale(450000, "es"), "450.000");
	assert.equal(formatRateNumberForLocale(450000, "fr"), "450 000");
	assert.match(
		formatConvertedReferenceCurrency(2000000, "en", { USD: 0.00025 }) || "",
		/500.*USD/,
	);
	assert.match(
		formatConvertedReferenceCurrency(2000000, "de", { EUR: 0.00023 }) || "",
		/460.*EUR/,
	);
	assert.match(
		formatConvertedReferenceCurrency(2000000, "ja", { JPY: 0.038 }) || "",
		/76,000.*JPY/,
	);
});

test("src/client/telemetry: unified Demand Signal buckets and 6-locale error classifiers produce deterministic machine codes", () => {
	assert.equal(getLeadTimeBucket("2027-01-05", "2027-01-01"), "0-7d");
	assert.equal(getLeadTimeBucket("2027-01-20", "2027-01-01"), "8-30d");
	assert.equal(getLeadTimeBucket("2027-03-01", "2027-01-01"), "31-90d");
	assert.equal(getLeadTimeBucket("2027-06-01", "2027-01-01"), "90d+");
	assert.equal(getStayLengthBucket(1), "1n");
	assert.equal(getStayLengthBucket(3), "2-3n");
	assert.equal(getStayLengthBucket(5), "4-6n");
	assert.equal(getStayLengthBucket(10), "7-13n");
	assert.equal(getStayLengthBucket(14), "14n+");
	assert.equal(
		buildInquiryDemandSignal("2027-02-10", "2027-02-15", "2027-01-01"),
		"2027-02:31-90d:4-6n",
	);

	assert.equal(normalizePropertyScope("OceanViewFlats 1606"), "1606");
	assert.equal(normalizePropertyScope("Unknown"), "portfolio");
	assert.equal(
		normalizePaymentMethod("bank_transfer", { payment_method_id: "pse" }),
		"pse",
	);
	assert.equal(
		normalizePaymentMethod("ticket", { payment_method_id: "efecty" }),
		"efecty",
	);
	assert.equal(
		classifyBrickErrorCode({ cause: "fields_setup_failed" }),
		"fields_setup_failed",
	);

	// Unified 6-locale error phrase classification across Hold, Payment, Contact, and Registry
	assert.equal(
		classifyLocalizedErrorReason("La verificación de seguridad falló."),
		"captcha_error",
	);
	assert.equal(
		classifyLocalizedErrorReason(
			"Bitte akzeptieren Sie die Verarbeitung personenbezogener Daten.",
		),
		"privacy_consent",
	);
	assert.equal(
		classifyHoldFailureCode(
			{ status: 400 },
			{ error: "最低宿泊日数は4泊です。" },
		),
		"min_stay_error",
	);
	assert.equal(
		classifyPaymentFailureCode(
			{ status: 400 },
			{ status_detail: "cc_rejected_insufficient_amount" },
		),
		"cc_rejected_insufficient_amount",
	);
	assert.equal(
		classifyContactErrorCode(
			{ status: 400 },
			{ error: "Autorisation des données personnelles requise." },
		),
		"privacy_consent",
	);
	assert.equal(
		classifyRegistrySubmissionFailure(403, {
			message: "Questa prenotazione è conclusa.",
		}),
		"concluded",
	);
	assert.equal(
		classifyRegistrySubmissionFailure(409, {
			message: "Un registre a déjà été complété.",
		}),
		"already_completed",
	);
});

test("ADR 0010 contraction: CalendarWidget.tsx and BookingSection.tsx emit zero legacy data-* config/copy attributes and scope scripts per route", () => {
	const distDir = path.join(process.cwd(), "dist");
	const retiredDataAttrs = [
		"data-month-names",
		"data-day-names",
		"data-nights-format",
		"data-text-add-date",
		"data-text-ready",
		"data-text-default",
		"data-airbnb-url",
		"data-mp-public-key",
	];

	for (const prop of ["Oceanview1707", "Oceanview1606"] as const) {
		for (const lang of LANGUAGES) {
			const relFile =
				lang === "en" ? `${prop}/index.html` : `${prop}/${lang}.html`;
			const html = fs.readFileSync(path.join(distDir, relFile), "utf-8");
			for (const attr of retiredDataAttrs) {
				assert.ok(
					!html.includes(attr),
					`${relFile} must not emit retired attribute ${attr}`,
				);
			}
			assert.ok(
				html.includes("js/booking.js?v="),
				`${relFile} must load page-scoped js/booking.js`,
			);
			assert.ok(
				html.includes("js/lightbox.js?v="),
				`${relFile} must load page-scoped js/lightbox.js`,
			);
			assert.ok(
				!html.includes("js/contact.js"),
				`${relFile} must not load js/contact.js`,
			);

			const extra = getClientExtraConfigForPage(prop, lang) as {
				calendar: { monthNames: string[]; dayNames?: unknown };
				booking: {
					propertyId: string;
					airbnbUrl: string;
					mpPublicKey: string;
				};
			};
			assert.equal(extra.calendar.monthNames.length, 12);
			assert.equal(
				extra.calendar.dayNames,
				undefined,
				"Unused dayNames must not be serialized into #ovf-page-config",
			);
			assert.equal(extra.booking.propertyId, prop.slice(-4));
			assert.equal(typeof extra.booking.airbnbUrl, "string");
			assert.equal(typeof extra.booking.mpPublicKey, "string");
		}
	}

	const contactExtra = getClientExtraConfigForPage("contact", "en") as Record<
		string,
		unknown
	>;
	assert.equal(
		contactExtra.privacyPolicyVersion,
		undefined,
		"Unused privacyPolicyVersion must not be serialized on contact page",
	);

	// Non-booking pages omit js/booking.js and omit db* / contact* keys from #ovf-page-config
	const homeI18n = getClientDictionaryForPage("home", dict.en);
	assert.equal(homeI18n.dbVerifying, undefined);
	assert.equal(homeI18n.contactSuccess, undefined);
	assert.equal(typeof homeI18n.homeCardRateFormat, "string");

	const homePage = pages.find((p) => p.id === "home");
	const prop1707Page = pages.find((p) => p.id === "Oceanview1707");
	const contactPage = pages.find((p) => p.id === "contact");
	const successPage = pages.find((p) => p.id === "booking-success");
	assert.deepEqual(homePage?.scripts, ["js/main.js"]);
	assert.deepEqual(prop1707Page?.scripts, [
		"js/main.js",
		"js/booking.js",
		"js/lightbox.js",
	]);
	assert.deepEqual(contactPage?.scripts, ["js/main.js", "js/contact.js"]);
	assert.deepEqual(successPage?.scripts, [
		"js/main.js",
		"js/booking-result.js",
	]);
});

test("src/client/registry-validation: extracts API error messages and validates Unicode Guest bounds directly", () => {
	assert.equal(
		extractApiErrorMessage({ error: "  Backend error  " }, "fallback"),
		"Backend error",
	);
	assert.equal(
		extractApiErrorMessage({ errors: ["", "First array error"] }, "fallback"),
		"First array error",
	);
	assert.equal(
		extractApiErrorMessage({ message: "Legacy message" }, "fallback"),
		"Legacy message",
	);
	assert.equal(
		extractApiErrorMessage({ error: "   " }, "fallback"),
		"fallback",
	);
	assert.equal(extractApiErrorMessage(null, "fallback"), "fallback");

	assert.equal(countCharacters("José"), 4);
	assert.equal(countCharacters("山田太郎"), 4);
	assert.equal(countCharacters("🎉a"), 2);

	assert.equal(isValidGuestNameLength("A", ""), false);
	assert.equal(isValidGuestNameLength("山", ""), false);
	assert.equal(isValidGuestNameLength("Ana", "Li"), true);
	assert.equal(isValidGuestNameLength("é".repeat(50), "é".repeat(49)), true);
	assert.equal(isValidGuestNameLength("é".repeat(51), "é".repeat(50)), false);

	assert.equal(isValidGuestAge("0"), true);
	assert.equal(isValidGuestAge("17"), true);
	assert.equal(isValidGuestAge("120"), true);
	assert.equal(isValidGuestAge("121"), false);
	assert.equal(isValidGuestAge("1990"), false);
	assert.equal(isValidGuestAge("-1"), false);
	assert.equal(isValidGuestAge("35.5"), false);
	assert.equal(isValidGuestAge("abc"), false);

	assert.equal(isValidGuestDocNumLength("5"), false);
	assert.equal(isValidGuestDocNumLength("番"), false);
	assert.equal(isValidGuestDocNumLength("12"), true);
	assert.equal(isValidGuestDocNumLength("番".repeat(50)), true);
	assert.equal(isValidGuestDocNumLength("番".repeat(51)), false);

	assert.equal(isValidGuestPhoneLength("12345"), false);
	assert.equal(isValidGuestPhoneLength("123456"), true);
	assert.equal(isValidGuestPhoneLength("1".repeat(30)), true);
	assert.equal(isValidGuestPhoneLength("1".repeat(31)), false);
});
