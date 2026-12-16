import type { Lang } from "../types";
import {
	AIRBNB_URLS,
	BOOKING_PENDING_PATHS,
	BOOKING_SUCCESS_PATHS,
	DEFAULT_MIN_STAY,
	DEFAULT_PROPERTY_RATES_COP,
	GUIDE_PAGE_PATHS,
	LANGUAGES,
	PRIVACY_POLICY_VERSION,
	PROPERTY_CLEANING_FEES_COP,
	type PropertyId,
	REGISTRY_PAGE_PATHS,
} from "./shared";

export {
	AIRBNB_URLS,
	BOOKING_PENDING_PATHS,
	BOOKING_SUCCESS_PATHS,
	DEFAULT_MIN_STAY,
	DEFAULT_PROPERTY_RATES_COP,
	GUIDE_PAGE_PATHS,
	LANGUAGES,
	PRIVACY_POLICY_VERSION,
	PROPERTY_CLEANING_FEES_COP,
	type PropertyId,
	REGISTRY_PAGE_PATHS,
};

export const getCanonicalUrl = (
	baseUrl: string,
	pagePath: string,
	lang: Lang,
): string => {
	const normalizedBase = baseUrl.replace(/\/+$/, "");
	if (pagePath === "404") {
		return lang === "en"
			? `${normalizedBase}/404.html`
			: `${normalizedBase}/404/${lang}.html`;
	}
	const dirBase = pagePath
		? `${normalizedBase}/${pagePath.replace(/^\/+|\/+$/g, "")}`
		: normalizedBase;
	return lang === "en" ? `${dirBase}/` : `${dirBase}/${lang}.html`;
};

export interface ExternalEntityUrlsConfig {
	readonly googleBusinessProfile: string;
	readonly appleBusinessConnect: string;
	readonly instagram: string;
	readonly tripadvisor: string;
}

export const EXTERNAL_ENTITY_URLS: ExternalEntityUrlsConfig = {
	googleBusinessProfile: "",
	appleBusinessConnect: "",
	instagram: "",
	tripadvisor: "",
} as const;

const filterVerifiedHttpsUrls = (urls: readonly string[]): string[] => {
	const seen = new Set<string>();
	const valid: string[] = [];
	for (const raw of urls) {
		const trimmed = raw.trim();
		if (!trimmed.startsWith("https://")) continue;
		try {
			const parsed = new URL(trimmed);
			if (parsed.protocol !== "https:" || !parsed.hostname) continue;
			if (!seen.has(trimmed)) {
				seen.add(trimmed);
				valid.push(trimmed);
			}
		} catch {
			// Ignore malformed URLs
		}
	}
	return valid;
};

export const getBusinessSameAsUrls = (
	externalUrls: Partial<ExternalEntityUrlsConfig> = EXTERNAL_ENTITY_URLS,
	airbnbUrls: Readonly<Record<PropertyId, string>> = AIRBNB_URLS,
): string[] =>
	filterVerifiedHttpsUrls([
		airbnbUrls["1707"],
		airbnbUrls["1606"],
		externalUrls.googleBusinessProfile ?? "",
		externalUrls.appleBusinessConnect ?? "",
		externalUrls.instagram ?? "",
		externalUrls.tripadvisor ?? "",
	]);

export const getPropertySameAsUrls = (
	propertyId: PropertyId,
	extraUrls: readonly string[] = [],
	airbnbUrls: Readonly<Record<PropertyId, string>> = AIRBNB_URLS,
): string[] => filterVerifiedHttpsUrls([airbnbUrls[propertyId], ...extraUrls]);

export const MERCADOPAGO_PUBLIC_KEY =
	process.env.MERCADOPAGO_PUBLIC_KEY ||
	"APP_USR-d820875d-6c1a-4f51-b997-7fc6f15779c6"; // Official MercadoPago Public Key (or Sandbox)

export const MINOR_DOC_TYPES = [
	"Tarjeta de Identidad",
	"Registro Civil",
] as const;

export const DATA_CONTROLLER = {
	name: "OceanViewFlats — Manuel Enrique Herrera",
	legalName: "OceanViewFlats — Manuel Enrique Herrera",
	rnt1707: "RNT #268781",
	rnt1606: "RNT #270413",
	rntCombined: "RNT #268781 & RNT #270413",
	address: "Calle 26 # 2-80, Playa Salguero, Santa Marta, Magdalena, Colombia",
	email: "rentals@oceanviewflats.com",
	phone: "+57 (310) 815-5234",
	phoneHref: "tel:+573108155234",
	whatsappHref: "https://wa.me/573108155234",
	consultaSlaBusinessDays: 10,
	reclamoSlaBusinessDays: 15,
	retentionDaysAfterCheckout: 90,
} as const;

export const PRIVACY_POLICY_PATHS: Record<string, string> = {
	en: "privacy/",
	es: "privacy/es.html",
	fr: "privacy/fr.html",
	it: "privacy/it.html",
	de: "privacy/de.html",
	ja: "privacy/ja.html",
};

export const CONTACT_PAGE_PATHS: Record<string, string> = {
	en: "contact/",
	es: "contact/es.html",
	fr: "contact/fr.html",
	it: "contact/it.html",
	de: "contact/de.html",
	ja: "contact/ja.html",
};

export const HOME_PAGE_PATHS: Record<string, string> = {
	en: "",
	es: "es.html",
	fr: "fr.html",
	it: "it.html",
	de: "de.html",
	ja: "ja.html",
};

export const OCEANVIEW_1707_PATHS: Record<string, string> = {
	en: "Oceanview1707/",
	es: "Oceanview1707/es.html",
	fr: "Oceanview1707/fr.html",
	it: "Oceanview1707/it.html",
	de: "Oceanview1707/de.html",
	ja: "Oceanview1707/ja.html",
};

export const OCEANVIEW_1606_PATHS: Record<string, string> = {
	en: "Oceanview1606/",
	es: "Oceanview1606/es.html",
	fr: "Oceanview1606/fr.html",
	it: "Oceanview1606/it.html",
	de: "Oceanview1606/de.html",
	ja: "Oceanview1606/ja.html",
};

export const DESTINATION_GUIDES_HUB_PATHS: Record<string, string> = {
	en: "santa-marta/",
	es: "santa-marta/es.html",
	fr: "santa-marta/fr.html",
	it: "santa-marta/it.html",
	de: "santa-marta/de.html",
	ja: "santa-marta/ja.html",
};

export const CALENDAR_MONTH_NAMES: Record<Lang, readonly string[]> = {
	en: [
		"January",
		"February",
		"March",
		"April",
		"May",
		"June",
		"July",
		"August",
		"September",
		"October",
		"November",
		"December",
	],
	es: [
		"Enero",
		"Febrero",
		"Marzo",
		"Abril",
		"Mayo",
		"Junio",
		"Julio",
		"Agosto",
		"Septiembre",
		"Octubre",
		"Noviembre",
		"Diciembre",
	],
	fr: [
		"Janvier",
		"Février",
		"Mars",
		"Avril",
		"Mai",
		"Juin",
		"Juillet",
		"Août",
		"Septembre",
		"Octobre",
		"Novembre",
		"Décembre",
	],
	it: [
		"Gennaio",
		"Febbraio",
		"Marzo",
		"Aprile",
		"Maggio",
		"Giugno",
		"Luglio",
		"Agosto",
		"Settembre",
		"Ottobre",
		"Novembre",
		"Dicembre",
	],
	de: [
		"Januar",
		"Februar",
		"März",
		"April",
		"Mai",
		"Juni",
		"Juli",
		"August",
		"September",
		"Oktober",
		"November",
		"Dezember",
	],
	ja: [
		"1月",
		"2月",
		"3月",
		"4月",
		"5月",
		"6月",
		"7月",
		"8月",
		"9月",
		"10月",
		"11月",
		"12月",
	],
};

export const CALENDAR_DAY_NAMES: Record<Lang, readonly string[]> = {
	en: ["Su", "Mo", "Tu", "We", "Th", "Fr", "Sa"],
	es: ["Do", "Lu", "Ma", "Mi", "Ju", "Vi", "Sa"],
	fr: ["Di", "Lu", "Ma", "Me", "Je", "Vi", "Sa"],
	it: ["Do", "Lu", "Ma", "Me", "Gi", "Ve", "Sa"],
	de: ["So", "Mo", "Di", "Mi", "Do", "Fr", "Sa"],
	ja: ["日", "月", "火", "水", "木", "金", "土"],
};

export const BUILDING_REGISTRATION_FEE_COP = 20000;

export interface ContextualGuideLinkConfig {
	slug: string;
	labelKey:
		| "guideTopicRemoteWork"
		| "guideTopicDirectReservation"
		| "guideTopicBeachComparison"
		| "guideTopicDayTrips";
}

export const PROPERTY_CONTEXTUAL_GUIDE_LINKS: Record<
	PropertyId,
	readonly ContextualGuideLinkConfig[]
> = {
	"1707": [
		{
			slug: "digital-nomad-remote-work",
			labelKey: "guideTopicRemoteWork",
		},
		{
			slug: "direct-reservation-guide",
			labelKey: "guideTopicDirectReservation",
		},
	],
	"1606": [
		{
			slug: "playa-salguero-vs-el-rodadero",
			labelKey: "guideTopicBeachComparison",
		},
		{
			slug: "day-trips-from-playa-salguero",
			labelKey: "guideTopicDayTrips",
		},
	],
};

const resolveLocalizedPath = (
	paths: Record<string, string>,
	lang: string,
	assetPrefix = "./",
): string => {
	const relPath = paths[lang] || paths.en;
	return `${assetPrefix}${relPath}`;
};

export const getDestinationGuidesHubPath = (
	lang: string,
	assetPrefix = "./",
): string =>
	resolveLocalizedPath(DESTINATION_GUIDES_HUB_PATHS, lang, assetPrefix);

export const getDestinationGuidePath = (
	slug: string,
	lang: string,
	assetPrefix = "./",
): string => {
	const cleanSlug = slug.replace(/^\/+|\/+$/g, "");
	const isNonEnglishLocale = lang !== "en" && LANGUAGES.includes(lang as Lang);
	const suffix = isNonEnglishLocale ? `${lang}.html` : "";
	return `${assetPrefix}santa-marta/${cleanSlug}/${suffix}`;
};

export const getPrivacyPolicyPath = (
	lang: string,
	assetPrefix = "./",
): string => resolveLocalizedPath(PRIVACY_POLICY_PATHS, lang, assetPrefix);

export const getContactPagePath = (lang: string, assetPrefix = "./"): string =>
	resolveLocalizedPath(CONTACT_PAGE_PATHS, lang, assetPrefix);

export const getGuidePagePath = (lang: string, assetPrefix = "./"): string =>
	resolveLocalizedPath(GUIDE_PAGE_PATHS, lang, assetPrefix);

export const getRegistryPagePath = (lang: string, assetPrefix = "./"): string =>
	resolveLocalizedPath(REGISTRY_PAGE_PATHS, lang, assetPrefix);

export const getBookingSuccessPath = (
	lang: string,
	assetPrefix = "./",
): string => resolveLocalizedPath(BOOKING_SUCCESS_PATHS, lang, assetPrefix);

export const getBookingPendingPath = (
	lang: string,
	assetPrefix = "./",
): string => resolveLocalizedPath(BOOKING_PENDING_PATHS, lang, assetPrefix);

export const getHomePagePath = (lang: string, assetPrefix = "./"): string => {
	const relPath = HOME_PAGE_PATHS[lang] ?? HOME_PAGE_PATHS.en;
	return `${assetPrefix}${relPath}`;
};

export const getPropertyPagePath = (
	propertyId: "1707" | "1606",
	lang: string,
	assetPrefix = "./",
): string => {
	const paths =
		propertyId === "1707" ? OCEANVIEW_1707_PATHS : OCEANVIEW_1606_PATHS;
	const relPath = paths[lang] || paths.en;
	return `${assetPrefix}${relPath}`;
};

export const getOceanview1707Path = (
	lang: string,
	assetPrefix = "./",
): string => getPropertyPagePath("1707", lang, assetPrefix);

export const getOceanview1606Path = (
	lang: string,
	assetPrefix = "./",
): string => getPropertyPagePath("1606", lang, assetPrefix);

export interface SiteLocaleOption {
	readonly code: Lang;
	readonly shortCode: string;
	readonly label: string;
}

export const SITE_LOCALE_OPTIONS: readonly SiteLocaleOption[] = [
	{ code: "en", shortCode: "EN", label: "English" },
	{ code: "es", shortCode: "ES", label: "Español" },
	{ code: "fr", shortCode: "FR", label: "Français" },
	{ code: "it", shortCode: "IT", label: "Italiano" },
	{ code: "de", shortCode: "DE", label: "Deutsch" },
	{ code: "ja", shortCode: "JA", label: "日本語" },
] as const;

export interface LocaleHrefOptions {
	is404?: boolean;
	englishHref?: string;
}

export const getLocaleHref = (
	targetLang: Lang,
	options: LocaleHrefOptions = {},
): string => {
	if (options.is404) {
		return targetLang === "en" ? "/404.html" : `/404/${targetLang}.html`;
	}
	if (targetLang === "en") {
		return options.englishHref ?? "./";
	}
	return `${targetLang}.html`;
};

export interface HomeFaqItemConfig {
	id: string;
	qKey: "faqQ1" | "faqQ2" | "faqQ3" | "faqQ4" | "faqQ5" | "faqQ6";
	aKey: "faqA1" | "faqA2" | "faqA3" | "faqA4" | "faqA5" | "faqA6";
	defaultOpen: boolean;
}

export const HOME_FAQ_ITEMS: readonly HomeFaqItemConfig[] = [
	{ id: "faq-1", qKey: "faqQ1", aKey: "faqA1", defaultOpen: false },
	{ id: "faq-2", qKey: "faqQ2", aKey: "faqA2", defaultOpen: false },
	{ id: "faq-3", qKey: "faqQ3", aKey: "faqA3", defaultOpen: false },
	{ id: "faq-4", qKey: "faqQ4", aKey: "faqA4", defaultOpen: false },
	{ id: "faq-5", qKey: "faqQ5", aKey: "faqA5", defaultOpen: false },
	{
		id: "faq-6",
		qKey: "faqQ6",
		aKey: "faqA6",
		defaultOpen: true,
	},
];

export interface RegistryGuestSlotConfig {
	num: number;
	isPrimary: boolean;
	isCompanion: boolean;
	cardClassName: string;
	phoneLabelKey: "registryPhone" | "registryPhoneOpt";
}

export const REGISTRY_GUEST_SLOTS: readonly RegistryGuestSlotConfig[] =
	Array.from({ length: 12 }, (_, idx) => {
		const num = idx + 1;
		const isPrimary = num === 1;
		return {
			num,
			isPrimary,
			isCompanion: !isPrimary,
			cardClassName: isPrimary
				? "p-5 rounded-2xl border transition-all duration-300 bg-slate-50/50 border-slate-200 shadow-sm"
				: "p-5 rounded-2xl border transition-all duration-300 bg-white border-slate-150 shadow-xs hidden",
			phoneLabelKey: isPrimary ? "registryPhone" : "registryPhoneOpt",
		};
	});

export const IMAGES = {
	mainEntrance: "images/main-entrance.webp",
	"1707": {
		hero: "images/1707-main-room-seaside.webp",
		nomad: "images/1707-balcony-working-nomad.webp",
		bedroom: "images/1707-living.webp",
		pool: "images/1707-pool.webp",
	},
	"1606": {
		hero: "images/1606-main-room-seaside.webp",
		romantic: "images/1606-romantic-experiences.webp",
		bedroom: "images/1606-living.webp",
		pool: "images/1606-pool.webp",
	},
	home: {
		hero: "images/home-hero.webp",
	},
	general: {
		host: "images/host-image.webp",
	},
};

export const IMAGE_DIMENSIONS = {
	mainEntrance: { width: 1280, height: 677 },
	homeHero: { width: 1600, height: 1355 },
	host: { width: 600, height: 600 },
	"1707": {
		hero: { width: 1980, height: 1280 },
		nomad: { width: 800, height: 450 },
		bedroom: { width: 500, height: 333 },
		pool: { width: 500, height: 333 },
	},
	"1606": {
		hero: { width: 1980, height: 1280 },
		romantic: { width: 800, height: 450 },
		bedroom: { width: 500, height: 333 },
		pool: { width: 501, height: 333 },
	},
} as const;

export const HERO_IMAGE_SIZES = "100vw";

export interface HeroResponsiveVariant {
	readonly src: string;
	readonly width: number;
}

export const HERO_RESPONSIVE_VARIANTS: Readonly<
	Record<string, readonly HeroResponsiveVariant[]>
> = {
	[IMAGES.home.hero]: [
		{ src: "images/home-hero-640w.webp", width: 640 },
		{ src: "images/home-hero-1024w.webp", width: 1024 },
		{ src: IMAGES.home.hero, width: IMAGE_DIMENSIONS.homeHero.width },
	],
	[IMAGES["1707"].hero]: [
		{ src: "images/1707-main-room-seaside-640w.webp", width: 640 },
		{ src: "images/1707-main-room-seaside-1024w.webp", width: 1024 },
		{ src: IMAGES["1707"].hero, width: IMAGE_DIMENSIONS["1707"].hero.width },
	],
	[IMAGES["1606"].hero]: [
		{ src: "images/1606-main-room-seaside-640w.webp", width: 640 },
		{ src: "images/1606-main-room-seaside-1024w.webp", width: 1024 },
		{ src: IMAGES["1606"].hero, width: IMAGE_DIMENSIONS["1606"].hero.width },
	],
};

export const getHeroImageSrcSet = (
	heroImagePath: string,
	assetPrefix = "./",
): string | undefined => {
	if (!Object.hasOwn(HERO_RESPONSIVE_VARIANTS, heroImagePath)) {
		return undefined;
	}
	return HERO_RESPONSIVE_VARIANTS[heroImagePath]
		.map((variant) => `${assetPrefix}${variant.src} ${variant.width}w`)
		.join(", ");
};

// #302 & #319 Homepage Differentiating Property Comparison Rows + Shared Building Rules
export interface HomeComparisonRowConfig {
	id: string;
	labelKey:
		| "homeCompareRowFloor"
		| "homeCompareRowRnt"
		| "homeCompareRowIdealFor"
		| "homeCompareRowRate"
		| "homeCompareRowCleaningFee"
		| "homeCompareRowMinStay"
		| "homeCompareRowBeds"
		| "homeCompareRowParking";
	val1707Key:
		| "homeCompare1707Floor"
		| "rnt1707"
		| "homeCompare1707IdealFor"
		| "homeCard1707Rate"
		| "homeCompare1707CleaningFee"
		| "homeCompare1707MinStay"
		| "homeCompare1707Beds"
		| "homeCompareParking";
	val1606Key:
		| "homeCompare1606Floor"
		| "rnt1606"
		| "homeCompare1606IdealFor"
		| "homeCard1606Rate"
		| "homeCompare1606CleaningFee"
		| "homeCompare1606MinStay"
		| "homeCompare1606Beds"
		| "homeCompareParking";
	isLiveRate?: boolean;
	note1707Key?: "homeCompare1707RateNote";
	note1606Key?: "homeCompare1606RateNote";
}

export const HOME_PROPERTY_COMPARISON_ROWS: readonly HomeComparisonRowConfig[] =
	[
		{
			id: "floor",
			labelKey: "homeCompareRowFloor",
			val1707Key: "homeCompare1707Floor",
			val1606Key: "homeCompare1606Floor",
		},
		{
			id: "rnt",
			labelKey: "homeCompareRowRnt",
			val1707Key: "rnt1707",
			val1606Key: "rnt1606",
		},
		{
			id: "ideal-for",
			labelKey: "homeCompareRowIdealFor",
			val1707Key: "homeCompare1707IdealFor",
			val1606Key: "homeCompare1606IdealFor",
		},
		{
			id: "nightly-rate",
			labelKey: "homeCompareRowRate",
			val1707Key: "homeCard1707Rate",
			val1606Key: "homeCard1606Rate",
			isLiveRate: true,
			note1707Key: "homeCompare1707RateNote",
			note1606Key: "homeCompare1606RateNote",
		},
		{
			id: "cleaning-fee",
			labelKey: "homeCompareRowCleaningFee",
			val1707Key: "homeCompare1707CleaningFee",
			val1606Key: "homeCompare1606CleaningFee",
		},
		{
			id: "min-stay",
			labelKey: "homeCompareRowMinStay",
			val1707Key: "homeCompare1707MinStay",
			val1606Key: "homeCompare1606MinStay",
		},
		{
			id: "beds",
			labelKey: "homeCompareRowBeds",
			val1707Key: "homeCompare1707Beds",
			val1606Key: "homeCompare1606Beds",
		},
		{
			id: "parking",
			labelKey: "homeCompareRowParking",
			val1707Key: "homeCompareParking",
			val1606Key: "homeCompareParking",
		},
	];

export interface HomeSharedBuildingRuleConfig {
	id:
		| "max-occupancy"
		| "wifi"
		| "check-in-out"
		| "building-registration-fee"
		| "pool-maintenance";
	labelKey:
		| "homeCompareRowOccupancy"
		| "homeCompareRowWifi"
		| "homeCompareRowCheckInOut"
		| "homeCompareRowBuildingRegistrationFee"
		| "homeCompareRowPoolMaintenance";
	valueKey:
		| "statsGuests"
		| "homeCompareWifiValue"
		| "homeCompareCheckInOutValue"
		| "homeCompareBuildingRegistrationFeeValue"
		| "homeComparePoolMaintenanceValue";
}

export const HOME_SHARED_BUILDING_RULES: readonly HomeSharedBuildingRuleConfig[] =
	[
		{
			id: "max-occupancy",
			labelKey: "homeCompareRowOccupancy",
			valueKey: "statsGuests",
		},
		{
			id: "wifi",
			labelKey: "homeCompareRowWifi",
			valueKey: "homeCompareWifiValue",
		},
		{
			id: "check-in-out",
			labelKey: "homeCompareRowCheckInOut",
			valueKey: "homeCompareCheckInOutValue",
		},
		{
			id: "building-registration-fee",
			labelKey: "homeCompareRowBuildingRegistrationFee",
			valueKey: "homeCompareBuildingRegistrationFeeValue",
		},
		{
			id: "pool-maintenance",
			labelKey: "homeCompareRowPoolMaintenance",
			valueKey: "homeComparePoolMaintenanceValue",
		},
	];

export const BUILDING_LOCATION = {
	name: "Edificio Salguero Sunset",
	streetAddress: "Calle 26 # 2-80",
	neighborhood: "Playa Salguero",
	city: "Santa Marta",
	region: "Magdalena",
	postalCode: "470006",
	country: "Colombia",
	latitude: 11.1876481,
	longitude: -74.2313921,
} as const;

export const BUILDING_MAP_URL =
	`https://maps.google.com/?q=${BUILDING_LOCATION.latitude},${BUILDING_LOCATION.longitude}` as const;

export interface PlayaSalgueroLandmarkConfig {
	id:
		| "playa-salguero-beach"
		| "el-rodadero"
		| "smr-airport"
		| "historic-center"
		| "tayrona-park";
	iconId: "waves" | "compass" | "plane" | "landmark" | "trees";
	nameKey:
		| "homeLocBeachName"
		| "homeLocRodaderoName"
		| "homeLocAirportName"
		| "homeLocHistoricName"
		| "homeLocTayronaName";
	proximityKey:
		| "homeLocBeachProximity"
		| "homeLocRodaderoProximity"
		| "homeLocAirportProximity"
		| "homeLocHistoricProximity"
		| "homeLocTayronaProximity";
	descKey:
		| "homeLocBeachDesc"
		| "homeLocRodaderoDesc"
		| "homeLocAirportDesc"
		| "homeLocHistoricDesc"
		| "homeLocTayronaDesc";
	distanceApprox: string;
	travelTimeApprox: string;
}

export const PLAYA_SALGUERO_LANDMARKS: readonly PlayaSalgueroLandmarkConfig[] =
	[
		{
			id: "playa-salguero-beach",
			iconId: "waves",
			nameKey: "homeLocBeachName",
			proximityKey: "homeLocBeachProximity",
			descKey: "homeLocBeachDesc",
			distanceApprox: "~150 m (1 block)",
			travelTimeApprox: "~2 min walk",
		},
		{
			id: "el-rodadero",
			iconId: "compass",
			nameKey: "homeLocRodaderoName",
			proximityKey: "homeLocRodaderoProximity",
			descKey: "homeLocRodaderoDesc",
			distanceApprox: "~3 km",
			travelTimeApprox: "~5–10 min by car",
		},
		{
			id: "smr-airport",
			iconId: "plane",
			nameKey: "homeLocAirportName",
			proximityKey: "homeLocAirportProximity",
			descKey: "homeLocAirportDesc",
			distanceApprox: "~10 km",
			travelTimeApprox: "~15–20 min by car",
		},
		{
			id: "historic-center",
			iconId: "landmark",
			nameKey: "homeLocHistoricName",
			proximityKey: "homeLocHistoricProximity",
			descKey: "homeLocHistoricDesc",
			distanceApprox: "~8 km",
			travelTimeApprox: "~20–25 min by car",
		},
		{
			id: "tayrona-park",
			iconId: "trees",
			nameKey: "homeLocTayronaName",
			proximityKey: "homeLocTayronaProximity",
			descKey: "homeLocTayronaDesc",
			distanceApprox: "~40 km",
			travelTimeApprox: "~50–60 min by car",
		},
	];

// #301 per-Property FAQ & verified review configs (shared with #303 JSON-LD)
export type PropertyFaq1707QKey =
	| "faq1707Q1"
	| "faq1707Q2"
	| "faq1707Q3"
	| "faq1707Q4"
	| "faq1707Q5"
	| "faq1707Q6";

export type PropertyFaq1707AKey =
	| "faq1707A1"
	| "faq1707A2"
	| "faq1707A3"
	| "faq1707A4"
	| "faq1707A5"
	| "faq1707A6";

export type PropertyFaq1606QKey =
	| "faq1606Q1"
	| "faq1606Q2"
	| "faq1606Q3"
	| "faq1606Q4"
	| "faq1606Q5"
	| "faq1606Q6";

export type PropertyFaq1606AKey =
	| "faq1606A1"
	| "faq1606A2"
	| "faq1606A3"
	| "faq1606A4"
	| "faq1606A5"
	| "faq1606A6";

export type PropertyFaqQKey = PropertyFaq1707QKey | PropertyFaq1606QKey;
export type PropertyFaqAKey = PropertyFaq1707AKey | PropertyFaq1606AKey;

export interface PropertyFaqItemConfig {
	id: string;
	qKey: PropertyFaqQKey;
	aKey: PropertyFaqAKey;
	defaultOpen: boolean;
}

export const PROPERTY_1707_FAQ_ITEMS: readonly PropertyFaqItemConfig[] = [
	{ id: "faq-1707-1", qKey: "faq1707Q1", aKey: "faq1707A1", defaultOpen: true },
	{
		id: "faq-1707-2",
		qKey: "faq1707Q2",
		aKey: "faq1707A2",
		defaultOpen: false,
	},
	{
		id: "faq-1707-3",
		qKey: "faq1707Q3",
		aKey: "faq1707A3",
		defaultOpen: false,
	},
	{
		id: "faq-1707-4",
		qKey: "faq1707Q4",
		aKey: "faq1707A4",
		defaultOpen: false,
	},
	{
		id: "faq-1707-5",
		qKey: "faq1707Q5",
		aKey: "faq1707A5",
		defaultOpen: false,
	},
	{
		id: "faq-1707-6",
		qKey: "faq1707Q6",
		aKey: "faq1707A6",
		defaultOpen: false,
	},
];

export const PROPERTY_1606_FAQ_ITEMS: readonly PropertyFaqItemConfig[] = [
	{ id: "faq-1606-1", qKey: "faq1606Q1", aKey: "faq1606A1", defaultOpen: true },
	{
		id: "faq-1606-2",
		qKey: "faq1606Q2",
		aKey: "faq1606A2",
		defaultOpen: false,
	},
	{
		id: "faq-1606-3",
		qKey: "faq1606Q3",
		aKey: "faq1606A3",
		defaultOpen: false,
	},
	{
		id: "faq-1606-4",
		qKey: "faq1606Q4",
		aKey: "faq1606A4",
		defaultOpen: false,
	},
	{
		id: "faq-1606-5",
		qKey: "faq1606Q5",
		aKey: "faq1606A5",
		defaultOpen: false,
	},
	{
		id: "faq-1606-6",
		qKey: "faq1606Q6",
		aKey: "faq1606A6",
		defaultOpen: false,
	},
];

export const PROPERTY_FAQ_ITEMS: Record<
	PropertyId,
	readonly PropertyFaqItemConfig[]
> = {
	"1707": PROPERTY_1707_FAQ_ITEMS,
	"1606": PROPERTY_1606_FAQ_ITEMS,
};

export interface PropertyReviewMeta {
	id: string;
	authorKey:
		| "review1707_3Author"
		| "review1707_2Author"
		| "review1707Author"
		| "review1Author"
		| "review2Author"
		| "review3Author"
		| "review4Author";
	textKey:
		| "review1707_3Text"
		| "review1707_2Text"
		| "review1707Text"
		| "review1Text"
		| "review2Text"
		| "review3Text"
		| "review4Text";
	datePublished: string;
	ratingValue: number;
}

export const PROPERTY_REVIEWS: Record<
	PropertyId,
	readonly PropertyReviewMeta[]
> = {
	"1707": [
		{
			id: "review-1707-3",
			authorKey: "review1707_3Author",
			textKey: "review1707_3Text",
			datePublished: "2026-12-16",
			ratingValue: 5,
		},
		{
			id: "review-1707-2",
			authorKey: "review1707_2Author",
			textKey: "review1707_2Text",
			datePublished: "2026-10-11",
			ratingValue: 5,
		},
		{
			id: "review-1707-1",
			authorKey: "review1707Author",
			textKey: "review1707Text",
			datePublished: "2026-06-29",
			ratingValue: 5,
		},
	],
	"1606": [
		{
			id: "review-1606-3",
			authorKey: "review3Author",
			textKey: "review3Text",
			datePublished: "2026-10-12",
			ratingValue: 5,
		},
		{
			id: "review-1606-4",
			authorKey: "review4Author",
			textKey: "review4Text",
			datePublished: "2026-10-07",
			ratingValue: 5,
		},
		{
			id: "review-1606-1",
			authorKey: "review1Author",
			textKey: "review1Text",
			datePublished: "2026-04-06",
			ratingValue: 5,
		},
		{
			id: "review-1606-2",
			authorKey: "review2Author",
			textKey: "review2Text",
			datePublished: "2026-03-23",
			ratingValue: 5,
		},
	],
};

export interface HomePropertyHighlightConfig {
	iconId: "wifi" | "users" | "heart";
	titleKey:
		| "homeExpNomad"
		| "homeExp1707FamilyTitle"
		| "homeExpRomantic"
		| "homeExpFamily";
	descKey:
		| "homeExpNomadDesc"
		| "homeExp1707FamilyDesc"
		| "homeExpRomanticDesc"
		| "homeExpFamilyDesc";
}

export interface HomePropertyCardConfig {
	id: PropertyId;
	cardDomId: string;
	rateBadgeDomId: string;
	imageKey: PropertyId;
	imageAltKey: "hero1707ImgAlt" | "hero1606ImgAlt";
	lifestyleImageSrc: string;
	lifestyleImageWidth: number;
	lifestyleImageHeight: number;
	lifestyleImageAltKey: "nomadImgAlt" | "romanticImgAlt";
	badgeKey: "homeCard1707Badge" | "homeCard1606Badge";
	rateKey: "homeCard1707Rate" | "homeCard1606Rate";
	titleKey: "heroTitle" | "hero1606Title";
	descKey: "nomadDesc" | "romanticDesc";
	bedsKey: "statsBeds" | "stats1606Beds";
	wifiKey: "homeCardWifi";
	parkingKey: "homeCard1707Parking" | "homeCard1606Parking";
	highlights: readonly HomePropertyHighlightConfig[];
	curatedReview: PropertyReviewMeta;
	airbnbUrl: string;
}

const getCuratedHomeReview = (
	propertyId: PropertyId,
	reviewId: string,
): PropertyReviewMeta => {
	const found = PROPERTY_REVIEWS[propertyId].find((rev) => rev.id === reviewId);
	const review = found ?? PROPERTY_REVIEWS[propertyId][0];
	return { ...review, id: `home-${review.id}` };
};

export const HOME_PROPERTY_CARDS: readonly HomePropertyCardConfig[] = [
	{
		id: "1707",
		cardDomId: "home-card-1707",
		rateBadgeDomId: "home-rate-badge-1707",
		imageKey: "1707",
		imageAltKey: "hero1707ImgAlt",
		lifestyleImageSrc: IMAGES["1707"].nomad,
		lifestyleImageWidth: IMAGE_DIMENSIONS["1707"].nomad.width,
		lifestyleImageHeight: IMAGE_DIMENSIONS["1707"].nomad.height,
		lifestyleImageAltKey: "nomadImgAlt",
		badgeKey: "homeCard1707Badge",
		rateKey: "homeCard1707Rate",
		titleKey: "heroTitle",
		descKey: "nomadDesc",
		bedsKey: "statsBeds",
		wifiKey: "homeCardWifi",
		parkingKey: "homeCard1707Parking",
		highlights: [
			{
				iconId: "wifi",
				titleKey: "homeExpNomad",
				descKey: "homeExpNomadDesc",
			},
			{
				iconId: "users",
				titleKey: "homeExp1707FamilyTitle",
				descKey: "homeExp1707FamilyDesc",
			},
		],
		curatedReview: getCuratedHomeReview("1707", "review-1707-2"),
		airbnbUrl: AIRBNB_URLS["1707"],
	},
	{
		id: "1606",
		cardDomId: "home-card-1606",
		rateBadgeDomId: "home-rate-badge-1606",
		imageKey: "1606",
		imageAltKey: "hero1606ImgAlt",
		lifestyleImageSrc: IMAGES["1606"].romantic,
		lifestyleImageWidth: IMAGE_DIMENSIONS["1606"].romantic.width,
		lifestyleImageHeight: IMAGE_DIMENSIONS["1606"].romantic.height,
		lifestyleImageAltKey: "romanticImgAlt",
		badgeKey: "homeCard1606Badge",
		rateKey: "homeCard1606Rate",
		titleKey: "hero1606Title",
		descKey: "romanticDesc",
		bedsKey: "stats1606Beds",
		wifiKey: "homeCardWifi",
		parkingKey: "homeCard1606Parking",
		highlights: [
			{
				iconId: "heart",
				titleKey: "homeExpRomantic",
				descKey: "homeExpRomanticDesc",
			},
			{
				iconId: "users",
				titleKey: "homeExpFamily",
				descKey: "homeExpFamilyDesc",
			},
		],
		curatedReview: getCuratedHomeReview("1606", "review-1606-1"),
		airbnbUrl: AIRBNB_URLS["1606"],
	},
];

export type GalleryAltKey =
	| "gallery1707_1"
	| "gallery1707_2"
	| "gallery1707_3"
	| "gallery1707_4"
	| "gallery1707_5"
	| "gallery1707_6"
	| "gallery1707_7"
	| "gallery1707_8"
	| "gallery1707_9"
	| "gallery1707_10"
	| "gallery1707_11"
	| "gallery1707_12"
	| "gallery1707_13"
	| "gallery1707_14"
	| "gallery1606_1"
	| "gallery1606_2"
	| "gallery1606_3"
	| "gallery1606_4"
	| "gallery1606_5"
	| "gallery1606_6"
	| "gallery1606_7"
	| "gallery1606_8"
	| "gallery1606_9"
	| "gallery1606_10"
	| "gallery1606_11"
	| "gallery1606_12"
	| "gallery1606_13"
	| "gallery1606_14";

export interface GalleryImageConfig {
	src: string;
	thumb: string;
	altKey: GalleryAltKey;
	thumbWidth: number;
	thumbHeight: number;
}

export const PROPERTY_GALLERY_IMAGES: Record<
	PropertyId,
	readonly GalleryImageConfig[]
> = {
	"1707": [
		{
			src: "images/1707/balcony-1.webp",
			thumb: "images/1707/thumbs/balcony-1.webp",
			thumbWidth: 480,
			thumbHeight: 270,
			altKey: "gallery1707_1",
		},
		{
			src: "images/1707/balcony-2.webp",
			thumb: "images/1707/thumbs/balcony-2.webp",
			thumbWidth: 480,
			thumbHeight: 345,
			altKey: "gallery1707_2",
		},
		{
			src: "images/1707/livingroom-1.webp",
			thumb: "images/1707/thumbs/livingroom-1.webp",
			thumbWidth: 480,
			thumbHeight: 653,
			altKey: "gallery1707_3",
		},
		{
			src: "images/1707/livingroom-2.webp",
			thumb: "images/1707/thumbs/livingroom-2.webp",
			thumbWidth: 480,
			thumbHeight: 299,
			altKey: "gallery1707_4",
		},
		{
			src: "images/1707/dinningroom-1.webp",
			thumb: "images/1707/thumbs/dinningroom-1.webp",
			thumbWidth: 480,
			thumbHeight: 723,
			altKey: "gallery1707_5",
		},
		{
			src: "images/1707/dinningroom-2.webp",
			thumb: "images/1707/thumbs/dinningroom-2.webp",
			thumbWidth: 480,
			thumbHeight: 696,
			altKey: "gallery1707_6",
		},
		{
			src: "images/1707/kitchen-1.webp",
			thumb: "images/1707/thumbs/kitchen-1.webp",
			thumbWidth: 480,
			thumbHeight: 270,
			altKey: "gallery1707_7",
		},
		{
			src: "images/1707/room1-1.webp",
			thumb: "images/1707/thumbs/room1-1.webp",
			thumbWidth: 480,
			thumbHeight: 325,
			altKey: "gallery1707_8",
		},
		{
			src: "images/1707/room1-2.webp",
			thumb: "images/1707/thumbs/room1-2.webp",
			thumbWidth: 480,
			thumbHeight: 284,
			altKey: "gallery1707_9",
		},
		{
			src: "images/1707/room1-3.webp",
			thumb: "images/1707/thumbs/room1-3.webp",
			thumbWidth: 480,
			thumbHeight: 270,
			altKey: "gallery1707_10",
		},
		{
			src: "images/1707/room2-1.webp",
			thumb: "images/1707/thumbs/room2-1.webp",
			thumbWidth: 480,
			thumbHeight: 269,
			altKey: "gallery1707_11",
		},
		{
			src: "images/1707/bathroom1-1.webp",
			thumb: "images/1707/thumbs/bathroom1-1.webp",
			thumbWidth: 480,
			thumbHeight: 664,
			altKey: "gallery1707_12",
		},
		{
			src: "images/1707/bathroom2-1.webp",
			thumb: "images/1707/thumbs/bathroom2-1.webp",
			thumbWidth: 480,
			thumbHeight: 341,
			altKey: "gallery1707_13",
		},
		{
			src: "images/1707/pulloutcouch-1.webp",
			thumb: "images/1707/thumbs/pulloutcouch-1.webp",
			thumbWidth: 480,
			thumbHeight: 309,
			altKey: "gallery1707_14",
		},
	],
	"1606": [
		{
			src: "images/1606/balcony-1.webp",
			thumb: "images/1606/thumbs/balcony-1.webp",
			thumbWidth: 480,
			thumbHeight: 304,
			altKey: "gallery1606_1",
		},
		{
			src: "images/1606/livingroom-1.webp",
			thumb: "images/1606/thumbs/livingroom-1.webp",
			thumbWidth: 480,
			thumbHeight: 286,
			altKey: "gallery1606_2",
		},
		{
			src: "images/1606/livingroom-2.webp",
			thumb: "images/1606/thumbs/livingroom-2.webp",
			thumbWidth: 480,
			thumbHeight: 586,
			altKey: "gallery1606_3",
		},
		{
			src: "images/1606/dinningroom-1.webp",
			thumb: "images/1606/thumbs/dinningroom-1.webp",
			thumbWidth: 480,
			thumbHeight: 768,
			altKey: "gallery1606_4",
		},
		{
			src: "images/1606/kitchen-1.webp",
			thumb: "images/1606/thumbs/kitchen-1.webp",
			thumbWidth: 480,
			thumbHeight: 270,
			altKey: "gallery1606_5",
		},
		{
			src: "images/1606/entertainment-2.webp",
			thumb: "images/1606/thumbs/entertainment-2.webp",
			thumbWidth: 480,
			thumbHeight: 280,
			altKey: "gallery1606_6",
		},
		{
			src: "images/1606/room1-1.webp",
			thumb: "images/1606/thumbs/room1-1.webp",
			thumbWidth: 480,
			thumbHeight: 286,
			altKey: "gallery1606_7",
		},
		{
			src: "images/1606/room1-2.webp",
			thumb: "images/1606/thumbs/room1-2.webp",
			thumbWidth: 480,
			thumbHeight: 283,
			altKey: "gallery1606_8",
		},
		{
			src: "images/1606/room2-1.webp",
			thumb: "images/1606/thumbs/room2-1.webp",
			thumbWidth: 480,
			thumbHeight: 276,
			altKey: "gallery1606_9",
		},
		{
			src: "images/1606/room2-2.webp",
			thumb: "images/1606/thumbs/room2-2.webp",
			thumbWidth: 480,
			thumbHeight: 248,
			altKey: "gallery1606_10",
		},
		{
			src: "images/1606/bathroom1-1.webp",
			thumb: "images/1606/thumbs/bathroom1-1.webp",
			thumbWidth: 480,
			thumbHeight: 270,
			altKey: "gallery1606_11",
		},
		{
			src: "images/1606/bathroom1-2.webp",
			thumb: "images/1606/thumbs/bathroom1-2.webp",
			thumbWidth: 480,
			thumbHeight: 722,
			altKey: "gallery1606_12",
		},
		{
			src: "images/1606/bathroom2-1.webp",
			thumb: "images/1606/thumbs/bathroom2-1.webp",
			thumbWidth: 480,
			thumbHeight: 283,
			altKey: "gallery1606_13",
		},
		{
			src: "images/1606/pulloutcouch-1.webp",
			thumb: "images/1606/thumbs/pulloutcouch-1.webp",
			thumbWidth: 480,
			thumbHeight: 593,
			altKey: "gallery1606_14",
		},
	],
};
