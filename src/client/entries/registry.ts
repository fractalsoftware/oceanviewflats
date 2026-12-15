import { createCaptchaController } from "../captcha";
import {
	extractApiErrorMessage,
	isValidGuestAge,
	isValidGuestDocNumLength,
	isValidGuestNameLength,
	isValidGuestPhoneLength,
} from "../registry-validation";
import { resolveGuideUrl } from "../routes";
import {
	getTodayCotDateString,
	readPageConfig,
	resolveApiBase,
	resolveLang,
	translate,
} from "../runtime";
import {
	classifyRegistrySubmissionFailure,
	normalizePropertyScope,
	trackAnalyticsEvent,
	trackAnalyticsGoal,
} from "../telemetry";
import { sanitizeUrl } from "../urls";

// Guest Registry Form Interactive Logic
document.addEventListener("DOMContentLoaded", () => {
	const form = document.getElementById(
		"registry-form",
	) as HTMLFormElement | null;
	if (!form) return;
	const formEl = form;

	const btnSubmit = document.getElementById(
		"submit-button",
	) as HTMLButtonElement | null;
	const txtSubmit = document.getElementById("submit-text");
	const msgBox = document.getElementById("form-message");
	const successOverlay = document.getElementById("success-overlay");

	const displayProperty = document.getElementById("display-property");
	const displayCheckIn = document.getElementById("display-check-in");
	const displayCheckOut = document.getElementById("display-check-out");

	const hiddenProperty = document.getElementById(
		"hidden-property",
	) as HTMLInputElement | null;
	const hiddenCheckIn = document.getElementById(
		"hidden-check-in",
	) as HTMLInputElement | null;
	const hiddenCheckOut = document.getElementById(
		"hidden-check-out",
	) as HTMLInputElement | null;
	const hiddenReservationUid = document.getElementById(
		"hidden-reservation-code",
	) as HTMLInputElement | null;
	const btnUnlockedGuide = document.getElementById(
		"btn-unlocked-guide",
	) as HTMLAnchorElement | null;
	const successDesc = document.getElementById("success-desc");

	const pageConfig = readPageConfig();
	const lang = resolveLang(pageConfig);

	const trackRegistryEvent = (
		action: string,
		name?: string,
		value?: number,
	): void => {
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
	const guestCountInput = document.getElementById(
		"guest-count-input",
	) as HTMLInputElement | null;
	const captchaLabel = document.getElementById("captcha-label");
	const captchaChallenge = document.getElementById(
		"captcha-challenge",
	) as HTMLInputElement | null;
	const captchaResponse = document.getElementById(
		"captcha-response",
	) as HTMLInputElement | null;
	const privacyConsentCheckbox = (document.getElementById("privacy-consent") ||
		document.getElementById(
			"registry-privacy-consent",
		)) as HTMLInputElement | null;
	const minorAttestationContainer = document.getElementById(
		"minor-attestation-container",
	);
	const minorGuardianCheckbox = document.getElementById(
		"minor-guardian-consent",
	) as HTMLInputElement | null;

	const urlParams = new URLSearchParams(window.location?.search || "");
	const checkInVal = urlParams.get("check_in") || "";
	const checkOutVal = urlParams.get("check_out") || "";
	const propertyVal = urlParams.get("property") || "";
	const reservationUidVal =
		urlParams.get("code") || urlParams.get("reservation_code") || "";

	function displayConcludedState(message?: string): void {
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
			const el = document.getElementById(id) as HTMLInputElement | null;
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

	function populatePrimaryGuestName(
		rawName: unknown,
		options: { authoritative?: boolean; fromSessionFallback?: boolean } = {},
	): void {
		if (!rawName || typeof rawName !== "string") return;
		const trimmedName = rawName.trim();
		if (!trimmedName) return;

		const isAuthoritative = Boolean(options.authoritative);
		const isSessionFallback = Boolean(options.fromSessionFallback);
		const canOverwriteFallback = isAuthoritative && isNameFromSessionFallback;

		const guest1NameInput = document.getElementById(
			"guest-name-1",
		) as HTMLInputElement | null;
		const guest1FnInput = document.getElementById(
			"guest-first-name-1",
		) as HTMLInputElement | null;
		const guest1LnInput = document.getElementById(
			"guest-last-name-1",
		) as HTMLInputElement | null;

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

	function prefillFromCheckoutContext(uid: string): void {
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
			const ctx = JSON.parse(raw) as Record<string, unknown>;
			if (!ctx || typeof ctx !== "object" || ctx.code !== uid) return;

			const emailInput = document.getElementById(
				"guest-email-1",
			) as HTMLInputElement | null;
			if (
				emailInput &&
				!emailInput.value &&
				typeof ctx.guest_email === "string" &&
				ctx.guest_email.trim()
			) {
				emailInput.value = ctx.guest_email.trim();
			}

			const phoneInput = document.getElementById(
				"guest-phone-1",
			) as HTMLInputElement | null;
			if (
				phoneInput &&
				!phoneInput.value &&
				typeof ctx.guest_phone === "string" &&
				ctx.guest_phone.trim()
			) {
				phoneInput.value = ctx.guest_phone.trim();
			}

			if (typeof ctx.guest_name === "string" && ctx.guest_name.trim()) {
				populatePrimaryGuestName(ctx.guest_name, { fromSessionFallback: true });
			}
		} catch {
			// Gracefully ignore unavailable or malformed sessionStorage
		}
	}

	const ABSOLUTE_MAX_GUESTS = 12;
	const minorDocTypes = Array.isArray(pageConfig.minorDocTypes)
		? pageConfig.minorDocTypes
		: [];
	let maxGuests = 6;
	let currentGuestCount = 1;
	let isRegistryCompleted = false;

	function isGuestCardMinor(num: number): boolean {
		const ageInput = document.getElementById(
			`guest-age-${num}`,
		) as HTMLInputElement | null;
		const docTypeSelect = document.getElementById(
			`guest-doc-type-${num}`,
		) as HTMLSelectElement | null;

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

	function evaluateMinorPresence(): boolean {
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

	function updateGuestCards(): void {
		for (let num = 1; num <= ABSOLUTE_MAX_GUESTS; num++) {
			const card = document.getElementById(`guest-card-${num}`);
			if (!card) continue;

			const inputs = card.querySelectorAll("input, select");
			if (num <= currentGuestCount) {
				card.classList.remove("hidden");
				inputs.forEach((el) => {
					const input = el as HTMLInputElement | HTMLSelectElement;
					input.removeAttribute("disabled");
					const isAdditionalGuestPhone =
						Boolean(input.id?.startsWith("guest-phone-")) && num > 1;
					const isHidden = (input as HTMLInputElement).type === "hidden";
					if (!isAdditionalGuestPhone && !isHidden) {
						input.setAttribute("required", "required");
					} else {
						input.removeAttribute("required");
					}
				});
			} else {
				card.classList.add("hidden");
				inputs.forEach((el) => {
					const input = el as HTMLInputElement | HTMLSelectElement;
					input.setAttribute("disabled", "disabled");
					input.removeAttribute("required");
					if (
						input.tagName === "INPUT" &&
						(input as HTMLInputElement).type !== "hidden"
					) {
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

	async function lookupReservation(): Promise<void> {
		if (!reservationUidVal) return;

		const apiBase = resolveApiBase(pageConfig);
		const lookupUrl = `${apiBase}registry-lookup.php?code=${encodeURIComponent(reservationUidVal)}&lang=${encodeURIComponent(lang)}`;

		try {
			const res = await fetch(lookupUrl, {
				headers: { "X-Requested-With": "XMLHttpRequest" },
			});
			const data = (await res.json()) as {
				success?: boolean;
				status?: string;
				error?: string;
				errors?: string[];
				message?: string;
				guide_url?: string;
				reservation?: {
					property_id?: string;
					check_in?: string;
					check_out?: string;
					guest_name?: string;
					max_guests?: number | string;
					registry_completed?: boolean | number;
				};
			};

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
		const target = e.target as Element | null;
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
					const curr = document.getElementById(
						`${prefix}${i}`,
					) as HTMLInputElement | null;
					const next = document.getElementById(
						`${prefix}${i + 1}`,
					) as HTMLInputElement | null;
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

	const handleMinorFieldChange = (e: Event) => {
		const target = e.target as HTMLElement | null;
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

	function showMsg(message: string, isSuccess = false): void {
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
		"border-slate-200",
		"border-slate-300",
		"border-amber-400",
	] as const;
	const savedFieldBorders = new WeakMap<HTMLElement, string[]>();

	function markFieldErrorUntilEdited(
		field: HTMLElement | null,
		eventName: "input" | "change" = "input",
	): void {
		if (!field) return;
		if (!savedFieldBorders.has(field)) {
			const removedBorders: string[] = [];
			for (const borderClass of NEUTRAL_BORDER_CLASSES) {
				if (field.classList.contains(borderClass)) {
					field.classList.remove(borderClass);
					removedBorders.push(borderClass);
				}
			}
			savedFieldBorders.set(field, removedBorders);
			const clearRed = () => {
				field.classList.remove("border-red-400");
				const bordersToRestore = savedFieldBorders.get(field) ?? [];
				for (const borderClass of bordersToRestore) {
					field.classList.add(borderClass);
				}
				savedFieldBorders.delete(field);
				if (typeof field.setAttribute === "function") {
					field.setAttribute("aria-invalid", "false");
				}
				field.removeEventListener(eventName, clearRed);
			};
			field.addEventListener(eventName, clearRed);
		}
		field.classList.add("border-red-400");
		if (typeof field.setAttribute === "function") {
			field.setAttribute("aria-invalid", "true");
		}
	}

	function focusInvalidField(field: HTMLElement | null): void {
		if (field && typeof field.focus === "function") {
			field.focus();
		}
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
		let firstInvalidField: HTMLElement | null = null;

		visibleInputs.forEach((el) => {
			const input = el as HTMLInputElement;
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
					input.type === "checkbox" ? "change" : "input",
				);
			}
		});

		if (!isValid) {
			trackRegistryEvent("Validation Error", "missing_required");
			showMsg(defaultErrorMsg, false);
			focusInvalidField(firstInvalidField);
			return;
		}

		const emailInput = document.getElementById(
			"guest-email-1",
		) as HTMLInputElement | null;
		const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
		const emailTrimmed = emailInput?.value.trim() || "";
		if (!emailTrimmed || !emailRegex.test(emailTrimmed)) {
			markFieldErrorUntilEdited(emailInput, "input");
			trackRegistryEvent("Validation Error", "email_or_phone");
			showMsg(msgErrEmail, false);
			focusInvalidField(emailInput);
			return;
		}

		const phoneInput = document.getElementById(
			"guest-phone-1",
		) as HTMLInputElement | null;
		const phoneTrimmed = phoneInput?.value.trim() || "";
		if (!isValidGuestPhoneLength(phoneTrimmed)) {
			markFieldErrorUntilEdited(phoneInput, "input");
			trackRegistryEvent("Validation Error", "email_or_phone");
			showMsg(msgErrPhone || defaultErrorMsg, false);
			focusInvalidField(phoneInput);
			return;
		}

		for (let num = 2; num <= currentGuestCount; num++) {
			const additionalPhone = document.getElementById(
				`guest-phone-${num}`,
			) as HTMLInputElement | null;
			const additionalPhoneTrimmed = additionalPhone?.value.trim() || "";
			if (
				additionalPhoneTrimmed &&
				!isValidGuestPhoneLength(additionalPhoneTrimmed)
			) {
				markFieldErrorUntilEdited(additionalPhone, "input");
				trackRegistryEvent("Validation Error", "email_or_phone");
				const phoneErrMsg = translate(
					"registryErrGuestPhone",
					{ num },
					msgErrPhone || defaultErrorMsg,
				);
				showMsg(phoneErrMsg || msgErrPhone || defaultErrorMsg, false);
				focusInvalidField(additionalPhone);
				return;
			}
		}

		for (let num = 1; num <= currentGuestCount; num++) {
			const fnInput = document.getElementById(
				`guest-first-name-${num}`,
			) as HTMLInputElement | null;
			const lnInput = document.getElementById(
				`guest-last-name-${num}`,
			) as HTMLInputElement | null;
			if (
				fnInput &&
				lnInput &&
				!isValidGuestNameLength(fnInput.value || "", lnInput.value || "")
			) {
				markFieldErrorUntilEdited(fnInput, "input");
				markFieldErrorUntilEdited(lnInput, "input");
				trackRegistryEvent("Validation Error", "field_bounds");
				showMsg(
					translate("registryErrGuestName", { num }, defaultErrorMsg) ||
						defaultErrorMsg,
					false,
				);
				focusInvalidField(fnInput);
				return;
			}

			const ageInput = document.getElementById(
				`guest-age-${num}`,
			) as HTMLInputElement | null;
			if (ageInput && !isValidGuestAge(String(ageInput.value ?? ""))) {
				markFieldErrorUntilEdited(ageInput, "input");
				trackRegistryEvent("Validation Error", "field_bounds");
				showMsg(
					translate("registryErrGuestAge", { num }, defaultErrorMsg) ||
						defaultErrorMsg,
					false,
				);
				focusInvalidField(ageInput);
				return;
			}

			const docInput = document.getElementById(
				`guest-doc-num-${num}`,
			) as HTMLInputElement | null;
			if (docInput && !isValidGuestDocNumLength(docInput.value || "")) {
				markFieldErrorUntilEdited(docInput, "input");
				trackRegistryEvent("Validation Error", "field_bounds");
				showMsg(
					translate("registryErrGuestDoc", { num }, defaultErrorMsg) ||
						defaultErrorMsg,
					false,
				);
				focusInvalidField(docInput);
				return;
			}
		}

		if (missingPrivacyConsent || !privacyConsentCheckbox?.checked) {
			markFieldErrorUntilEdited(privacyConsentCheckbox, "change");
			trackRegistryEvent("Validation Error", "privacy_consent");
			showMsg(msgErrPrivacyConsent || defaultErrorMsg, false);
			focusInvalidField(privacyConsentCheckbox);
			return;
		}

		if (
			missingMinorConsent ||
			(hasMinorGuest && !minorGuardianCheckbox?.checked)
		) {
			markFieldErrorUntilEdited(minorGuardianCheckbox, "change");
			trackRegistryEvent("Validation Error", "minor_guardian_consent");
			showMsg(msgErrMinorConsent || defaultErrorMsg, false);
			focusInvalidField(minorGuardianCheckbox);
			return;
		}

		for (let num = 1; num <= currentGuestCount; num++) {
			const fn = document.getElementById(
				`guest-first-name-${num}`,
			) as HTMLInputElement | null;
			const ln = document.getElementById(
				`guest-last-name-${num}`,
			) as HTMLInputElement | null;
			const legacyName = document.getElementById(
				`guest-name-${num}`,
			) as HTMLInputElement | null;
			if (fn && ln && legacyName) {
				legacyName.value = `${fn.value.trim()} ${ln.value.trim()}`.trim();
			}
		}

		// Encode as application/x-www-form-urlencoded to avoid multipart/form-data
		const formData = new URLSearchParams(
			new FormData(form) as unknown as Record<string, string>,
		);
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

			const result = (await response.json()) as Record<string, unknown>;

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
						localStorage.setItem(`stay_reg_code_${effectiveUid}`, "completed");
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
					} else if (typeof result.guide_url === "string" && result.guide_url) {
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
