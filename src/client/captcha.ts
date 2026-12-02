import { resolveApiBase, resolveLang } from "./runtime";
import type { ClientPageConfig } from "./types";

export interface CaptchaDomRefs {
	labelEl: HTMLElement | null;
	challengeInput: HTMLInputElement | null;
	responseInput: HTMLInputElement | null;
}

export interface CaptchaControllerOptions extends CaptchaDomRefs {
	endpointFile: "book-request.php" | "contact-processor.php";
	pageConfig?: ClientPageConfig | null;
	onReset?: () => void;
}

export function createCaptchaController(options: CaptchaControllerOptions) {
	const { endpointFile, pageConfig, labelEl, challengeInput, responseInput } =
		options;
	let signature = "";

	async function load(): Promise<void> {
		if (!labelEl) return;
		options.onReset?.();
		try {
			const currentLang = resolveLang(pageConfig);
			const apiBase = resolveApiBase(pageConfig);
			const response = await fetch(
				`${apiBase}${endpointFile}?action=captcha&lang=${encodeURIComponent(currentLang)}`,
			);
			if (!response.ok) return;
			const data = (await response.json()) as {
				challenge?: string;
				signature?: string;
			};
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

	function getSignature(): string {
		return signature;
	}

	return {
		load,
		getSignature,
	};
}
