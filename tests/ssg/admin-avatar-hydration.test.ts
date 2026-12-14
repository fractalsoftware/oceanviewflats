import assert from "node:assert/strict";
import crypto from "node:crypto";
import fs from "node:fs";
import path from "node:path";
import test from "node:test";
import vm from "node:vm";

type EventListenerEntry = {
	listener: (event: MockEvent) => void;
	capture: boolean;
};

class MockEvent {
	type: string;
	bubbles: boolean;
	key: string;
	target: MockNode | null = null;
	currentTarget: MockNode | null = null;
	relatedTarget: MockNode | null = null;
	detail: Record<string, unknown>;
	defaultPrevented = false;

	constructor(
		type: string,
		init: {
			bubbles?: boolean;
			key?: string;
			relatedTarget?: MockNode | null;
			detail?: Record<string, unknown>;
		} = {},
	) {
		this.type = type;
		this.bubbles = init.bubbles ?? true;
		this.key = init.key ?? "";
		this.relatedTarget = init.relatedTarget ?? null;
		this.detail = init.detail ?? {};
	}

	preventDefault(): void {
		this.defaultPrevented = true;
	}
}

class MockClassList {
	private classes: Set<string>;

	constructor(initialClasses: string[] = []) {
		this.classes = new Set(initialClasses.filter(Boolean));
	}

	add(...tokens: string[]): void {
		for (const token of tokens) {
			if (token) this.classes.add(token);
		}
	}

	remove(...tokens: string[]): void {
		for (const token of tokens) {
			this.classes.delete(token);
		}
	}

	contains(token: string): boolean {
		return this.classes.has(token);
	}

	toString(): string {
		return Array.from(this.classes).join(" ");
	}
}

class MockNode {
	tagName: string;
	parentElement: MockNode | null = null;
	children: MockNode[] = [];
	classList: MockClassList;
	style: Record<string, string> = {};
	dataset: Record<string, string> = {};
	value = "";
	disabled = false;
	textContent = "";
	form: MockNode | null = null;
	private attributes = new Map<string, string>();
	private listeners = new Map<string, EventListenerEntry[]>();
	private ownerDoc: MockDocument | null = null;

	constructor(
		tagName: string,
		attrs: Record<string, string> = {},
		ownerDoc: MockDocument | null = null,
		initialText = "",
	) {
		this.tagName = tagName.toUpperCase();
		this.ownerDoc = ownerDoc;
		this.textContent = initialText;
		const classAttr = attrs.class ?? "";
		this.classList = new MockClassList(classAttr.split(/\s+/));
		for (const [key, val] of Object.entries(attrs)) {
			if (key !== "class") {
				this.attributes.set(key, val);
			}
		}
	}

	get id(): string {
		return this.attributes.get("id") ?? "";
	}

	set id(val: string) {
		this.attributes.set("id", val);
	}

	get className(): string {
		return this.classList.toString();
	}

	set className(val: string) {
		this.classList = new MockClassList(String(val).split(/\s+/));
	}

	setOwnerDocument(doc: MockDocument): void {
		this.ownerDoc = doc;
		for (const child of this.children) {
			child.setOwnerDocument(doc);
		}
	}

	appendChild(child: MockNode): MockNode {
		child.parentElement = this;
		if (this.ownerDoc) {
			child.setOwnerDocument(this.ownerDoc);
		}
		this.children.push(child);
		return child;
	}

	replaceChildren(...nodes: MockNode[]): void {
		for (const existing of this.children) {
			existing.parentElement = null;
		}
		this.children = [];
		this.textContent = "";
		for (const node of nodes) {
			this.appendChild(node);
		}
	}

	getAttribute(name: string): string | null {
		if (name === "class") {
			return this.classList.toString();
		}
		return this.attributes.has(name)
			? (this.attributes.get(name) ?? null)
			: null;
	}

	setAttribute(name: string, val: string): void {
		if (name === "class") {
			this.className = val;
			return;
		}
		this.attributes.set(name, String(val));
	}

	removeAttribute(name: string): void {
		this.attributes.delete(name);
	}

	hasAttribute(name: string): boolean {
		return this.attributes.has(name);
	}

	contains(other: MockNode | null): boolean {
		let cur = other;
		while (cur) {
			if (cur === this) return true;
			cur = cur.parentElement;
		}
		return false;
	}

	matches(selector: string): boolean {
		const parts = selector
			.split(",")
			.map((s) => s.trim())
			.filter(Boolean);
		return parts.some((part) => this.matchesSingleSelector(part));
	}

	private matchesSingleSelector(selector: string): boolean {
		let remaining = selector;

		const tagMatch = remaining.match(/^[a-zA-Z][a-zA-Z0-9-]*/);
		if (tagMatch) {
			if (this.tagName !== tagMatch[0].toUpperCase()) return false;
			remaining = remaining.slice(tagMatch[0].length);
		}

		const idMatch = remaining.match(/^#([a-zA-Z0-9_-]+)/);
		if (idMatch) {
			if (this.id !== idMatch[1]) return false;
			remaining = remaining.slice(idMatch[0].length);
		}

		const attrRegex = /\[([a-zA-Z0-9_-]+)(?:="([^"]*)")?\]/g;
		let match: RegExpExecArray | null = attrRegex.exec(remaining);
		while (match !== null) {
			const attrName = match[1];
			const expectedValue = match[2];
			if (!this.hasAttribute(attrName)) return false;
			if (
				expectedValue !== undefined &&
				this.getAttribute(attrName) !== expectedValue
			) {
				return false;
			}
			match = attrRegex.exec(remaining);
		}

		const stripped = remaining.replace(attrRegex, "");
		return stripped.trim() === "";
	}

	closest(selector: string): MockNode | null {
		let cur: MockNode | null = this;
		while (cur) {
			if (cur.matches(selector)) return cur;
			cur = cur.parentElement;
		}
		return null;
	}

	querySelectorAll(selector: string): MockNode[] {
		const matches: MockNode[] = [];
		const visit = (node: MockNode) => {
			for (const child of node.children) {
				if (child.matches(selector)) {
					matches.push(child);
				}
				visit(child);
			}
		};
		visit(this);
		return matches;
	}

	querySelector(selector: string): MockNode | null {
		return this.querySelectorAll(selector)[0] ?? null;
	}

	addEventListener(
		type: string,
		listener: (event: MockEvent) => void,
		options?: boolean | { capture?: boolean },
	): void {
		const capture =
			typeof options === "boolean" ? options : Boolean(options?.capture);
		const list = this.listeners.get(type) ?? [];
		list.push({ listener, capture });
		this.listeners.set(type, list);
	}

	dispatchEvent(_event: MockEvent): boolean {
		return true;
	}

	focus(): void {
		if (this.ownerDoc) {
			this.ownerDoc.activeElement = this;
		}
	}
}

class MockDocument {
	body: MockNode;
	activeElement: MockNode | null = null;
	private listeners = new Map<string, EventListenerEntry[]>();

	constructor() {
		this.body = new MockNode("body", {}, this);
	}

	createElement(tagName: string): MockNode {
		return new MockNode(tagName, {}, this);
	}

	createElementNS(_ns: string, tagName: string): MockNode {
		return new MockNode(tagName, {}, this);
	}

	getElementById(id: string): MockNode | null {
		if (!id) return null;
		const visit = (node: MockNode): MockNode | null => {
			if (node.id === id) return node;
			for (const child of node.children) {
				const found = visit(child);
				if (found) return found;
			}
			return null;
		};
		return visit(this.body);
	}

	querySelectorAll(selector: string): MockNode[] {
		return this.body.querySelectorAll(selector);
	}

	querySelector(selector: string): MockNode | null {
		return this.body.querySelector(selector);
	}

	addEventListener(
		type: string,
		listener: (event: MockEvent) => void,
		options?: boolean | { capture?: boolean },
	): void {
		const capture =
			typeof options === "boolean" ? options : Boolean(options?.capture);
		const list = this.listeners.get(type) ?? [];
		list.push({ listener, capture });
		this.listeners.set(type, list);
	}
}

const VENDORED_AVATAR_PATH = path.resolve(
	process.cwd(),
	"admin/public/assets/random-avatar-generator.js",
);
const ADMIN_JS_PATH = path.resolve(
	process.cwd(),
	"admin/public/assets/admin.js",
);
const VENDORED_AVATAR_SOURCE = fs.readFileSync(VENDORED_AVATAR_PATH, "utf8");
const ADMIN_JS_SOURCE = fs.readFileSync(ADMIN_JS_PATH, "utf8");

/**
 * Mirrors OceanViewFlats\Admin\Views\AdminAvatarData::fromSeed('email:' . strtolower(trim($email)))
 * so client tests cross-check real SHA-256 derived complexity-8 codes against the vendored UMD bundle.
 */
function deriveEmailAvatarData(email: string): string {
	const hash = crypto
		.createHash("sha256")
		.update(`email:${email.trim().toLowerCase()}`)
		.digest();
	const xAxis = hash[0] & 0x7f;
	const yAxis = (hash[1] % 255) + 1;
	const segments = [xAxis.toString(36), yAxis.toString(36)];
	for (let row = 0; row < 8; row += 1) {
		const offset = 2 + row * 3;
		const rgb =
			(hash[offset] << 16) | (hash[offset + 1] << 8) | hash[offset + 2];
		segments.push((rgb & 0xffffff).toString(36));
	}
	return segments.join("-");
}

type SlotSpec = {
	slotName: string;
	avatarData: string | null;
	initials: string;
};

type BootOptions = {
	loadVendoredBundle?: boolean;
	customGenerator?: { getAvatarFromData?: (...args: unknown[]) => unknown };
	slots: SlotSpec[];
};

function bootAvatarHarness(options: BootOptions) {
	const document = new MockDocument();
	const header = document.createElement("header");
	const slotNodes = new Map<string, MockNode>();

	for (const spec of options.slots) {
		const attrs: Record<string, string> = {
			"data-admin-avatar-slot": spec.slotName,
			class:
				"inline-flex items-center justify-center h-8 w-8 rounded-full overflow-hidden",
			"aria-hidden": "true",
		};
		if (spec.avatarData !== null) {
			attrs["data-avatar-data"] = spec.avatarData;
		}
		const slotEl = new MockNode("span", attrs, document, spec.initials);
		header.appendChild(slotEl);
		slotNodes.set(spec.slotName, slotEl);
	}

	document.body.appendChild(header);

	const windowObj: Record<string, unknown> = {
		addEventListener: () => {},
		setTimeout,
		clearTimeout,
		btoa: (input: string) => Buffer.from(input, "latin1").toString("base64"),
	};

	// Browser global `this === window` inside top-level <script> tags
	const sandbox: Record<string, unknown> = {
		window: windowObj,
		document,
		navigator: {},
		console,
		setTimeout,
		clearTimeout,
		HTMLElement: MockNode,
		Event: MockEvent,
		CustomEvent: MockEvent,
	};
	const context = vm.createContext(sandbox);

	if (options.loadVendoredBundle !== false) {
		// Execute the real vendored UMD bundle with `this` bound to `window` (exact browser behavior)
		vm.runInContext(
			`(function(){ ${VENDORED_AVATAR_SOURCE}\n }).call(window);`,
			context,
			{ filename: "admin/public/assets/random-avatar-generator.js" },
		);
	}

	if (options.customGenerator) {
		windowObj.randomAvatarGenerator = options.customGenerator;
	}

	vm.runInContext(ADMIN_JS_SOURCE, context, {
		filename: "admin/public/assets/admin.js",
	});

	return { document, windowObj, slotNodes };
}

test("vendored random-avatar-generator.js + admin.js hydrate all three avatar slots with valid base64 SVG images", () => {
	// Exact code verified from PHP AdminAvatarData::forUser(['email' => 'admin@oceanviewflats.com'])
	const phpDerivedCode = "25-3q-9mj7-6udou-9bzh0-5ro7n-1ea8j-3zsc8-3ae0c-58rli";
	assert.equal(
		deriveEmailAvatarData("admin@oceanviewflats.com"),
		phpDerivedCode,
	);

	const { windowObj, slotNodes } = bootAvatarHarness({
		slots: [
			{
				slotName: "desktop-trigger",
				avatarData: phpDerivedCode,
				initials: "MA",
			},
			{
				slotName: "desktop-menu",
				avatarData: phpDerivedCode,
				initials: "MA",
			},
			{
				slotName: "mobile-drawer",
				avatarData: phpDerivedCode,
				initials: "MA",
			},
		],
	});

	const generator = windowObj.randomAvatarGenerator as
		| { getAvatarFromData?: unknown }
		| undefined;
	assert.equal(
		typeof generator?.getAvatarFromData,
		"function",
		"Vendored UMD bundle must expose window.randomAvatarGenerator.getAvatarFromData.",
	);

	const renderedSrcs = new Set<string>();

	for (const slotName of ["desktop-trigger", "desktop-menu", "mobile-drawer"]) {
		const slot = slotNodes.get(slotName);
		assert.ok(slot, `Missing slot ${slotName}`);
		assert.equal(
			slot.textContent,
			"",
			`SSR initials text in ${slotName} must be replaced once SVG image mounts.`,
		);
		assert.equal(slot.children.length, 1);

		const img = slot.children[0];
		assert.equal(img.tagName, "IMG");
		assert.equal(img.getAttribute("alt"), "");
		assert.equal(img.getAttribute("aria-hidden"), "true");
		assert.equal(img.classList.contains("w-full"), true);
		assert.equal(img.classList.contains("h-full"), true);
		assert.equal(img.classList.contains("object-cover"), true);

		const src = img.getAttribute("src") ?? "";
		assert.ok(
			src.startsWith("data:image/svg+xml;base64,"),
			`Slot ${slotName} must mount a CSP-compatible data:image/svg+xml;base64 URI.`,
		);
		renderedSrcs.add(src);

		const decodedSvg = Buffer.from(
			src.slice("data:image/svg+xml;base64,".length),
			"base64",
		).toString("utf8");
		assert.ok(
			decodedSvg.startsWith(
				'<svg xmlns="http://www.w3.org/2000/svg" width="100%" height="100%" viewBox="0 0 256 256">',
			),
			`Decoded SVG for ${slotName} must be a valid 256x256 SVG document.`,
		);
		assert.ok(decodedSvg.endsWith("</svg>"));
		assert.equal(decodedSvg.includes("NaN"), false);
		assert.equal(decodedSvg.includes("undefined"), false);

		const paths = decodedSvg.match(/<path fill="#[0-9a-f]{6}" d="[^"]*"\/>/g);
		assert.equal(
			paths?.length,
			8,
			"Complexity-8 square avatar must render 8 valid 6-digit hex row <path> elements.",
		);
	}

	assert.equal(
		renderedSrcs.size,
		1,
		"All three avatar slots for the same Admin User must render identical SVG data URIs.",
	);
});

test("distinct Admin User avatarData codes hydrate into distinct valid base64 SVG images", () => {
	const codeAlice = deriveEmailAvatarData("alice@oceanviewflats.com");
	const codeBob = deriveEmailAvatarData("bob@oceanviewflats.com");
	assert.notEqual(codeAlice, codeBob);

	const { slotNodes } = bootAvatarHarness({
		slots: [
			{ slotName: "user-alice", avatarData: codeAlice, initials: "AL" },
			{ slotName: "user-bob", avatarData: codeBob, initials: "BO" },
		],
	});

	const aliceImg = slotNodes.get("user-alice")?.children[0];
	const bobImg = slotNodes.get("user-bob")?.children[0];
	assert.ok(aliceImg && bobImg);
	assert.notEqual(
		aliceImg.getAttribute("src"),
		bobImg.getAttribute("src"),
		"Distinct Admin Users must produce distinct rendered SVG images.",
	);
});

test("admin.js preserves SSR initials intact when random-avatar-generator.js is absent", () => {
	const validCode = deriveEmailAvatarData("fallback@oceanviewflats.com");
	const { slotNodes } = bootAvatarHarness({
		loadVendoredBundle: false,
		slots: [
			{ slotName: "desktop-trigger", avatarData: validCode, initials: "FB" },
			{ slotName: "desktop-menu", avatarData: validCode, initials: "FB" },
			{ slotName: "mobile-drawer", avatarData: validCode, initials: "FB" },
		],
	});

	for (const slotName of ["desktop-trigger", "desktop-menu", "mobile-drawer"]) {
		const slot = slotNodes.get(slotName);
		assert.ok(slot);
		assert.equal(slot.children.length, 0);
		assert.equal(slot.textContent, "FB");
	}
});

test("admin.js rejects malformed or out-of-bounds data-avatar-data and preserves SSR initials while hydrating valid siblings", () => {
	const validCode = deriveEmailAvatarData("valid.sibling@oceanviewflats.com");
	const malformedCases: Array<{ name: string; code: string | null }> = [
		{ name: "missing-attr", code: null },
		{ name: "empty", code: "" },
		{ name: "plain-text", code: "not-valid" },
		{ name: "bang-tokens", code: "!!!-!!!-!!!" },
		{ name: "nan-color-token", code: "0-1-!!!" },
		{ name: "xaxis-oob", code: "3k-1-0-0-0-0-0-0-0-0" }, // 3k_36 = 128 >= 2^7
		{ name: "yaxis-zero", code: "0-0-0-0-0-0-0-0-0-0" }, // yAxis < 1
		{ name: "yaxis-oob", code: "0-74-0-0-0-0-0-0-0-0" }, // 74_36 = 256 >= 2^8
		{ name: "rgb-oob", code: "0-1-9zlim-0-0-0-0-0-0-0" }, // 9zlim_36 = 16777216 > 0xFFFFFF
	];

	const { slotNodes } = bootAvatarHarness({
		slots: [
			...malformedCases.map((entry) => ({
				slotName: entry.name,
				avatarData: entry.code,
				initials: "IN",
			})),
			{ slotName: "valid-sibling", avatarData: validCode, initials: "VS" },
		],
	});

	for (const entry of malformedCases) {
		const slot = slotNodes.get(entry.name);
		assert.ok(slot);
		assert.equal(
			slot.children.length,
			0,
			`Malformed case '${entry.name}' (${String(entry.code)}) must not mount an <img>.`,
		);
		assert.equal(
			slot.textContent,
			"IN",
			`Malformed case '${entry.name}' must preserve SSR initials fallback.`,
		);
	}

	const validSlot = slotNodes.get("valid-sibling");
	assert.ok(validSlot);
	assert.equal(validSlot.children.length, 1);
	assert.equal(validSlot.children[0].tagName, "IMG");
	assert.ok(
		(validSlot.children[0].getAttribute("src") ?? "").startsWith(
			"data:image/svg+xml;base64,",
		),
	);
});

test("admin.js preserves SSR initials when getAvatarFromData throws or returns invalid/NaN SVG output", () => {
	const validCode = deriveEmailAvatarData("error.case@oceanviewflats.com");

	const throwingHarness = bootAvatarHarness({
		loadVendoredBundle: false,
		customGenerator: {
			getAvatarFromData: () => {
				throw new Error("Simulated generator failure");
			},
		},
		slots: [
			{ slotName: "desktop-trigger", avatarData: validCode, initials: "ER" },
		],
	});
	const throwingSlot = throwingHarness.slotNodes.get("desktop-trigger");
	assert.ok(throwingSlot);
	assert.equal(throwingSlot.children.length, 0);
	assert.equal(throwingSlot.textContent, "ER");

	const nanSvgHarness = bootAvatarHarness({
		loadVendoredBundle: false,
		customGenerator: {
			getAvatarFromData: () =>
				'<svg xmlns="http://www.w3.org/2000/svg"><path fill="#000NaN" d=""/></svg>',
		},
		slots: [
			{ slotName: "desktop-trigger", avatarData: validCode, initials: "NN" },
		],
	});
	const nanSlot = nanSvgHarness.slotNodes.get("desktop-trigger");
	assert.ok(nanSlot);
	assert.equal(nanSlot.children.length, 0);
	assert.equal(nanSlot.textContent, "NN");
});
