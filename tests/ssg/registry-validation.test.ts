import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import test from "node:test";
import vm from "node:vm";
import { getClientDictionaryForPage, LANGUAGES } from "../../src/config/pages";
import { dict } from "../../src/i18n/dict";

const PUBLIC_DIR = path.join(process.cwd(), "public");
const DIST_DIR = path.join(process.cwd(), "dist");

type Listener = (event?: Record<string, unknown>) => unknown;

interface MockElement {
	id: string;
	tagName: string;
	type: string;
	name: string;
	value: string;
	checked: boolean;
	disabled: boolean;
	required: boolean;
	textContent: string;
	href: string;
	className: string;
	focused: boolean;
	validity: { badInput: boolean };
	attributes: Map<string, string>;
	listeners: Map<string, Listener[]>;
	children: MockElement[];
	classList: {
		add: (...tokens: string[]) => void;
		remove: (...tokens: string[]) => void;
		contains: (token: string) => boolean;
	};
	setAttribute: (name: string, val: string) => void;
	getAttribute: (name: string) => string | null;
	removeAttribute: (name: string) => void;
	hasAttribute: (name: string) => boolean;
	addEventListener: (evt: string, fn: Listener) => void;
	removeEventListener: (evt: string, fn: Listener) => void;
	dispatchEvent: (evt: Record<string, unknown>) => void;
	focus: () => void;
	scrollIntoView: () => void;
	querySelectorAll: (selector: string) => MockElement[];
}

function createMockElement(
	id: string,
	tagName = "DIV",
	initialClasses: string[] = [],
): MockElement {
	const classSet = new Set<string>(initialClasses);
	const attributes = new Map<string, string>();
	const listeners = new Map<string, Listener[]>();

	const el: MockElement = {
		id,
		tagName: tagName.toUpperCase(),
		type: tagName.toUpperCase() === "INPUT" ? "text" : "",
		name: "",
		value: "",
		checked: false,
		disabled: false,
		required: false,
		textContent: "",
		href: "",
		focused: false,
		validity: { badInput: false },
		attributes,
		listeners,
		children: [],
		get className() {
			return Array.from(classSet).join(" ");
		},
		set className(val: string) {
			classSet.clear();
			for (const token of String(val || "")
				.split(/\s+/)
				.filter(Boolean)) {
				classSet.add(token);
			}
		},
		classList: {
			add: (...tokens: string[]) => {
				for (const t of tokens) classSet.add(t);
			},
			remove: (...tokens: string[]) => {
				for (const t of tokens) classSet.delete(t);
			},
			contains: (token: string) => classSet.has(token),
		},
		setAttribute(name: string, val: string) {
			attributes.set(name, String(val));
			if (name === "disabled") el.disabled = true;
			if (name === "required") el.required = true;
			if (name === "name") el.name = String(val);
			if (name === "type") el.type = String(val);
			if (name === "href") el.href = String(val);
		},
		getAttribute(name: string) {
			return attributes.has(name) ? (attributes.get(name) ?? null) : null;
		},
		removeAttribute(name: string) {
			attributes.delete(name);
			if (name === "disabled") el.disabled = false;
			if (name === "required") el.required = false;
		},
		hasAttribute(name: string) {
			return attributes.has(name);
		},
		addEventListener(evt: string, fn: Listener) {
			const list = listeners.get(evt) ?? [];
			list.push(fn);
			listeners.set(evt, list);
		},
		removeEventListener(evt: string, fn: Listener) {
			const list = listeners.get(evt) ?? [];
			const idx = list.indexOf(fn);
			if (idx >= 0) list.splice(idx, 1);
			listeners.set(evt, list);
		},
		dispatchEvent(evt: Record<string, unknown>) {
			const evtName = String(evt.type || "");
			const list = [...(listeners.get(evtName) ?? [])];
			for (const fn of list) {
				fn({ target: el, preventDefault: () => {}, ...evt });
			}
		},
		focus() {
			el.focused = true;
		},
		scrollIntoView() {},
		querySelectorAll(selector: string) {
			if (selector === "input, select") {
				return el.children.filter(
					(c) => c.tagName === "INPUT" || c.tagName === "SELECT",
				);
			}
			if (
				selector ===
				'input:not([disabled]):not([type="hidden"]), select:not([disabled])'
			) {
				return el.children.filter((c) => {
					if (c.disabled || c.hasAttribute("disabled")) return false;
					if (c.tagName === "SELECT") return true;
					return c.tagName === "INPUT" && c.type !== "hidden";
				});
			}
			return [];
		},
	};

	return el;
}

type FetchResponseMock = {
	ok: boolean;
	status: number;
	json: () => Promise<unknown>;
};

function createMockFetchHandler(overrides: {
	lookupResponse?: FetchResponseMock;
	submitResponse?: FetchResponseMock;
}) {
	return async (url: string): Promise<FetchResponseMock> => {
		if (url.includes("action=captcha")) {
			return {
				ok: true,
				status: 200,
				json: async () => ({ challenge: "2 + 3", signature: "sig_test" }),
			};
		}
		if (url.includes("registry-lookup.php")) {
			return (
				overrides.lookupResponse ?? {
					ok: true,
					status: 200,
					json: async () => ({
						success: true,
						status: "success",
						reservation: {
							property_id: "1707",
							check_in: "2027-02-10",
							check_out: "2027-02-15",
							guest_name: "Maria Gomez",
							max_guests: 6,
							registry_completed: false,
						},
					}),
				}
			);
		}
		return (
			overrides.submitResponse ?? {
				ok: true,
				status: 200,
				json: async () => ({
					success: true,
					reservation_code: "ovf_test_421",
					guide_url: "https://www.oceanviewflats.com/guide/?code=ovf_test_421",
				}),
			}
		);
	};
}

async function createRegistryTestHarness(options: {
	href?: string;
	lang?: (typeof LANGUAGES)[number];
	i18nOverrides?: Record<string, string>;
	fetchHandler?: (
		url: string,
		init?: Record<string, unknown>,
	) => Promise<FetchResponseMock>;
}) {
	const lang = options.lang ?? "en";
	const href =
		options.href ??
		"https://www.oceanviewflats.com/registry/?code=ovf_test_421&property=1707&check_in=2027-02-10&check_out=2027-02-15";
	const parsedUrl = new URL(href);
	const domListeners = new Map<string, Listener[]>();
	const elements = new Map<string, MockElement>();
	const register = (el: MockElement) => {
		elements.set(el.id, el);
		return el;
	};

	const pageConfigPayload = {
		pageId: "registry",
		lang,
		assetPrefix: "../",
		apiBase: "../api/",
		minorDocTypes: ["Tarjeta de Identidad", "Registro Civil"],
		routes: { guide: lang === "en" ? "guide/" : `guide/${lang}.html` },
		i18n: {
			...getClientDictionaryForPage("registry", dict[lang]),
			...options.i18nOverrides,
		},
	};

	const configEl = register(createMockElement("ovf-page-config", "SCRIPT"));
	configEl.textContent = JSON.stringify(pageConfigPayload);

	const form = register(createMockElement("registry-form", "FORM"));
	form.setAttribute("action", "../api/registry-processor.php");
	const submitBtn = register(createMockElement("submit-button", "BUTTON"));
	const submitText = register(createMockElement("submit-text", "SPAN"));
	submitText.textContent = "Complete Guest Registration";
	const msgBox = register(createMockElement("form-message", "DIV", ["hidden"]));
	register(createMockElement("success-overlay", "DIV", ["hidden"]));
	register(createMockElement("display-property", "SPAN"));
	register(createMockElement("display-check-in", "SPAN"));
	register(createMockElement("display-check-out", "SPAN"));
	register(createMockElement("hidden-property", "INPUT"));
	register(createMockElement("hidden-check-in", "INPUT"));
	register(createMockElement("hidden-check-out", "INPUT"));
	register(createMockElement("hidden-reservation-code", "INPUT"));
	register(createMockElement("btn-unlocked-guide", "A"));
	register(createMockElement("success-desc", "P"));
	register(createMockElement("add-guest-button", "BUTTON"));

	const guestCountInput = register(
		createMockElement("guest-count-input", "INPUT"),
	);
	guestCountInput.type = "hidden";
	guestCountInput.name = "guest_count";
	guestCountInput.value = "1";

	const captchaLabel = register(createMockElement("captcha-label", "LABEL"));
	captchaLabel.textContent = "Solve math";
	const captchaChallenge = register(
		createMockElement("captcha-challenge", "INPUT"),
	);
	captchaChallenge.type = "hidden";
	captchaChallenge.name = "captcha_challenge";
	const captchaResponse = register(
		createMockElement("captcha-response", "INPUT", [
			"border",
			"border-slate-200",
		]),
	);
	captchaResponse.type = "number";
	captchaResponse.name = "captcha_response";
	captchaResponse.setAttribute("required", "required");
	captchaResponse.value = "9";

	register(
		createMockElement("privacy-consent-container", "DIV", [
			"border",
			"border-slate-100",
		]),
	);
	const privacyConsent = register(
		createMockElement("privacy-consent", "INPUT", [
			"rounded",
			"border-slate-300",
		]),
	);
	privacyConsent.type = "checkbox";
	privacyConsent.name = "privacy_consent";
	privacyConsent.setAttribute("required", "required");
	privacyConsent.checked = true;

	register(
		createMockElement("minor-attestation-container", "DIV", [
			"hidden",
			"border",
			"border-amber-200",
		]),
	);
	const minorConsent = register(
		createMockElement("minor-guardian-consent", "INPUT", [
			"rounded",
			"border-amber-400",
		]),
	);
	minorConsent.type = "checkbox";
	minorConsent.name = "minor_guardian_consent";
	minorConsent.setAttribute("disabled", "disabled");

	const allFormInputs: MockElement[] = [
		captchaResponse,
		privacyConsent,
		minorConsent,
	];

	for (let num = 1; num <= 12; num++) {
		const card = register(
			createMockElement(
				`guest-card-${num}`,
				"DIV",
				num === 1 ? [] : ["hidden"],
			),
		);
		const fn = register(
			createMockElement(`guest-first-name-${num}`, "INPUT", [
				"border",
				"border-slate-200",
			]),
		);
		fn.name = `guest_first_name_${num}`;
		const ln = register(
			createMockElement(`guest-last-name-${num}`, "INPUT", [
				"border",
				"border-slate-200",
			]),
		);
		ln.name = `guest_last_name_${num}`;
		const legacyName = register(
			createMockElement(`guest-name-${num}`, "INPUT"),
		);
		legacyName.type = "hidden";
		legacyName.name = `guest_name_${num}`;
		const phone = register(
			createMockElement(`guest-phone-${num}`, "INPUT", [
				"border",
				"border-slate-200",
			]),
		);
		phone.type = "tel";
		phone.name = `guest_phone_${num}`;
		const country = register(
			createMockElement(`guest-country-${num}`, "SELECT", [
				"border",
				"border-slate-200",
			]),
		);
		country.name = `guest_country_${num}`;
		country.value = "COLOMBIA";
		const age = register(
			createMockElement(`guest-age-${num}`, "INPUT", [
				"border",
				"border-slate-200",
			]),
		);
		age.type = "number";
		age.name = `guest_age_${num}`;
		const docType = register(
			createMockElement(`guest-doc-type-${num}`, "SELECT", [
				"border",
				"border-slate-200",
			]),
		);
		docType.name = `guest_doc_type_${num}`;
		docType.value = "Passport";
		const docNum = register(
			createMockElement(`guest-doc-num-${num}`, "INPUT", [
				"border",
				"border-slate-200",
			]),
		);
		docNum.name = `guest_doc_num_${num}`;

		const cardInputs: MockElement[] = [
			fn,
			ln,
			legacyName,
			phone,
			country,
			age,
			docType,
			docNum,
		];

		if (num === 1) {
			const email = register(
				createMockElement("guest-email-1", "INPUT", [
					"border",
					"border-slate-200",
				]),
			);
			email.type = "email";
			email.name = "guest_email_1";
			email.value = "guest@example.com";
			fn.value = "Maria";
			ln.value = "Gomez";
			phone.value = "+573001234567";
			age.value = "34";
			docNum.value = "AB123456";
			cardInputs.splice(3, 0, email);
		}

		card.children.push(...cardInputs);
		allFormInputs.push(...cardInputs);
	}
	form.children.push(...allFormInputs);

	const fetchCalls: Array<{ url: string; init?: Record<string, unknown> }> = [];
	const mockFetch = async (url: string, init?: Record<string, unknown>) => {
		fetchCalls.push({ url, init });
		if (options.fetchHandler) {
			return options.fetchHandler(url, init);
		}
		if (url.includes("action=captcha")) {
			return {
				ok: true,
				status: 200,
				json: async () => ({ challenge: "4 + 5", signature: "sig_test" }),
			};
		}
		if (url.includes("registry-lookup.php")) {
			return {
				ok: true,
				status: 200,
				json: async () => ({
					success: true,
					status: "success",
					reservation: {
						property_id: "1707",
						check_in: "2027-02-10",
						check_out: "2027-02-15",
						guest_name: "Maria Gomez",
						max_guests: 6,
						registry_completed: false,
					},
				}),
			};
		}
		return {
			ok: true,
			status: 200,
			json: async () => ({
				success: true,
				reservation_code: "ovf_test_421",
				guide_url: "https://www.oceanviewflats.com/guide/?code=ovf_test_421",
			}),
		};
	};

	const windowObj: Record<string, unknown> = {
		location: {
			href: parsedUrl.href,
			origin: parsedUrl.origin,
			pathname: parsedUrl.pathname,
			search: parsedUrl.search,
			hash: parsedUrl.hash,
		},
		scrollTo: () => {},
		setTimeout: (fn: () => void) => {
			fn();
			return 0;
		},
	};

	const documentObj = {
		documentElement: { lang },
		getElementById: (id: string) => elements.get(id) ?? null,
		addEventListener: (evt: string, fn: Listener) => {
			const list = domListeners.get(evt) ?? [];
			list.push(fn);
			domListeners.set(evt, list);
		},
	};

	class MockFormData {
		private entries: Array<[string, string]> = [];
		constructor(targetForm: MockElement) {
			for (const c of targetForm.children) {
				if (c.disabled || c.hasAttribute("disabled") || !c.name) continue;
				if (c.type === "checkbox" && !c.checked) continue;
				this.entries.push([
					c.name,
					c.value || (c.type === "checkbox" ? "1" : ""),
				]);
			}
		}
		[Symbol.iterator]() {
			return this.entries[Symbol.iterator]();
		}
	}

	const sandbox = vm.createContext({
		window: windowObj,
		document: documentObj,
		fetch: mockFetch,
		URL,
		URLSearchParams,
		FormData: MockFormData,
		Intl,
		console: { log: () => {}, warn: () => {}, error: () => {} },
		setTimeout: windowObj.setTimeout,
	});

	const pageConfigCode = fs.readFileSync(
		path.join(PUBLIC_DIR, "js", "page-config.js"),
		"utf-8",
	);
	const registryCode = fs.readFileSync(
		path.join(PUBLIC_DIR, "js", "registry.js"),
		"utf-8",
	);

	vm.runInContext(pageConfigCode, sandbox);
	vm.runInContext(registryCode, sandbox);

	for (const fn of domListeners.get("DOMContentLoaded") ?? []) {
		fn({ type: "DOMContentLoaded" });
	}
	await new Promise((r) => setTimeout(r, 15));
	// Solve captcha after initial async captcha.load() clears captchaResponse
	captchaResponse.value = "5";

	async function submitForm() {
		for (const fn of form.listeners.get("submit") ?? []) {
			await fn({ type: "submit", preventDefault: () => {} });
		}
		await new Promise((r) => setTimeout(r, 10));
	}

	return {
		elements,
		form,
		msgBox,
		submitBtn,
		submitText,
		fetchCalls,
		submitForm,
	};
}

test("#421 surfaces backend `error` and `errors[0]` payloads on submission failure instead of hiding them behind generic fallback", async () => {
	const harnessWithError = await createRegistryTestHarness({
		fetchHandler: createMockFetchHandler({
			submitResponse: {
				ok: false,
				status: 400,
				json: async () => ({
					success: false,
					error: "Incorrect answer to the security verification question.",
				}),
			},
		}),
	});

	await harnessWithError.submitForm();
	assert.equal(
		harnessWithError.msgBox.textContent,
		"Incorrect answer to the security verification question.",
	);

	const harnessWithErrorsArray = await createRegistryTestHarness({
		fetchHandler: createMockFetchHandler({
			submitResponse: {
				ok: false,
				status: 400,
				json: async () => ({
					success: false,
					errors: ["Please enter a valid age (0-120) for Guest 1."],
				}),
			},
		}),
	});

	await harnessWithErrorsArray.submitForm();
	assert.equal(
		harnessWithErrorsArray.msgBox.textContent,
		"Please enter a valid age (0-120) for Guest 1.",
	);
});

test("#421 surfaces backend `error` text on Reservation UID lookup failure (not_found, concluded, and 429/503)", async () => {
	const notFoundHarness = await createRegistryTestHarness({
		fetchHandler: createMockFetchHandler({
			lookupResponse: {
				ok: false,
				status: 404,
				json: async () => ({
					success: false,
					status: "not_found",
					error: "No reservation found matching this code.",
				}),
			},
		}),
	});

	assert.equal(
		notFoundHarness.msgBox.textContent,
		"No reservation found matching this code.",
	);

	const concludedHarness = await createRegistryTestHarness({
		fetchHandler: createMockFetchHandler({
			lookupResponse: {
				ok: false,
				status: 403,
				json: async () => ({
					success: false,
					status: "concluded",
					error: "This reservation has concluded and registration is closed.",
				}),
			},
		}),
	});

	assert.equal(
		concludedHarness.msgBox.textContent,
		"This reservation has concluded and registration is closed.",
	);

	const rateLimitHarness = await createRegistryTestHarness({
		fetchHandler: createMockFetchHandler({
			lookupResponse: {
				ok: false,
				status: 429,
				json: async () => ({
					success: false,
					error: "Too many requests. Please wait a few moments and try again.",
				}),
			},
		}),
	});

	assert.equal(
		rateLimitHarness.msgBox.textContent,
		"Too many requests. Please wait a few moments and try again.",
	);
});

test("#421 swaps out neutral border classes for inputs/selects/checkboxes+containers, sets aria-invalid, focuses first invalid field, and restores on edit", async () => {
	const harness = await createRegistryTestHarness({});
	const lastNameInput = harness.elements.get("guest-last-name-1");
	const countrySelect = harness.elements.get("guest-country-1");
	const privacyCheckbox = harness.elements.get("privacy-consent");
	const privacyContainer = harness.elements.get("privacy-consent-container");
	assert.ok(
		lastNameInput && countrySelect && privacyCheckbox && privacyContainer,
	);

	lastNameInput.value = "";
	countrySelect.value = "";
	privacyCheckbox.checked = false;

	await harness.submitForm();

	// Repeated submit must not lose the saved neutral border class
	await harness.submitForm();

	assert.equal(lastNameInput.classList.contains("border-red-400"), true);
	assert.equal(
		lastNameInput.classList.contains("border-slate-200"),
		false,
		"border-slate-200 must be removed while border-red-400 is active so Tailwind CSS cascade does not hide the red border",
	);
	assert.equal(lastNameInput.getAttribute("aria-invalid"), "true");
	assert.equal(lastNameInput.focused, true);

	assert.equal(countrySelect.classList.contains("border-red-400"), true);
	assert.equal(countrySelect.classList.contains("border-slate-200"), false);

	assert.equal(privacyCheckbox.classList.contains("border-red-400"), true);
	assert.equal(privacyCheckbox.classList.contains("ring-2"), true);
	assert.equal(privacyCheckbox.classList.contains("ring-red-400"), true);
	assert.equal(privacyCheckbox.classList.contains("border-slate-300"), false);
	assert.equal(privacyContainer.classList.contains("border-red-400"), true);
	assert.equal(privacyContainer.classList.contains("border-slate-100"), false);
	assert.equal(privacyCheckbox.getAttribute("aria-invalid"), "true");

	// Editing each control restores original border classes and clears aria-invalid
	lastNameInput.value = "Gomez";
	lastNameInput.dispatchEvent({ type: "input" });
	assert.equal(lastNameInput.classList.contains("border-red-400"), false);
	assert.equal(lastNameInput.classList.contains("border-slate-200"), true);
	assert.equal(lastNameInput.getAttribute("aria-invalid"), "false");

	countrySelect.value = "COLOMBIA";
	countrySelect.dispatchEvent({ type: "change" });
	assert.equal(countrySelect.classList.contains("border-red-400"), false);
	assert.equal(countrySelect.classList.contains("border-slate-200"), true);
	assert.equal(countrySelect.getAttribute("aria-invalid"), "false");

	privacyCheckbox.checked = true;
	privacyCheckbox.dispatchEvent({ type: "change" });
	assert.equal(privacyCheckbox.classList.contains("border-red-400"), false);
	assert.equal(privacyCheckbox.classList.contains("ring-2"), false);
	assert.equal(privacyCheckbox.classList.contains("ring-red-400"), false);
	assert.equal(privacyCheckbox.classList.contains("border-slate-300"), true);
	assert.equal(privacyContainer.classList.contains("border-red-400"), false);
	assert.equal(privacyContainer.classList.contains("border-slate-100"), true);
	assert.equal(privacyCheckbox.getAttribute("aria-invalid"), "false");
});

test("#421 compiled dist/css/style.css and dist/registry/index.html emit required red error border and ring utilities", () => {
	const css = fs.readFileSync(path.join(DIST_DIR, "css", "style.css"), "utf-8");
	assert.ok(
		css.includes(".border-red-400"),
		"style.css must include .border-red-400",
	);
	assert.ok(css.includes(".ring-2"), "style.css must include .ring-2");
	assert.ok(
		css.includes(".ring-red-400"),
		"style.css must include .ring-red-400",
	);

	const html = fs.readFileSync(
		path.join(DIST_DIR, "registry", "index.html"),
		"utf-8",
	);
	assert.ok(html.includes('id="privacy-consent-container"'));
	assert.ok(html.includes('id="minor-attestation-container"'));
});

test("#423 handles browser non-numeric Age badInput with per-Guest age error instead of generic missing-required error", async () => {
	const harness = await createRegistryTestHarness({});
	const callsBefore = harness.fetchCalls.length;
	const ageInput = harness.elements.get("guest-age-1");
	assert.ok(ageInput);

	ageInput.value = "";
	ageInput.validity = { badInput: true };
	await harness.submitForm();

	assert.equal(harness.fetchCalls.length, callsBefore);
	assert.equal(
		harness.msgBox.textContent,
		"Please enter a valid age (0–120) for Guest #1.",
	);
	assert.equal(ageInput.classList.contains("border-red-400"), true);
	assert.equal(ageInput.focused, true);
});

test("#423 blocks invalid Age (1990, -1, 35.5) client-side without resetting CAPTCHA and highlights field", async () => {
	for (const badAge of ["1990", "-1", "35.5"]) {
		const harness = await createRegistryTestHarness({});
		const callsBefore = harness.fetchCalls.length;
		const ageInput = harness.elements.get("guest-age-1");
		const captchaInput = harness.elements.get("captcha-response");
		assert.ok(ageInput);
		assert.ok(captchaInput);

		ageInput.value = badAge;
		await harness.submitForm();

		assert.equal(
			harness.fetchCalls.length,
			callsBefore,
			`Age=${badAge} must block before fetch and never reload CAPTCHA`,
		);
		assert.equal(captchaInput.value, "5", "Solved CAPTCHA must remain intact");
		assert.equal(
			harness.msgBox.textContent,
			"Please enter a valid age (0–120) for Guest #1.",
		);
		assert.equal(ageInput.classList.contains("border-red-400"), true);
		assert.equal(ageInput.classList.contains("border-slate-200"), false);
		assert.equal(ageInput.getAttribute("aria-invalid"), "true");
		assert.equal(ageInput.focused, true);
	}
});

test("#423 blocks invalid Document Number (<2 or >50 chars), Phone (>30 chars), and combined Name (>100 chars) client-side for Guest #1 and Guest #2", async () => {
	// 1-char Document Number on Guest #1
	{
		const harness = await createRegistryTestHarness({});
		const callsBefore = harness.fetchCalls.length;
		const docInput = harness.elements.get("guest-doc-num-1");
		assert.ok(docInput);
		docInput.value = "5";
		await harness.submitForm();

		assert.equal(harness.fetchCalls.length, callsBefore);
		assert.equal(
			harness.msgBox.textContent,
			"Please enter a valid document number for Guest #1 (2–50 characters).",
		);
		assert.equal(docInput.classList.contains("border-red-400"), true);
		assert.equal(docInput.classList.contains("border-slate-200"), false);
		assert.equal(docInput.focused, true);
	}

	// 51-char Document Number on Guest #1
	{
		const harness = await createRegistryTestHarness({});
		const callsBefore = harness.fetchCalls.length;
		const docInput = harness.elements.get("guest-doc-num-1");
		assert.ok(docInput);
		docInput.value = "A".repeat(51);
		await harness.submitForm();

		assert.equal(harness.fetchCalls.length, callsBefore);
		assert.equal(
			harness.msgBox.textContent,
			"Please enter a valid document number for Guest #1 (2–50 characters).",
		);
		assert.equal(docInput.classList.contains("border-red-400"), true);
	}

	// Phone > 30 chars on Guest #1
	{
		const harness = await createRegistryTestHarness({});
		const callsBefore = harness.fetchCalls.length;
		const phoneInput = harness.elements.get("guest-phone-1");
		assert.ok(phoneInput);
		phoneInput.value = "+57 300 123 4567 ext 12345678901";
		await harness.submitForm();

		assert.equal(harness.fetchCalls.length, callsBefore);
		assert.equal(
			harness.msgBox.textContent,
			"Please provide a valid phone number for the primary guest.",
		);
		assert.equal(phoneInput.classList.contains("border-red-400"), true);
		assert.equal(phoneInput.classList.contains("border-slate-200"), false);
	}

	// Combined Name > 100 chars on Guest #1
	{
		const harness = await createRegistryTestHarness({});
		const callsBefore = harness.fetchCalls.length;
		const fnInput = harness.elements.get("guest-first-name-1");
		const lnInput = harness.elements.get("guest-last-name-1");
		assert.ok(fnInput);
		assert.ok(lnInput);
		fnInput.value = "A".repeat(60);
		lnInput.value = "B".repeat(45);
		await harness.submitForm();

		assert.equal(harness.fetchCalls.length, callsBefore);
		assert.equal(
			harness.msgBox.textContent,
			"Please enter a valid name for Guest #1 (2–100 characters).",
		);
		assert.equal(fnInput.classList.contains("border-red-400"), true);
		assert.equal(lnInput.classList.contains("border-red-400"), true);
		assert.equal(fnInput.focused, true);
	}

	// Additional Guest #2: phone > 30 chars and age > 120
	{
		const harness = await createRegistryTestHarness({});
		const addBtn = harness.elements.get("add-guest-button");
		assert.ok(addBtn);
		addBtn.dispatchEvent({ type: "click" });

		const fn2 = harness.elements.get("guest-first-name-2");
		const ln2 = harness.elements.get("guest-last-name-2");
		const age2 = harness.elements.get("guest-age-2");
		const doc2 = harness.elements.get("guest-doc-num-2");
		const phone2 = harness.elements.get("guest-phone-2");
		assert.ok(fn2 && ln2 && age2 && doc2 && phone2);

		fn2.value = "Carlos";
		ln2.value = "Gomez";
		age2.value = "28";
		doc2.value = "PA998877";
		phone2.value = "1".repeat(31);

		const callsBefore = harness.fetchCalls.length;
		await harness.submitForm();

		assert.equal(harness.fetchCalls.length, callsBefore);
		assert.equal(
			harness.msgBox.textContent,
			"Please enter a valid phone number for Guest #2 (6–30 characters).",
		);
		assert.equal(phone2.classList.contains("border-red-400"), true);

		// Fix phone2, set invalid age on Guest #2
		phone2.value = "+573001112233";
		phone2.dispatchEvent({ type: "input" });
		age2.value = "125";
		await harness.submitForm();

		assert.equal(harness.fetchCalls.length, callsBefore);
		assert.equal(
			harness.msgBox.textContent,
			"Please enter a valid age (0–120) for Guest #2.",
		);
		assert.equal(age2.classList.contains("border-red-400"), true);
	}
});

test("#423 allows age 0 (infant) while preserving reactive Minor Guardian Attestation", async () => {
	const harness = await createRegistryTestHarness({});
	const ageInput = harness.elements.get("guest-age-1");
	const minorBox = harness.elements.get("minor-guardian-consent");
	assert.ok(ageInput && minorBox);

	ageInput.value = "0";
	ageInput.dispatchEvent({ type: "input" });
	minorBox.checked = false;

	await harness.submitForm();
	assert.equal(harness.msgBox.textContent, dict.en.registryErrMinorConsent);
});

test("#423 maintains strict 6-locale dictionary parity and #ovf-page-config exposure for new Guest validation keys", () => {
	const requiredKeys = [
		"registryErrGuestName",
		"registryErrGuestAge",
		"registryErrGuestDoc",
		"registryErrGuestPhone",
	] as const;

	for (const lang of LANGUAGES) {
		const pageDict = getClientDictionaryForPage("registry", dict[lang]);
		for (const key of requiredKeys) {
			const val = pageDict[key];
			assert.equal(
				typeof val,
				"string",
				`${lang}: ${key} must be exposed in registry pageConfig.i18n`,
			);
			assert.ok(
				val.trim().length > 0 && val.includes("{num}"),
				`${lang}: ${key} must be non-empty and include {num} placeholder, got: ${val}`,
			);
		}
	}
});
