import { resolveGuideUrl, resolveRegistryUrl } from "../routes";
import {
	readPageConfig,
	resolveLang,
	syncLanguageSwitcherQuery,
	translate,
} from "../runtime";
import { sanitizeTrustedPaymentUrl } from "../urls";

// Booking Confirmation & Pending Screen Reservation UID & Cash Voucher Hydration
document.addEventListener("DOMContentLoaded", () => {
	const refBox = document.getElementById("booking-reference-box");
	const uidDisplay = document.getElementById("display-reservation-code");
	const copyBtn = document.getElementById("btn-copy-reservation-code");
	const copyFeedback = document.getElementById("copy-code-feedback");
	const btnRegistry = document.getElementById(
		"btn-booking-registry",
	) as HTMLAnchorElement | null;
	const btnGuide = document.getElementById(
		"btn-booking-guide",
	) as HTMLAnchorElement | null;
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
			console.warn("Unable to read reservation UID from sessionStorage:", err);
		}
	}

	if (reservationUid) {
		if (typeof sessionStorage !== "undefined") {
			try {
				sessionStorage.setItem("ovf_last_reservation_code", reservationUid);
			} catch (err) {
				console.warn("Unable to save reservation UID to sessionStorage:", err);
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
						}, 2000);
					}
				}
			});
		}

		if (btnRegistry) {
			const nextRegistryHref = pageConfig.routes?.registry
				? resolveRegistryUrl(pageConfig, lang, { reservationUid })
				: (() => {
						const baseHref = (
							btnRegistry.getAttribute("href") ||
							btnRegistry.href ||
							""
						).split("?")[0];
						return baseHref
							? `${baseHref}?code=${encodeURIComponent(reservationUid)}`
							: "";
					})();
			if (nextRegistryHref) {
				btnRegistry.setAttribute("href", nextRegistryHref);
				btnRegistry.href = nextRegistryHref;
			}
		}

		if (btnGuide) {
			const nextGuideHref = pageConfig.routes?.guide
				? resolveGuideUrl(pageConfig, lang, reservationUid)
				: (() => {
						const baseHref = (
							btnGuide.getAttribute("href") ||
							btnGuide.href ||
							""
						).split("?")[0];
						return baseHref
							? `${baseHref}?code=${encodeURIComponent(reservationUid)}`
							: "";
					})();
			if (nextGuideHref) {
				btnGuide.setAttribute("href", nextGuideHref);
				btnGuide.href = nextGuideHref;
			}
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
