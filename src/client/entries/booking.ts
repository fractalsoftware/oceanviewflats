import {
	AIRBNB_URLS,
	DEFAULT_MIN_STAY,
	PRIVACY_POLICY_VERSION,
} from "../../constants/shared";
import {
	computeCalendarMonthCells,
	diffCalendarDays,
	formatDateIso,
	formatLocalizedShortDate,
	formatYearMonth,
	resolveCalendarTheme,
	resolveMonthNames,
	selectCalendarDateRange,
} from "../calendar";
import { createCaptchaController } from "../captcha";
import {
	calculateFallbackStayQuote,
	extractSeasonalTiers,
	formatConvertedReferenceCurrency,
	normalizeAuthoritativeQuotePayload,
	resolveAuthoritativeTotalCop,
	type SeasonalRateTierLike,
	type StayQuoteDetails,
} from "../quote";
import { resolveBookingResultUrl } from "../routes";
import {
	readPageConfig,
	resolveApiBase,
	resolveLang,
	translate,
} from "../runtime";
import {
	advanceAnalyticsFunnelStage,
	classifyBrickErrorCode,
	classifyHoldFailureCode,
	classifyPaymentFailureCode,
	getLeadTimeBucket,
	getStayLengthBucket,
	normalizePaymentMethod,
	resolvePagePropertyId,
	trackAnalyticsEvent,
	trackAnalyticsGoal,
} from "../telemetry";
import type {
	ClientPropertyId,
	MercadoPagoBrickController,
	MercadoPagoInstance,
} from "../types";
import { buildSafeAirbnbBookingUrl, sanitizeTrustedPaymentUrl } from "../urls";

interface BricksCheckoutContext {
	selectedPaymentMethod: string;
	formData: Record<string, unknown>;
	reservationUid: string;
	guestEmail: string;
	guestName: string;
	propertyId: ClientPropertyId;
	authoritativeTotalAmount: number;
}

// Property Calendar, Authoritative Quote, Direct Reservation Hold & Mercado Pago Bricks
document.addEventListener("DOMContentLoaded", () => {
	const widget = document.getElementById("calendar-widget");
	if (!widget) return;

	const pageConfig = readPageConfig();
	const lang = resolveLang(pageConfig);
	const monthNames = resolveMonthNames(pageConfig, lang);
	const propertyId = resolvePagePropertyId(pageConfig);
	const bookingConfig = pageConfig.booking || {};
	const calendarTheme = resolveCalendarTheme(propertyId, pageConfig);

	const currentDate = new Date();
	let checkIn: Date | null = null;
	let checkOut: Date | null = null;
	let blockedDates: string[] = [];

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

	let pricesData: SeasonalRateTierLike[] = [];
	let exchangeRates: Record<string, number> | null = null;
	let activeQuoteRequestId = 0;
	let lastQuoteDetails: StayQuoteDetails | null = null;
	let lastTrackedQuoteKey: string | null = null;
	let bookingPaymentToken = "";

	const bookingCaptchaLabel = document.getElementById("booking-captcha-label");
	const bookingCaptchaChallenge = document.getElementById(
		"booking-captcha-challenge",
	) as HTMLInputElement | null;
	const bookingCaptchaResponse = document.getElementById(
		"booking-captcha-response",
	) as HTMLInputElement | null;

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

	async function fetchBlockedDates(): Promise<void> {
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

	function renderCalendar(): void {
		if (!grid || !monthLabel) return;
		const year = currentDate.getFullYear();
		const month = currentDate.getMonth();
		const monthName = monthNames[month] || "";

		monthLabel.textContent = `${monthName} ${year}`;

		const { firstDayOffset, days } = computeCalendarMonthCells(year, month, {
			today: new Date(),
			checkIn,
			checkOut,
			blockedDates,
			propertyId,
			theme: calendarTheme,
		});

		const cellNodes: HTMLElement[] = [];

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

	function trackQuoteDemandSignal(
		start: Date,
		end: Date,
		details: StayQuoteDetails,
	): void {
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
				: undefined;
		trackAnalyticsEvent(
			"Demand",
			"Quote Generated",
			`${propertyId}:${checkInMonth}:${leadTimeBucket}:${stayLengthBucket}:${quoteSource}`,
			copEventValue,
		);
	}

	async function fetchPrices(): Promise<void> {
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

	async function fetchExchangeRates(): Promise<void> {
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
				Date.now() - Number.parseInt(cachedTime, 10) < 3600000
			) {
				exchangeRates = JSON.parse(cachedRates) as Record<string, number>;
				return;
			}

			const response = await fetch("https://open.er-api.com/v6/latest/COP");
			if (response.ok) {
				const data = (await response.json()) as {
					rates?: Record<string, number>;
				};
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

	function setAirbnbButtonDisabled(disabled: boolean): void {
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

	function renderQuoteDetails(details: StayQuoteDetails): void {
		const breakdownCard = document.getElementById("price-breakdown-card");
		const directForm = document.getElementById("direct-booking-form");
		const minStayWarning = document.getElementById("min-stay-warning");
		const btnSubmit = document.getElementById(
			"btn-direct-submit",
		) as HTMLButtonElement | null;

		const formCheckIn = document.getElementById(
			"form-check-in-date",
		) as HTMLInputElement | null;
		const formCheckOut = document.getElementById(
			"form-check-out-date",
		) as HTMLInputElement | null;
		const formTotalPrice = document.getElementById(
			"form-total-price-cop",
		) as HTMLInputElement | null;
		if (formCheckIn && checkIn) formCheckIn.value = formatDateIso(checkIn);
		if (formCheckOut && checkOut) formCheckOut.value = formatDateIso(checkOut);
		if (formTotalPrice) formTotalPrice.value = String(details.totalCOP);

		const accommodationValue = document.getElementById("rate-breakdown-value");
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

	async function fetchAuthoritativeQuote(
		start: Date,
		end: Date,
	): Promise<void> {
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
				if (requestId !== activeQuoteRequestId || !checkIn || !checkOut) return;
				const authoritativeDetails = normalizeAuthoritativeQuotePayload(result);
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

	function updateBookingDisplay(): void {
		const selectedClass = calendarTheme.bookingInputValSelected;
		const placeholderClass = calendarTheme.bookingInputValPlaceholder;

		if (dpIn) {
			dpIn.textContent = formatLocalizedShortDate(checkIn, lang, txtAddDate);
			dpIn.className = `font-semibold text-lg ${checkIn ? selectedClass : placeholderClass}`;
		}
		if (dpOut) {
			dpOut.textContent = formatLocalizedShortDate(checkOut, lang, txtAddDate);
			dpOut.className = `font-semibold text-lg ${checkOut ? selectedClass : placeholderClass}`;
		}

		const breakdownCard = document.getElementById("price-breakdown-card");
		const directForm = document.getElementById("direct-booking-form");
		const minStayWarning = document.getElementById("min-stay-warning");

		if (checkIn && checkOut) {
			const formCheckIn = document.getElementById(
				"form-check-in-date",
			) as HTMLInputElement | null;
			const formCheckOut = document.getElementById(
				"form-check-out-date",
			) as HTMLInputElement | null;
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

	let mpInstance: MercadoPagoInstance | null = null;
	let paymentBrickController: MercadoPagoBrickController | null = null;

	function loadMercadoPagoSDK(): Promise<void> {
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
		publicKey: string,
		totalAmount: number,
		reservationUid: string,
		guestEmail: string,
		guestName: string,
	): Promise<void> {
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
				const btnSubmit = document.getElementById(
					"btn-direct-submit",
				) as HTMLButtonElement | null;
				const btnSubmitText = document.getElementById("btn-direct-submit-text");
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
						onSubmit: ({
							selectedPaymentMethod,
							formData,
						}: {
							selectedPaymentMethod: string;
							formData: Record<string, unknown>;
						}) =>
							processBricksPayment({
								selectedPaymentMethod,
								formData,
								reservationUid,
								guestEmail,
								guestName,
								propertyId: brickPropertyId,
								authoritativeTotalAmount: totalAmount,
							}),
						onError: (error: unknown) => {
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

	async function processBricksPayment(
		ctx: BricksCheckoutContext,
	): Promise<void> {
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
		) as HTMLInputElement | null;
		const privacyVersionEl = document.getElementById(
			"booking-privacy-policy-version",
		) as HTMLInputElement | null;
		const phoneEl = document.getElementById(
			"booking-guest-phone",
		) as HTMLInputElement | null;
		const formCheckInEl = document.getElementById(
			"form-check-in-date",
		) as HTMLInputElement | null;
		const formCheckOutEl = document.getElementById(
			"form-check-out-date",
		) as HTMLInputElement | null;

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

			const result = (await response.json()) as Record<string, unknown>;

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
					) as HTMLInputElement | null;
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
					trackAnalyticsEvent("Booking Funnel", "Cash Voucher Issued", propId);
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

	const directFormElement = document.getElementById(
		"direct-booking-form",
	) as HTMLFormElement | null;
	if (directFormElement) {
		directFormElement.addEventListener("submit", async (e) => {
			e.preventDefault();

			const btnSubmit = document.getElementById(
				"btn-direct-submit",
			) as HTMLButtonElement | null;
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
				(
					document.getElementById(
						"booking-guest-name",
					) as HTMLInputElement | null
				)?.value || ""
			).trim();
			const email = (
				(
					document.getElementById(
						"booking-guest-email",
					) as HTMLInputElement | null
				)?.value || ""
			).trim();
			const phone = (
				(
					document.getElementById(
						"booking-guest-phone",
					) as HTMLInputElement | null
				)?.value || ""
			).trim();
			const captchaVal = (bookingCaptchaResponse?.value || "").trim();
			const privacyCheckbox = document.getElementById(
				"booking-privacy-consent",
			) as HTMLInputElement | null;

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
				trackAnalyticsEvent("Booking Funnel", "Hold Failed", "privacy_consent");
				return;
			}

			if (btnSubmit) btnSubmit.disabled = true;
			if (btnSubmitText) btnSubmitText.textContent = msgVerifying;

			let holdSucceeded = false;
			try {
				const formData = new URLSearchParams(
					new FormData(directFormElement) as unknown as Record<string, string>,
				);
				formData.append("lang", resolveLang(pageConfig));
				formData.append("captcha_signature", bookingCaptcha.getSignature());
				formData.append("captcha_response", captchaVal);

				const bookEndpoint = `${resolveApiBase(pageConfig)}book-request.php`;
				const response = await fetch(bookEndpoint, {
					method: "POST",
					body: formData,
				});

				const result = (await response.json()) as Record<string, unknown>;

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
					trackAnalyticsEvent("Booking Funnel", "Hold Failed", "network_error");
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
