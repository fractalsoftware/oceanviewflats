import { addCalendarDaysIso, diffCalendarDays } from "../calendar";
import { createCaptchaController } from "../captcha";
import {
	getTodayCotDateString,
	readPageConfig,
	resolveApiBase,
	resolveLang,
	translate,
} from "../runtime";
import {
	buildInquiryDemandSignal,
	classifyContactErrorCode,
	trackAnalyticsEvent,
	trackAnalyticsGoal,
} from "../telemetry";

// Contact Inquiry Form Logic
document.addEventListener("DOMContentLoaded", () => {
	const form = document.getElementById(
		"contact-form",
	) as HTMLFormElement | null;
	if (!form) return;

	const pageConfig = readPageConfig();

	const btnSubmit = document.getElementById(
		"submit-button",
	) as HTMLButtonElement | null;
	const txtSubmit = document.getElementById("submit-text");
	const msgBox = document.getElementById("form-message");
	const checkInInput = document.getElementById(
		"check-in",
	) as HTMLInputElement | null;
	const checkOutInput = document.getElementById(
		"check-out",
	) as HTMLInputElement | null;
	const captchaLabel = document.getElementById("captcha-label");
	const captchaChallenge = document.getElementById(
		"captcha-challenge",
	) as HTMLInputElement | null;
	const captchaResponse = document.getElementById(
		"captcha-response",
	) as HTMLInputElement | null;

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

	function showMsg(message: string, isSuccess: boolean): void {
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
				if (checkOutInput.value && checkOutInput.value <= checkInInput.value) {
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

		const nameVal = (
			(document.getElementById("name") as HTMLInputElement | null)?.value || ""
		).trim();
		const emailVal = (
			(document.getElementById("email") as HTMLInputElement | null)?.value || ""
		).trim();
		const phoneVal = (
			(document.getElementById("phone-number") as HTMLInputElement | null)
				?.value || ""
		).trim();
		const messageVal = (
			(document.getElementById("message") as HTMLTextAreaElement | null)
				?.value || ""
		).trim();
		const captchaVal = (captchaResponse?.value || "").trim();
		const privacyConsent = document.getElementById(
			"privacy-consent",
		) as HTMLInputElement | null;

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

		// Encode as application/x-www-form-urlencoded to avoid multipart/form-data
		const formData = new URLSearchParams(
			new FormData(form) as unknown as Record<string, string>,
		);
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

			let result: Record<string, unknown> | null = null;
			try {
				result = (await response.json()) as Record<string, unknown>;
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
						demandSignal || undefined,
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
			trackAnalyticsEvent("Contact Form", "Submission Error", "network_error");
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
