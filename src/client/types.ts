import type { CalendarInteractiveTheme } from "../constants/shared";

export type SupportedLang = "en" | "es" | "fr" | "it" | "de" | "ja";

export type ClientPropertyId = "1707" | "1606";

export type AnalyticsPropertyScope = ClientPropertyId | "portfolio";

export interface ClientAnalyticsMetadata {
	pageType?: string;
	propertyId?: AnalyticsPropertyScope;
	guideSlug?: string;
	enableEngagementTracking?: boolean;
}

export interface ClientCalendarConfig {
	monthNames?: string[];
}

export interface ClientBookingConfig {
	propertyId?: ClientPropertyId;
	airbnbUrl?: string;
	mpPublicKey?: string;
	privacyPolicyVersion?: string;
	defaultNightlyRateCop?: number;
	cleaningFeeCop?: number;
	defaultMinStay?: number;
	theme?: CalendarInteractiveTheme;
}

export interface ClientRoutesConfig {
	bookingSuccess?: string;
	bookingPending?: string;
	registry?: string;
	guide?: string;
	contact?: string;
	privacy?: string;
}

export interface ClientPageConfig {
	pageId?: string;
	lang?: SupportedLang;
	assetPrefix?: string;
	apiBase?: string;
	i18n?: Record<string, string>;
	analytics?: ClientAnalyticsMetadata;
	calendar?: ClientCalendarConfig;
	booking?: ClientBookingConfig;
	routes?: ClientRoutesConfig;
	minorDocTypes?: string[];
}

export interface AnalyticsFacade {
	trackEvent?: (
		category: string,
		action: string,
		name?: string,
		value?: number,
	) => boolean;
	trackGoal?: (goalKeyOrId: string | number, customRevenue?: number) => boolean;
	advanceFunnelStage?: (stage: string) => boolean;
	setLanguageAcquisition?: (mode: string) => boolean;
	getContext?: () => {
		pageId?: string;
		lang?: SupportedLang;
		pageType?: string;
		propertyId?: AnalyticsPropertyScope;
		guideSlug?: string;
		enableEngagementTracking?: boolean;
	};
}

export interface MercadoPagoBrickController {
	unmount: () => Promise<void>;
}

export interface MercadoPagoBricksBuilder {
	create: (
		type: string,
		containerId: string,
		settings: Record<string, unknown>,
	) => Promise<MercadoPagoBrickController>;
}

export interface MercadoPagoInstance {
	bricks: () => MercadoPagoBricksBuilder;
}

export type MercadoPagoConstructor = new (
	publicKey: string,
	options?: { locale?: string },
) => MercadoPagoInstance;

declare global {
	interface Window {
		getPageConfig?: () => ClientPageConfig;
		t?: (
			key: string,
			params?: Record<string, string | number>,
			fallback?: string,
		) => string;
		ovfAnalytics?: AnalyticsFacade;
		_paq?: unknown[][];
		MercadoPago?: MercadoPagoConstructor;
	}
}
