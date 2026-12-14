import fs from "node:fs";
import path from "node:path";
import vm from "node:vm";

export type EventListenerEntry = {
	listener: (event: MockEvent) => void;
	capture: boolean;
};

export type MediaQueryChangeEvent = {
	matches: boolean;
	media: string;
};

export class MockMediaQueryList {
	readonly media: string;
	matches: boolean;
	private changeListeners: Array<(event: MediaQueryChangeEvent) => void> = [];

	constructor(media: string, initialMatches = true) {
		this.media = media;
		this.matches = initialMatches;
	}

	addEventListener(
		type: string,
		listener: (event: MediaQueryChangeEvent) => void,
	): void {
		if (type === "change") {
			this.changeListeners.push(listener);
		}
	}

	removeEventListener(
		type: string,
		listener: (event: MediaQueryChangeEvent) => void,
	): void {
		if (type === "change") {
			this.changeListeners = this.changeListeners.filter(
				(entry) => entry !== listener,
			);
		}
	}

	setMatches(nextMatches: boolean): void {
		this.matches = nextMatches;
		const event: MediaQueryChangeEvent = {
			matches: this.matches,
			media: this.media,
		};
		for (const listener of this.changeListeners) {
			listener(event);
		}
	}
}

export class MockEvent {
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

export class MockClassList {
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

	toString(): string {
		return Array.from(this.classes).join(" ");
	}
}

export class MockNode {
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

export class MockDocument {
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

export const ADMIN_JS_PATH = path.resolve(
	process.cwd(),
	"admin/public/assets/admin.js",
);
export const ADMIN_JS_SOURCE = fs.readFileSync(ADMIN_JS_PATH, "utf8");

export function createAdminVmContext(
	document: MockDocument,
	windowOverrides: Record<string, unknown> = {},
): { context: vm.Context; windowObj: Record<string, unknown> } {
	const windowObj: Record<string, unknown> = {
		addEventListener: () => {},
		setTimeout,
		clearTimeout,
		...windowOverrides,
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

	return { context, windowObj };
}
