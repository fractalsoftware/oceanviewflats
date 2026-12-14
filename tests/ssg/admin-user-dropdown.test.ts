import assert from "node:assert/strict";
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

	toggle(token: string, force?: boolean): boolean {
		if (force === undefined) {
			if (this.classes.has(token)) {
				this.classes.delete(token);
				return false;
			}
			this.classes.add(token);
			return true;
		}
		if (force) {
			this.classes.add(token);
			return true;
		}
		this.classes.delete(token);
		return false;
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
	) {
		this.tagName = tagName.toUpperCase();
		this.ownerDoc = ownerDoc;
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
		if (this.tagName === "FORM") {
			child.form = this;
		} else if (this.form) {
			child.form = this.form;
		}
		this.children.push(child);
		return child;
	}

	removeChild(child: MockNode): MockNode {
		this.children = this.children.filter((c) => c !== child);
		child.parentElement = null;
		return child;
	}

	replaceChildren(...nodes: MockNode[]): void {
		for (const existing of this.children) {
			existing.parentElement = null;
		}
		this.children = [];
		for (const node of nodes) {
			this.appendChild(node);
		}
	}

	getAttribute(name: string): string | null {
		return this.attributes.has(name)
			? (this.attributes.get(name) ?? null)
			: null;
	}

	setAttribute(name: string, val: string): void {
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

	getListeners(
		type: string,
		capture: boolean,
	): Array<(evt: MockEvent) => void> {
		return (this.listeners.get(type) ?? [])
			.filter((entry) => entry.capture === capture)
			.map((entry) => entry.listener);
	}

	dispatchEvent(event: MockEvent): boolean {
		event.target = this;
		const pathNodes: MockNode[] = [];
		let cur: MockNode | null = this;
		while (cur) {
			pathNodes.push(cur);
			cur = cur.parentElement;
		}
		const doc = this.ownerDoc;

		// Capture phase (document -> ancestors -> target)
		if (doc) {
			for (const fn of doc.getListeners(event.type, true)) {
				event.currentTarget = null;
				fn(event);
			}
		}
		for (let i = pathNodes.length - 1; i >= 0; i--) {
			const node = pathNodes[i];
			for (const fn of node.getListeners(event.type, true)) {
				event.currentTarget = node;
				fn(event);
			}
		}

		// Target & bubble phase
		const bubbleLimit = event.bubbles ? pathNodes.length : 1;
		for (let i = 0; i < bubbleLimit; i++) {
			const node = pathNodes[i];
			for (const fn of node.getListeners(event.type, false)) {
				event.currentTarget = node;
				fn(event);
			}
		}

		if (event.bubbles && doc) {
			for (const fn of doc.getListeners(event.type, false)) {
				event.currentTarget = null;
				fn(event);
			}
		}

		return !event.defaultPrevented;
	}

	click(): void {
		this.dispatchEvent(new MockEvent("click", { bubbles: true }));
	}

	focus(): void {
		if (!this.ownerDoc) return;
		const previous = this.ownerDoc.activeElement;
		if (previous === this) return;
		this.ownerDoc.activeElement = this;
		if (previous) {
			previous.dispatchEvent(
				new MockEvent("focusout", { bubbles: true, relatedTarget: this }),
			);
		}
		this.dispatchEvent(
			new MockEvent("focusin", { bubbles: true, relatedTarget: previous }),
		);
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

	getListeners(
		type: string,
		capture: boolean,
	): Array<(evt: MockEvent) => void> {
		return (this.listeners.get(type) ?? [])
			.filter((entry) => entry.capture === capture)
			.map((entry) => entry.listener);
	}

	dispatchEvent(event: MockEvent): boolean {
		for (const fn of this.getListeners(event.type, true)) {
			fn(event);
		}
		for (const fn of this.getListeners(event.type, false)) {
			fn(event);
		}
		return !event.defaultPrevented;
	}
}

const ADMIN_JS_PATH = path.resolve(
	process.cwd(),
	"admin/public/assets/admin.js",
);
const ADMIN_JS_SOURCE = fs.readFileSync(ADMIN_JS_PATH, "utf8");

function bootAdminHeaderHarness(includeHeader = true) {
	const document = new MockDocument();

	let header: MockNode | null = null;
	let navLink: MockNode | null = null;
	let userMenuWrapper: MockNode | null = null;
	let userMenuBtn: MockNode | null = null;
	let userMenuChevron: MockNode | null = null;
	let userMenu: MockNode | null = null;
	let userMenuIdentity: MockNode | null = null;
	let signOutBtn: MockNode | null = null;
	let mobileMenuBtn: MockNode | null = null;
	let mobileMenuIconOpen: MockNode | null = null;
	let mobileMenuIconClose: MockNode | null = null;
	let mobileMenu: MockNode | null = null;

	const main = document.createElement("main");
	const outsideButton = new MockNode("button", {
		id: "outside-action-button",
		type: "button",
	});
	main.appendChild(outsideButton);

	if (includeHeader) {
		header = document.createElement("header");

		navLink = new MockNode("a", {
			href: "/reservations",
			id: "nav-reservations-link",
		});
		header.appendChild(navLink);

		userMenuWrapper = new MockNode("div", {
			id: "admin-user-menu-wrapper",
			class: "hidden lg:flex items-center relative shrink-0",
		});
		userMenuBtn = new MockNode("button", {
			id: "admin-user-menu-button",
			type: "button",
			"aria-haspopup": "menu",
			"aria-expanded": "false",
			"aria-controls": "admin-user-menu",
		});
		userMenuChevron = new MockNode("svg", {
			id: "admin-user-menu-chevron",
			class: "h-4 w-4 text-gray-500 shrink-0 transition-transform duration-150",
		});
		userMenuBtn.appendChild(userMenuChevron);

		userMenu = new MockNode("div", {
			id: "admin-user-menu",
			role: "menu",
			"aria-labelledby": "admin-user-menu-button",
			class: "hidden absolute right-0 top-full mt-2 w-64",
		});
		userMenuIdentity = new MockNode("div", {
			class: "px-4 py-3 flex items-center gap-3",
		});
		userMenu.appendChild(userMenuIdentity);

		const logoutForm = new MockNode("form", {
			method: "POST",
			action: "/logout",
		});
		signOutBtn = new MockNode("button", {
			type: "submit",
			role: "menuitem",
			id: "desktop-sign-out-button",
		});
		logoutForm.appendChild(signOutBtn);
		userMenu.appendChild(logoutForm);

		userMenuWrapper.appendChild(userMenuBtn);
		userMenuWrapper.appendChild(userMenu);
		header.appendChild(userMenuWrapper);

		mobileMenuBtn = new MockNode("button", {
			id: "mobile-menu-button",
			type: "button",
			"aria-controls": "mobile-menu",
			"aria-expanded": "false",
		});
		mobileMenuIconOpen = new MockNode("svg", {
			id: "mobile-menu-icon-open",
			class: "block h-6 w-6",
		});
		mobileMenuIconClose = new MockNode("svg", {
			id: "mobile-menu-icon-close",
			class: "hidden h-6 w-6",
		});
		mobileMenuBtn.appendChild(mobileMenuIconOpen);
		mobileMenuBtn.appendChild(mobileMenuIconClose);
		header.appendChild(mobileMenuBtn);

		mobileMenu = new MockNode("div", {
			id: "mobile-menu",
			class: "hidden lg:hidden border-t border-gray-200 bg-white",
		});
		header.appendChild(mobileMenu);

		document.body.appendChild(header);
	}

	document.body.appendChild(main);

	const windowObj = {
		addEventListener: () => {},
		setTimeout,
		clearTimeout,
	};

	const context = vm.createContext({
		window: windowObj,
		document,
		navigator: {},
		console,
		setTimeout,
		clearTimeout,
		HTMLElement: MockNode,
		Event: MockEvent,
		CustomEvent: MockEvent,
	});

	vm.runInContext(ADMIN_JS_SOURCE, context, {
		filename: "admin/public/assets/admin.js",
	});

	return {
		document,
		header,
		main,
		outsideButton,
		navLink,
		userMenuWrapper,
		userMenuBtn,
		userMenuChevron,
		userMenu,
		userMenuIdentity,
		signOutBtn,
		mobileMenuBtn,
		mobileMenuIconOpen,
		mobileMenuIconClose,
		mobileMenu,
	};
}

test("admin.js Admin User dropdown: click toggles menu visibility, aria-expanded, and chevron rotation without mutation locking", () => {
	const { userMenuBtn, userMenu, userMenuChevron } = bootAdminHeaderHarness();
	assert.ok(userMenuBtn && userMenu && userMenuChevron);

	// Initial state is closed
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "false");
	assert.equal(userMenu.classList.contains("hidden"), true);
	assert.equal(userMenuChevron.classList.contains("rotate-180"), false);

	// First click opens dropdown
	userMenuBtn.click();
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");
	assert.equal(userMenu.classList.contains("hidden"), false);
	assert.equal(userMenuChevron.classList.contains("rotate-180"), true);
	// Must never trigger 0ms mutation locking on the non-mutating trigger button
	assert.equal(userMenuBtn.classList.contains("htmx-request"), false);
	assert.equal(userMenuBtn.getAttribute("aria-disabled"), null);

	// Second click closes dropdown
	userMenuBtn.click();
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "false");
	assert.equal(userMenu.classList.contains("hidden"), true);
	assert.equal(userMenuChevron.classList.contains("rotate-180"), false);
});

test("admin.js Admin User dropdown: Escape closes menu and returns focus to trigger without stealing focus when closed", () => {
	const { document, userMenuBtn, userMenu, signOutBtn, outsideButton } =
		bootAdminHeaderHarness();
	assert.ok(userMenuBtn && userMenu && signOutBtn);

	// Open menu and move focus inside to Sign Out item
	userMenuBtn.click();
	signOutBtn.focus();
	assert.equal(document.activeElement, signOutBtn);
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");

	// Pressing Escape closes menu and restores focus to trigger
	signOutBtn.dispatchEvent(
		new MockEvent("keydown", { bubbles: true, key: "Escape" }),
	);
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "false");
	assert.equal(userMenu.classList.contains("hidden"), true);
	assert.equal(
		document.activeElement,
		userMenuBtn,
		"Escape dismissal must return keyboard focus to the Admin User dropdown trigger.",
	);

	// Pressing Escape while menu is already closed must not steal focus from another control
	outsideButton.focus();
	assert.equal(document.activeElement, outsideButton);
	document.dispatchEvent(new MockEvent("keydown", { key: "Escape" }));
	assert.equal(document.activeElement, outsideButton);
});

test("admin.js Admin User dropdown: clicking inside keeps menu open while clicking outside dismisses it", () => {
	const { userMenuBtn, userMenu, userMenuIdentity, navLink, main } =
		bootAdminHeaderHarness();
	assert.ok(userMenuBtn && userMenu && userMenuIdentity && navLink);

	// Open dropdown
	userMenuBtn.click();
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");

	// Clicking inside identity header keeps dropdown open
	userMenuIdentity.click();
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");
	assert.equal(userMenu.classList.contains("hidden"), false);

	// Clicking another element inside <header> but outside wrapper dismisses dropdown
	navLink.click();
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "false");
	assert.equal(userMenu.classList.contains("hidden"), true);

	// Re-open and click outside <header> (<main>) to confirm dismissal
	userMenuBtn.click();
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");
	main.click();
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "false");
	assert.equal(userMenu.classList.contains("hidden"), true);
});

test("admin.js Admin User dropdown: focus moving outside wrapper dismisses menu while internal focus keeps it open", () => {
	const { document, userMenuBtn, userMenu, signOutBtn, outsideButton } =
		bootAdminHeaderHarness();
	assert.ok(userMenuBtn && userMenu && signOutBtn);

	// ArrowDown on trigger opens menu and focuses first menuitem (Sign Out)
	userMenuBtn.focus();
	userMenuBtn.dispatchEvent(
		new MockEvent("keydown", { bubbles: true, key: "ArrowDown" }),
	);
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");
	assert.equal(userMenu.classList.contains("hidden"), false);
	assert.equal(document.activeElement, signOutBtn);

	// Moving focus back to trigger inside wrapper keeps menu open
	userMenuBtn.focus();
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");
	assert.equal(userMenu.classList.contains("hidden"), false);

	// Tabbing focus outside the dropdown wrapper closes the menu
	outsideButton.focus();
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "false");
	assert.equal(userMenu.classList.contains("hidden"), true);
});

test("admin.js header navigation: desktop Admin User dropdown and mobile hamburger drawer are mutually exclusive", () => {
	const {
		userMenuBtn,
		userMenu,
		mobileMenuBtn,
		mobileMenu,
		mobileMenuIconOpen,
		mobileMenuIconClose,
	} = bootAdminHeaderHarness();
	assert.ok(
		userMenuBtn &&
			userMenu &&
			mobileMenuBtn &&
			mobileMenu &&
			mobileMenuIconOpen &&
			mobileMenuIconClose,
	);

	// 1. Open desktop dropdown, then open mobile drawer -> desktop dropdown closes
	userMenuBtn.click();
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");
	assert.equal(userMenu.classList.contains("hidden"), false);

	mobileMenuBtn.click();
	assert.equal(mobileMenuBtn.getAttribute("aria-expanded"), "true");
	assert.equal(mobileMenu.classList.contains("hidden"), false);
	assert.equal(mobileMenuIconOpen.classList.contains("hidden"), true);
	assert.equal(mobileMenuIconClose.classList.contains("hidden"), false);
	assert.equal(
		userMenuBtn.getAttribute("aria-expanded"),
		"false",
		"Opening mobile drawer must close desktop Admin User dropdown.",
	);
	assert.equal(userMenu.classList.contains("hidden"), true);

	// 2. While mobile drawer is open, open desktop dropdown -> mobile drawer closes
	userMenuBtn.click();
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");
	assert.equal(userMenu.classList.contains("hidden"), false);
	assert.equal(
		mobileMenuBtn.getAttribute("aria-expanded"),
		"false",
		"Opening desktop Admin User dropdown must close mobile hamburger drawer.",
	);
	assert.equal(mobileMenu.classList.contains("hidden"), true);
	assert.equal(mobileMenuIconOpen.classList.contains("hidden"), false);
	assert.equal(mobileMenuIconClose.classList.contains("hidden"), true);
});

test("admin.js header navigation: gracefully no-ops on unauthenticated views without header menus (e.g. /login)", () => {
	assert.doesNotThrow(() => {
		const { document } = bootAdminHeaderHarness(false);
		document.dispatchEvent(new MockEvent("keydown", { key: "Escape" }));
		document.body.click();
	});
});
