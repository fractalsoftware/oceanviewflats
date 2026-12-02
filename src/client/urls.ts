const TRUSTED_PAYMENT_HOST_SUFFIXES: readonly string[] = [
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

/**
 * Sanitizes internal or external links assigned to anchor `href` attributes.
 * Blocks `javascript:`, `data:`, `vbscript:`, and protocol-relative `//` or `/\` URLs.
 */
export function sanitizeUrl(rawUrl: unknown, origin?: string): string {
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

/**
 * Trusted HTTPS hostname allowlist sanitizer for external payment and Cash Voucher redirects
 * (Mercado Pago, PSE, ACH Colombia, Efecty).
 */
export function sanitizeTrustedPaymentUrl(rawUrl: unknown): string | null {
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

/**
 * Builds a sanitized HTTPS Airbnb room booking URL bound to selected check-in and check-out dates.
 */
export function buildSafeAirbnbBookingUrl(
	rawUrl: unknown,
	checkInDate: string,
	checkOutDate: string,
): string | null {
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
