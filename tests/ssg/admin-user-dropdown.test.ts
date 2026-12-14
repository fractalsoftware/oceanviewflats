import assert from "node:assert/strict";
import test from "node:test";
import vm from "node:vm";
import {
	ADMIN_JS_SOURCE,
	createAdminVmContext,
	MockDocument,
	MockEvent,
	MockMediaQueryList,
	MockNode,
} from "./helpers/admin-dom-harness";

type HeaderHarnessOptions = {
	includeHeader?: boolean;
	withMatchMedia?: boolean;
	initialDesktopMatch?: boolean;
};

function bootAdminHeaderHarness(options: HeaderHarnessOptions = {}) {
	const includeHeader = options.includeHeader ?? true;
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

	const mediaQueries = new Map<string, MockMediaQueryList>();
	const windowOverrides: Record<string, unknown> = {};
	if (options.withMatchMedia) {
		windowOverrides.matchMedia = (query: string) => {
			let list = mediaQueries.get(query);
			if (!list) {
				list = new MockMediaQueryList(
					query,
					options.initialDesktopMatch ?? true,
				);
				mediaQueries.set(query, list);
			}
			return list;
		};
	}

	const { context } = createAdminVmContext(document, windowOverrides);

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
		mediaQueries,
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

test("admin.js header navigation: crossing the lg (1024px) breakpoint dismisses open desktop dropdown and mobile drawer", () => {
	const {
		document,
		outsideButton,
		userMenuBtn,
		userMenu,
		userMenuChevron,
		mobileMenuBtn,
		mobileMenu,
		mobileMenuIconOpen,
		mobileMenuIconClose,
		mediaQueries,
	} = bootAdminHeaderHarness({
		withMatchMedia: true,
		initialDesktopMatch: true,
	});
	assert.ok(
		userMenuBtn &&
			userMenu &&
			userMenuChevron &&
			mobileMenuBtn &&
			mobileMenu &&
			mobileMenuIconOpen &&
			mobileMenuIconClose,
	);

	const desktopBreakpoint = mediaQueries.get("(min-width: 1024px)");
	assert.ok(
		desktopBreakpoint,
		"admin.js must subscribe to window.matchMedia('(min-width: 1024px)').",
	);

	// 1. Open desktop dropdown at lg+, then resize below 1024px -> dropdown closes without stealing focus
	outsideButton.focus();
	userMenuBtn.click();
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");
	assert.equal(userMenu.classList.contains("hidden"), false);
	assert.equal(userMenuChevron.classList.contains("rotate-180"), true);

	desktopBreakpoint.setMatches(false);
	assert.equal(
		userMenuBtn.getAttribute("aria-expanded"),
		"false",
		"Resizing below 1024px must dismiss an open desktop Admin User dropdown.",
	);
	assert.equal(userMenu.classList.contains("hidden"), true);
	assert.equal(userMenuChevron.classList.contains("rotate-180"), false);
	assert.equal(
		document.activeElement,
		outsideButton,
		"Breakpoint dismissal must not steal focus.",
	);

	// 2. Open mobile hamburger drawer below 1024px, then resize to lg+ (>= 1024px) -> mobile drawer closes
	mobileMenuBtn.click();
	assert.equal(mobileMenuBtn.getAttribute("aria-expanded"), "true");
	assert.equal(mobileMenu.classList.contains("hidden"), false);
	assert.equal(mobileMenuIconOpen.classList.contains("hidden"), true);
	assert.equal(mobileMenuIconClose.classList.contains("hidden"), false);

	desktopBreakpoint.setMatches(true);
	assert.equal(
		mobileMenuBtn.getAttribute("aria-expanded"),
		"false",
		"Resizing up to >= 1024px must dismiss an open mobile hamburger drawer.",
	);
	assert.equal(mobileMenu.classList.contains("hidden"), true);
	assert.equal(mobileMenuIconOpen.classList.contains("hidden"), false);
	assert.equal(mobileMenuIconClose.classList.contains("hidden"), true);
});

test("admin.js header navigation: gracefully no-ops on unauthenticated views without header menus (e.g. /login)", () => {
	assert.doesNotThrow(() => {
		const { document } = bootAdminHeaderHarness({ includeHeader: false });
		document.dispatchEvent(new MockEvent("keydown", { key: "Escape" }));
		document.body.click();
	});
});
