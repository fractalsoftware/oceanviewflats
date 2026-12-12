import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import test from "node:test";
import vm from "node:vm";
import { LANGUAGES, pages } from "../../src/config/pages";
import {
	getFooterLocaleHref,
	SITE_LOCALE_OPTIONS,
} from "../../src/constants/config";
import { dict } from "../../src/i18n/dict";

const DIST_DIR = path.join(process.cwd(), "dist");

test("Every built page across all 6 locales renders an always-visible accessible footer locale switcher with canonical hrefs, hreflang/lang attributes, aria-current='page', and safe 404 paths (#379)", () => {
	assert.equal(
		SITE_LOCALE_OPTIONS.length,
		6,
		"SITE_LOCALE_OPTIONS must define all 6 supported locales",
	);
	assert.deepEqual(
		SITE_LOCALE_OPTIONS.map((l) => [l.code, l.label]),
		[
			["en", "English"],
			["es", "Español"],
			["fr", "Français"],
			["it", "Italiano"],
			["de", "Deutsch"],
			["ja", "日本語"],
		],
	);

	for (const page of pages) {
		for (const lang of LANGUAGES) {
			const relFile = page.filename(lang);
			const filePath = path.join(DIST_DIR, relFile);
			assert.ok(
				fs.existsSync(filePath),
				`Expected built HTML file to exist: ${relFile}`,
			);
			const html = fs.readFileSync(filePath, "utf-8");

			// Extract <footer> and #footer-lang-switcher <nav>
			const footerMatch = html.match(/<footer\b[^>]*>([\s\S]*?)<\/footer>/i);
			assert.ok(footerMatch, `${relFile} must render a <footer> element`);
			const footerHtml = footerMatch[1];

			const switcherMatch = footerHtml.match(
				/<nav\b[^>]*id="footer-lang-switcher"[^>]*>([\s\S]*?)<\/nav>/i,
			);
			assert.ok(
				switcherMatch,
				`${relFile} <footer> must render an always-visible <nav id="footer-lang-switcher">`,
			);
			const switcherOpeningTag = switcherMatch[0].match(/<nav\b[^>]*>/i)?.[0];
			assert.ok(switcherOpeningTag);
			assert.ok(
				switcherOpeningTag.includes(
					`aria-label="${dict[lang].navLangAriaLabel}"`,
				),
				`${relFile} #footer-lang-switcher must have localized aria-label="${dict[lang].navLangAriaLabel}"`,
			);
			assert.ok(
				!switcherOpeningTag.includes("hidden") &&
					!switcherOpeningTag.includes("invisible") &&
					!switcherOpeningTag.includes("opacity-0"),
				`${relFile} #footer-lang-switcher must be always visible (not hidden or collapsed)`,
			);

			const switcherInner = switcherMatch[1];
			assert.ok(
				switcherInner.includes("<ul") && switcherInner.includes("<li"),
				`${relFile} #footer-lang-switcher must structure locale links in a semantic <ul>/<li> list`,
			);

			const anchorMatches = [
				...switcherInner.matchAll(/<a\b([^>]*)>([\s\S]*?)<\/a>/gi),
			];
			assert.equal(
				anchorMatches.length,
				6,
				`${relFile} #footer-lang-switcher must render all 6 locale anchors`,
			);

			let activeCount = 0;

			anchorMatches.forEach((match, index) => {
				const attrs = match[1];
				const label = match[2].trim();
				const expected = SITE_LOCALE_OPTIONS[index];
				const expectedHref = getFooterLocaleHref(expected.code, {
					is404: page.id === "404",
				});

				assert.equal(
					label,
					expected.label,
					`${relFile} locale anchor #${index + 1} must display native label "${expected.label}"`,
				);
				assert.ok(
					attrs.includes(`href="${expectedHref}"`),
					`${relFile} locale "${expected.code}" must link to "${expectedHref}", got: ${attrs}`,
				);
				assert.ok(
					!attrs.includes("index.html"),
					`${relFile} locale "${expected.code}" must never link to index.html`,
				);
				assert.match(
					attrs,
					new RegExp(`\\bhreflang="${expected.code}"`, "i"),
					`${relFile} locale "${expected.code}" must declare hreflang="${expected.code}"`,
				);
				assert.ok(
					attrs.includes(`lang="${expected.code}"`),
					`${relFile} locale "${expected.code}" must declare lang="${expected.code}"`,
				);
				assert.ok(
					attrs.includes(`data-lang-target="${expected.code}"`),
					`${relFile} locale "${expected.code}" must declare data-lang-target="${expected.code}"`,
				);
				assert.ok(
					attrs.includes("min-h-[44px]"),
					`${relFile} locale "${expected.code}" must enforce min-h-[44px] touch target`,
				);

				const hasAriaCurrent = attrs.includes('aria-current="page"');
				if (expected.code === lang) {
					assert.ok(
						hasAriaCurrent,
						`${relFile} active locale "${lang}" must declare aria-current="page"`,
					);
					activeCount += 1;
				} else {
					assert.equal(
						hasAriaCurrent,
						false,
						`${relFile} inactive locale "${expected.code}" must NOT declare aria-current="page"`,
					);
				}
			});

			assert.equal(
				activeCount,
				1,
				`${relFile} #footer-lang-switcher must mark exactly one active locale with aria-current="page"`,
			);

			// Explicit 404 regression check: never emit href="./" inside #footer-lang-switcher on 404 pages
			if (page.id === "404") {
				assert.ok(
					!switcherInner.includes('href="./"'),
					`${relFile} 404 footer switcher must never emit href="./" (targets /404/ -> 403 Forbidden)`,
				);
				assert.ok(
					switcherInner.includes('href="/404.html"'),
					`${relFile} 404 footer switcher must link English to "/404.html"`,
				);
				for (const nonEn of LANGUAGES.filter((code) => code !== "en")) {
					assert.ok(
						switcherInner.includes(`href="/404/${nonEn}.html"`),
						`${relFile} 404 footer switcher must link "${nonEn}" to "/404/${nonEn}.html"`,
					);
				}
			}

			// Verify existing header language dropdown remains intact alongside the footer switcher
			const headerDropdownMatch = html.match(
				/<div[^>]*id="lang-dropdown"[^>]*>([\s\S]*?)<\/ul>/i,
			);
			assert.ok(
				headerDropdownMatch,
				`${relFile} must preserve the existing header #lang-dropdown`,
			);
			const headerDropdownLinks =
				headerDropdownMatch[1].match(/<a\b[^>]*>/g) || [];
			assert.equal(
				headerDropdownLinks.length,
				5,
				`${relFile} header #lang-dropdown must continue listing the 5 alternate locales`,
			);
		}
	}
});

test("Footer.tsx keeps styling centralized in CHROME_THEME and compiled CSS styles #footer-lang-switcher aria-current='page' cleanly (#379)", () => {
	const footerSrc = fs.readFileSync(
		path.join(process.cwd(), "src", "components", "Footer.tsx"),
		"utf-8",
	);
	assert.equal(
		/className="[^"]+"/.test(footerSrc),
		false,
		"Footer.tsx must not hardcode Tailwind utility strings directly in JSX className attributes",
	);
	assert.equal(
		/className=\{[^}]*\?[^}]*:[^}]*\}/.test(footerSrc),
		false,
		"Footer.tsx must not use conditional className ternaries; active state must be driven via CSS [aria-current='page']",
	);

	const css = fs.readFileSync(path.join(DIST_DIR, "css", "style.css"), "utf-8");
	assert.ok(
		css.includes("#footer-lang-switcher a[aria-current="),
		"Compiled CSS must include dedicated styling for #footer-lang-switcher a[aria-current='page']",
	);
});

test("main.js syncs query params and persists lang-pref + analytics for #footer-lang-switcher clicks (#379)", () => {
	const mainJs = fs.readFileSync(
		path.join(process.cwd(), "public", "js", "main.js"),
		"utf-8",
	);

	type Listener = () => void;
	const createAnchor = (href: string, langTarget: string) => {
		const attrs: Record<string, string> = {
			href,
			"data-lang-target": langTarget,
		};
		const listeners: Record<string, Listener[]> = {};
		return {
			href,
			getAttribute: (k: string) => attrs[k] ?? null,
			setAttribute: (k: string, v: string) => {
				attrs[k] = v;
			},
			addEventListener: (evt: string, fn: Listener) => {
				listeners[evt] = listeners[evt] || [];
				listeners[evt].push(fn);
			},
			click: () => {
				for (const fn of listeners.click || []) fn();
			},
		};
	};

	const footerEnLink = createAnchor("./", "en");
	const footerEsLink = createAnchor("es.html", "es");
	const footerSwitcher = {
		querySelectorAll: (sel: string) =>
			sel === "a" ? [footerEnLink, footerEsLink] : [],
	};

	const domListeners: Record<string, Listener[]> = {};
	const localStore = new Map<string, string>([["lang-pref", "es"]]);
	const analyticsCalls: Array<[string, ...unknown[]]> = [];

	const sandbox: Record<string, unknown> = {
		window: {
			scrollY: 0,
			location: { search: "?code=OVF123" },
			addEventListener: () => {},
			getPageConfig: () => ({ lang: "es" }),
			ovfAnalytics: {
				getContext: () => ({ lang: "es" }),
				setLanguageAcquisition: (mode: string) =>
					analyticsCalls.push(["setLanguageAcquisition", mode]),
				trackEvent: (cat: string, action: string, name: string) =>
					analyticsCalls.push(["trackEvent", cat, action, name]),
			},
		},
		document: {
			documentElement: { lang: "es" },
			getElementById: (id: string) =>
				id === "footer-lang-switcher" ? footerSwitcher : null,
			querySelectorAll: () => [],
			addEventListener: (evt: string, fn: Listener) => {
				domListeners[evt] = domListeners[evt] || [];
				domListeners[evt].push(fn);
			},
		},
		localStorage: {
			getItem: (k: string) => localStore.get(k) ?? null,
			setItem: (k: string, v: string) => {
				localStore.set(k, v);
			},
		},
		console,
	};
	sandbox.globalThis = sandbox;
	vm.runInNewContext(mainJs, sandbox);

	for (const fn of domListeners.DOMContentLoaded || []) fn();

	// Query string preservation (?code=OVF123) on footer switcher links
	assert.equal(footerEnLink.getAttribute("href"), "./?code=OVF123");
	assert.equal(footerEsLink.getAttribute("href"), "es.html?code=OVF123");

	// Clicking active locale (es -> es) must NOT emit a bogus manual switch event
	footerEsLink.click();
	assert.equal(analyticsCalls.length, 0);
	assert.equal(localStore.get("lang-pref"), "es");

	// Clicking English (es -> en) must persist lang-pref="en" and emit manual switch analytics
	footerEnLink.click();
	assert.equal(localStore.get("lang-pref"), "en");
	assert.deepEqual(analyticsCalls, [
		["setLanguageAcquisition", "manual_switched"],
		["trackEvent", "Language", "Manual Switch", "es->en"],
	]);
});
