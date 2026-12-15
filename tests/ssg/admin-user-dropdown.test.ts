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
	extraMenuItems?: MockNode[];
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
	let notificationsLink: MockNode | null = null;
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

		userMenu.appendChild(
			new MockNode("hr", {
				"aria-hidden": "true",
				class: "my-1 border-gray-100",
			}),
		);

		const userMenuLinks = new MockNode("div", {
			class: "px-1 py-1 space-y-0.5",
		});
		notificationsLink = new MockNode(
			"a",
			{
				href: "/notifications",
				role: "menuitem",
				id: "desktop-notifications-link",
			},
			null,
			"Notifications",
		);
		userMenuLinks.appendChild(notificationsLink);
		for (const extraItem of options.extraMenuItems ?? []) {
			userMenuLinks.appendChild(extraItem);
		}
		userMenu.appendChild(userMenuLinks);

		userMenu.appendChild(
			new MockNode("hr", {
				"aria-hidden": "true",
				class: "my-1 border-gray-100",
			}),
		);

		const logoutForm = new MockNode("form", {
			method: "POST",
			action: "/logout",
		});
		signOutBtn = new MockNode(
			"button",
			{
				type: "submit",
				role: "menuitem",
				id: "desktop-sign-out-button",
			},
			null,
			"Sign Out",
		);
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
		notificationsLink,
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

test("admin.js Admin User dropdown: Escape closes menu from any menuitem and returns focus to trigger without stealing focus when closed", () => {
	const {
		document,
		userMenuBtn,
		userMenu,
		notificationsLink,
		signOutBtn,
		outsideButton,
	} = bootAdminHeaderHarness();
	assert.ok(userMenuBtn && userMenu && notificationsLink && signOutBtn);

	// Open menu, focus Notifications, and dismiss with Escape
	userMenuBtn.click();
	notificationsLink.focus();
	assert.equal(document.activeElement, notificationsLink);
	notificationsLink.dispatchEvent(
		new MockEvent("keydown", { bubbles: true, key: "Escape" }),
	);
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "false");
	assert.equal(userMenu.classList.contains("hidden"), true);
	assert.equal(
		document.activeElement,
		userMenuBtn,
		"Escape dismissal from Notifications must return keyboard focus to the Admin User dropdown trigger.",
	);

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

test("admin.js Admin User dropdown: trigger ArrowDown opens and focuses Notifications, ArrowUp opens and focuses Sign Out", () => {
	const { document, userMenuBtn, userMenu, notificationsLink, signOutBtn } =
		bootAdminHeaderHarness();
	assert.ok(userMenuBtn && userMenu && notificationsLink && signOutBtn);

	// 1. ArrowDown on closed trigger opens menu and focuses first menuitem (Notifications)
	userMenuBtn.focus();
	const arrowDownEvt = new MockEvent("keydown", {
		bubbles: true,
		key: "ArrowDown",
	});
	userMenuBtn.dispatchEvent(arrowDownEvt);
	assert.equal(arrowDownEvt.defaultPrevented, true);
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");
	assert.equal(userMenu.classList.contains("hidden"), false);
	assert.equal(
		document.activeElement,
		notificationsLink,
		"ArrowDown on trigger must focus the first menuitem (Notifications).",
	);

	// Close menu before testing ArrowUp entry
	userMenuBtn.click();
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "false");
	assert.equal(userMenu.classList.contains("hidden"), true);

	// 2. ArrowUp on closed trigger opens menu and focuses last menuitem (Sign Out)
	userMenuBtn.focus();
	const arrowUpEvt = new MockEvent("keydown", {
		bubbles: true,
		key: "ArrowUp",
	});
	userMenuBtn.dispatchEvent(arrowUpEvt);
	assert.equal(arrowUpEvt.defaultPrevented, true);
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");
	assert.equal(userMenu.classList.contains("hidden"), false);
	assert.equal(
		document.activeElement,
		signOutBtn,
		"ArrowUp on trigger must focus the last menuitem (Sign Out).",
	);

	// 3. When menu is already open (e.g. pointer click), ArrowDown and ArrowUp on trigger enter first/last item
	userMenuBtn.focus();
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");
	const enterDownEvt = new MockEvent("keydown", {
		bubbles: true,
		key: "ArrowDown",
	});
	userMenuBtn.dispatchEvent(enterDownEvt);
	assert.equal(enterDownEvt.defaultPrevented, true);
	assert.equal(document.activeElement, notificationsLink);

	userMenuBtn.focus();
	const enterUpEvt = new MockEvent("keydown", {
		bubbles: true,
		key: "ArrowUp",
	});
	userMenuBtn.dispatchEvent(enterUpEvt);
	assert.equal(enterUpEvt.defaultPrevented, true);
	assert.equal(document.activeElement, signOutBtn);

	// 4. Non-arrow keys on trigger are not intercepted
	userMenuBtn.focus();
	const tabEvt = new MockEvent("keydown", { bubbles: true, key: "Tab" });
	userMenuBtn.dispatchEvent(tabEvt);
	assert.equal(tabEvt.defaultPrevented, false);
});

test("admin.js Admin User dropdown: in-menu ArrowDown, ArrowUp, Home, and End cycle focus with wrap-around and prevent scroll", () => {
	const { document, userMenuBtn, userMenu, notificationsLink, signOutBtn } =
		bootAdminHeaderHarness();
	assert.ok(userMenuBtn && userMenu && notificationsLink && signOutBtn);

	// Open menu via ArrowDown -> focus starts on Notifications
	userMenuBtn.focus();
	userMenuBtn.dispatchEvent(
		new MockEvent("keydown", { bubbles: true, key: "ArrowDown" }),
	);
	assert.equal(document.activeElement, notificationsLink);

	// ArrowDown: Notifications -> Sign Out
	const downToSignOut = new MockEvent("keydown", {
		bubbles: true,
		key: "ArrowDown",
	});
	notificationsLink.dispatchEvent(downToSignOut);
	assert.equal(downToSignOut.defaultPrevented, true);
	assert.equal(document.activeElement, signOutBtn);
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");

	// ArrowDown at last item wraps: Sign Out -> Notifications
	const downWrap = new MockEvent("keydown", {
		bubbles: true,
		key: "ArrowDown",
	});
	signOutBtn.dispatchEvent(downWrap);
	assert.equal(downWrap.defaultPrevented, true);
	assert.equal(document.activeElement, notificationsLink);

	// ArrowUp at first item wraps: Notifications -> Sign Out
	const upWrap = new MockEvent("keydown", { bubbles: true, key: "ArrowUp" });
	notificationsLink.dispatchEvent(upWrap);
	assert.equal(upWrap.defaultPrevented, true);
	assert.equal(document.activeElement, signOutBtn);

	// ArrowUp: Sign Out -> Notifications
	const upToNotifications = new MockEvent("keydown", {
		bubbles: true,
		key: "ArrowUp",
	});
	signOutBtn.dispatchEvent(upToNotifications);
	assert.equal(upToNotifications.defaultPrevented, true);
	assert.equal(document.activeElement, notificationsLink);

	// End jumps directly to last item (Sign Out)
	const endEvt = new MockEvent("keydown", { bubbles: true, key: "End" });
	notificationsLink.dispatchEvent(endEvt);
	assert.equal(endEvt.defaultPrevented, true);
	assert.equal(document.activeElement, signOutBtn);

	// Home jumps directly to first item (Notifications)
	const homeEvt = new MockEvent("keydown", { bubbles: true, key: "Home" });
	signOutBtn.dispatchEvent(homeEvt);
	assert.equal(homeEvt.defaultPrevented, true);
	assert.equal(document.activeElement, notificationsLink);

	// Unhandled keys (e.g. Enter, Tab) do not prevent default browser behavior
	const enterEvt = new MockEvent("keydown", { bubbles: true, key: "Enter" });
	notificationsLink.dispatchEvent(enterEvt);
	assert.equal(enterEvt.defaultPrevented, false);

	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");
	assert.equal(userMenu.classList.contains("hidden"), false);
});

test("admin.js Admin User dropdown: multi-item cyclic order distinguishes forward/backward wrap and skips disabled items", () => {
	const middleItem = new MockNode(
		"a",
		{
			href: "/account",
			role: "menuitem",
			id: "desktop-middle-item",
		},
		null,
		"Account",
	);
	const disabledItem = new MockNode(
		"button",
		{
			type: "button",
			role: "menuitem",
			"aria-disabled": "true",
			id: "desktop-disabled-item",
		},
		null,
		"Disabled Action",
	);

	const { document, userMenuBtn, notificationsLink, signOutBtn } =
		bootAdminHeaderHarness({
			extraMenuItems: [middleItem, disabledItem],
		});
	assert.ok(userMenuBtn && notificationsLink && signOutBtn);

	// Open via ArrowDown -> Notifications (0)
	userMenuBtn.focus();
	userMenuBtn.dispatchEvent(
		new MockEvent("keydown", { bubbles: true, key: "ArrowDown" }),
	);
	assert.equal(document.activeElement, notificationsLink);

	// Forward cycle: Notifications (0) -> middleItem (1) -> Sign Out (2, skipping disabledItem) -> Notifications (0)
	notificationsLink.dispatchEvent(
		new MockEvent("keydown", { bubbles: true, key: "ArrowDown" }),
	);
	assert.equal(document.activeElement, middleItem);

	middleItem.dispatchEvent(
		new MockEvent("keydown", { bubbles: true, key: "ArrowDown" }),
	);
	assert.equal(document.activeElement, signOutBtn);

	signOutBtn.dispatchEvent(
		new MockEvent("keydown", { bubbles: true, key: "ArrowDown" }),
	);
	assert.equal(document.activeElement, notificationsLink);

	// Backward cycle: Notifications (0) -> Sign Out (2) -> middleItem (1) -> Notifications (0)
	notificationsLink.dispatchEvent(
		new MockEvent("keydown", { bubbles: true, key: "ArrowUp" }),
	);
	assert.equal(document.activeElement, signOutBtn);

	signOutBtn.dispatchEvent(
		new MockEvent("keydown", { bubbles: true, key: "ArrowUp" }),
	);
	assert.equal(document.activeElement, middleItem);

	// Home / End from middle item jump directly to first / last enabled item
	middleItem.dispatchEvent(
		new MockEvent("keydown", { bubbles: true, key: "End" }),
	);
	assert.equal(document.activeElement, signOutBtn);

	middleItem.focus();
	middleItem.dispatchEvent(
		new MockEvent("keydown", { bubbles: true, key: "Home" }),
	);
	assert.equal(document.activeElement, notificationsLink);
});

test("admin.js Admin User dropdown: focus moving outside wrapper dismisses menu while internal focus keeps it open", () => {
	const {
		document,
		userMenuBtn,
		userMenu,
		notificationsLink,
		signOutBtn,
		outsideButton,
	} = bootAdminHeaderHarness();
	assert.ok(userMenuBtn && userMenu && notificationsLink && signOutBtn);

	// ArrowDown on trigger opens menu and focuses first menuitem (Notifications)
	userMenuBtn.focus();
	userMenuBtn.dispatchEvent(
		new MockEvent("keydown", { bubbles: true, key: "ArrowDown" }),
	);
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");
	assert.equal(userMenu.classList.contains("hidden"), false);
	assert.equal(document.activeElement, notificationsLink);

	// Moving focus between menuitems and back to trigger inside wrapper keeps menu open
	signOutBtn.focus();
	assert.equal(userMenuBtn.getAttribute("aria-expanded"), "true");
	assert.equal(userMenu.classList.contains("hidden"), false);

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
