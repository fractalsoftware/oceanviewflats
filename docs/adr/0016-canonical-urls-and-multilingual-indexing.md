# Canonical URL Contract, 6-Locale Indexing Policy, and Crawler Crawl-Signal Invariants

## Status

Accepted (Complements [ADR 0010](0010-multilingual-page-hydration-seam.md) and [ADR 0015](0015-privacy-first-site-visitor-analytics.md))

## Context

OceanViewFlats compiles a static, zero-hydration multilingual site across six locales (`en`, `es`, `fr`, `it`, `de`, `ja`) hosted on Apache/cPanel alongside PHP fulfillment endpoints (`public/api/`) and the isolated **Admin Console** (`admin.oceanviewflats.com`).

Google Search Console Page Indexing audits highlighted three operational and crawl-signal hazards that require an explicit, permanent architectural contract so future changes do not silently regress canonicalization or international indexing:

1. **Canonical Fragmentation Between Static Frontend and Backend Links**: While the static site generator (`render.tsx` and `src/config/pages.ts`) standardized on `https://www.oceanviewflats.com/.../` trailing-slash English directories and sibling `/{lang}.html` files, any drift toward apex host URLs (`https://oceanviewflats.com`), HTTP URLs, or explicit `index.html` links introduces unnecessary `301` redirect hops and weakens canonical consolidation.
2. **Dishonest Sitemap `<lastmod>` Churn & Deprecated Tags**: Previously, `render.tsx` stamped `new Date().toISOString().split("T")[0]` onto every `<url>` entry in `dist/sitemap.xml` on every deployment regardless of whether that page's content changed, while also emitting deprecated `<changefreq>` and `<priority>` tags. Search engines discount `<lastmod>` signals when unmodified routes repeatedly report fresh dates, reducing crawl prioritization for localized **Property** and **Destination Guide** updates.
3. **Crawler Redirection & Live Inspection Hazards**: `public/js/lang-detect.js` runs on English pages to redirect human **Site Visitors** with non-English browser preferences to their localized sibling file. If Google's URL Inspection live-test crawler (`Google-InspectionTool`) or auxiliary Google crawlers (`GoogleOther`, `Storebot-Google`) are omitted from the automated crawler bypass, live URL inspections or secondary fetches can encounter spurious client-side redirects.

## Decision

We codify the following permanent canonical URL, 6-locale indexing, rewrite ordering, crawler-bypass, and sitemap `<lastmod>` invariants:

### 1. Canonical URL Contract (`https://www.oceanviewflats.com/.../` + Sibling `/{lang}.html`)

- **Canonical Origin**: `https://www.oceanviewflats.com` (`BASE_URL` in `src/config/pages.ts`) is the sole canonical origin for all public discovery pages, OpenGraph metadata, JSON-LD structured data, `sitemap.xml`, `robots.txt`, `llms.txt`, transactional fulfillment links, and OpenAPI server metadata.
- **English Canonical Paths**: Every directory-backed English route resolves to a trailing-slash directory URL (`https://www.oceanviewflats.com/`, `/Oceanview1707/`, `/Oceanview1606/`, `/contact/`, `/privacy/`, `/santa-marta/`, `/santa-marta/<slug>/`, `/registry/`, `/guide/`). Internal HTML links, `<link rel="canonical">`, `og:url`, `hreflang`, and backend-generated URLs must never emit `index.html`.
- **Localized Sibling Paths**: Non-English locales (`es`, `fr`, `it`, `de`, `ja`) live as sibling HTML files inside the same directory (`/{lang}.html` at root; `/<path>/{lang}.html` for nested routes). Relative English links from any localized sibling use `"./"` (zero `index.html`), except on localized 404 error pages (`/404/{lang}.html`), where English links must target `"/404.html"` because `/404/` has no directory index and returns `403 Forbidden` under `Options -Indexes`.

### 2. Six-Locale Indexability Policy

- **All Six Locales Remain Indexable**: Every public discovery route—Home, **Property** 1707, **Property** 1606, Contact (**Inquiry**), **Data Processing Policy** (`/privacy/`), the **Destination Guides** hub (`/santa-marta/`), and all **Destination Guides**—is compiled and indexed across all six locales (`en`, `es`, `fr`, `it`, `de`, `ja`). We explicitly do **not** apply `noindex` to secondary locales; instead, each locale emits `200 OK`, a self-referencing `<link rel="canonical">`, and a complete 7-entry reciprocal `hreflang` cluster (`en`, `es`, `fr`, `it`, `de`, `ja`, plus `x-default` pointing to the English trailing-slash URL) in both HTML `<head>` and `sitemap.xml`.
- **Private Fulfillment & Error Exclusions**: Non-public transactional and error routes (**Guest Registry** `/registry/`, **Guest Guide** `/guide/`, `/booking-success/`, `/booking-failure/`, `/booking-pending/`, and `/404.html` / `/404/{lang}.html`) declare `noIndex: true`, emit `<meta name="robots" content="noindex, nofollow" />`, omit `hreflang` alternate clusters, are excluded from `sitemap.xml`, and are disallowed in `robots.txt`.

### 3. Apache `.htaccess` Single-Hop Rewrite Invariants

`public/.htaccess` enforces a strict, ordered `<IfModule mod_rewrite.c>` pipeline:

1. **Multipart Hardening First**: `RewriteCond %{CONTENT_TYPE} ^multipart/form-data [NC]` followed by `RewriteRule ^ - [F,L]` must execute **before** any redirect rule so disallowed multipart uploads are rejected immediately before PHP startup or redirect processing.
2. **Single-Hop `index.html` Stripping via `%{THE_REQUEST}`**: Matching `^[A-Z]{3,9}\s/+([^?\s]*/)?index\.html[\s?] [NC]` against `%{THE_REQUEST}` (never `%{REQUEST_URI}`) issues a direct `301` to `https://www.oceanviewflats.com/%1`. Using `%{THE_REQUEST}` prevents infinite loops with Apache `DirectoryIndex` and avoids false positives when `index.html` appears inside a query parameter (such as `/registry/?ref=/index.html`).
3. **Permanent HTTPS + `www` Canonicalization**: Any request arriving over HTTP (`%{HTTPS} !=on`) or on the apex/non-`www` host (`%{HTTP_HOST} !^www\.oceanviewflats\.com$ [NC]`) receives a `301` redirect to `https://www.oceanviewflats.com/$1`. Missing trailing slashes on existing directories are handled natively by Apache `mod_dir`.

*(Note: cPanel's managed Force HTTPS / AutoSSL layer may redirect `http://oceanviewflats.com/` to `https://oceanviewflats.com/` before `.htaccess` redirects to `https://www.oceanviewflats.com/`. This 2-hop chain lives outside git and is handled cleanly by modern search engines.)*

### 4. Client-Side Language Detection (`lang-detect.js`) Crawler Bypass

`public/js/lang-detect.js` (loaded with `defer` and cache-busted `?v=` hashes) redirects human **Site Visitors** on English pages (or 404 pages) based on stored `lang-pref` or `navigator.language`, while guaranteeing zero redirection for automated crawlers and inspection tools:

- Bypass immediately whenever `navigator.webdriver` is truthy.
- Bypass immediately when `navigator.userAgent` matches any known search, inspection, AI, social-preview, or performance-auditing user agent, **explicitly including**:
  - Google primary, inspection, and auxiliary crawlers: `Googlebot`, `Google-InspectionTool`, `GoogleOther`, `Storebot-Google`
  - Search & AI crawlers: `Bingbot`, `Applebot`, `DuckDuckBot`, `Yandex`, `Baiduspider`, `Slurp`, `GPTBot`, `OAI-SearchBot`, `ChatGPT-User`, `ClaudeBot`, `Claude-SearchBot`, `Claude-Web`, `Anthropic-ai`, `PerplexityBot`, `CCBot`, plus generic `bot|crawl|spider` tokens
  - Social previews & synthetic auditors: `FacebookExternalHit`, `Twitterbot`, `WhatsApp`, `LinkedInBot`, `Slackbot`, `Discordbot`, `TelegramBot`, `HeadlessChrome`, `Lighthouse`, `PageSpeed`, `GTmetrix`

### 5. Explicit Per-Route Sitemap `<lastmod>` & Tag Cleanup

- **Explicit Route Metadata**: `IndexablePageConfig` in `src/config/pages.ts` requires a `lastmod` string (`YYYY-MM-DD`) on every indexable route (`!noIndex`), validated at build time by `render.tsx` for both format and valid calendar date.
  - Each **Destination Guide** route reuses its `guide.dateModified` value from `src/i18n/destinationGuides/`.
  - The **Destination Guides** hub (`/santa-marta/`) derives its `lastmod` from the latest `dateModified` across `DESTINATION_GUIDES`.
  - Static public routes (`home`, `Oceanview1707`, `Oceanview1606`, `contact`, `privacy`) declare explicit `YYYY-MM-DD` dates updated only when meaningful page content changes.
- **Minimal, Standards-Compliant Sitemap Entries**: `render.tsx` emits `<loc>`, the 7 reciprocal `<xhtml:link>` alternates (6 locales + `x-default`), and `<lastmod>`, omitting deprecated `<changefreq>` and `<priority>` elements ignored by Google and Bing.

## Considered Options

- **Stamp `new Date()` at Build Time in `render.tsx`**: Rejected because every code refactor, CSS tweak, or single-route copy edit stamps all 60 sitemap URLs with today's date, causing search engines to distrust and ignore `<lastmod>`.
- **Derive `<lastmod>` Automatically from `git log` per File**: Rejected because shallow CI checkouts (`fetch-depth: 1`) break history lookups and because all routes share centralized files (`src/i18n/dict.ts`, `src/templates/base.ts`, `src/constants/theme.ts`), causing unrelated edits to falsely bump every route's `<lastmod>`.
- **Drop `.html` Extensions or Migrate to `/{lang}/...` Directory Prefixes**: Rejected because changing the established URL structure would require broad redirect mappings, risk losing existing Search Console indexing equity and backlinks, and complicate static cPanel hosting without addressing actual indexing quality signals.
- **`noindex` Secondary Locales (`fr`, `it`, `de`, `ja`)**: Rejected because OceanViewFlats serves international travelers booking Santa Marta beachfront stays directly; preserving full 6-locale indexability alongside strong localization and Property differentiation captures non-English direct demand.

## Consequences

- **Honest Crawl Prioritization**: `dist/sitemap.xml` is deterministic across rebuilds—redeploying without modifying a route's content leaves its `<lastmod>` unchanged, strengthening crawler trust.
- **Editorial Discipline Required**: Whenever a developer or content update makes a meaningful change to a static public route (`home`, `Oceanview1707`, `Oceanview1606`, `contact`, `privacy`) or a **Destination Guide**, they must bump the corresponding `lastmod` in `src/config/pages.ts` (or `dateModified` in `src/i18n/destinationGuides/*.ts`).
- **Build-Time & Test Enforcement**: Adding a new indexable route without a valid `YYYY-MM-DD` `lastmod` fails both TypeScript typechecking (`npm run typecheck`) and the SSG build (`render.tsx`), and SSG tests (`tests/ssg/seo-canonical-crawl.test.ts`) continuously verify `.htaccess` rule order, sitemap structure, and `lang-detect.js` crawler bypasses against both source and minified outputs.
- **Clean Separation from Domain Glossary**: Web-implementation mechanics (`.htaccess`, `sitemap.xml`, `hreflang`, crawler user agents) stay strictly in this ADR and code tests rather than polluting `CONTEXT.md`.
