(() => {
	// src/constants/shared.ts
	var LANGUAGES = ["en", "es", "fr", "it", "de", "ja"];
	var REGISTRY_PAGE_PATHS = {
		en: "registry/",
		es: "registry/es.html",
		fr: "registry/fr.html",
		it: "registry/it.html",
		de: "registry/de.html",
		ja: "registry/ja.html",
	};

	// src/client/runtime.ts
	var SUPPORTED_LANGS = LANGUAGES;
	var SAFE_ASSET_PREFIXES = ["./", "../", "../../", "../../../", "/"];
	function matchSupportedLang(value) {
		if (typeof value !== "string") return null;
		return SUPPORTED_LANGS.find((candidate) => candidate === value) ?? null;
	}
	function readPageConfig() {
		if (
			typeof window !== "undefined" &&
			typeof window.getPageConfig === "function"
		) {
			return window.getPageConfig() || {};
		}
		return {};
	}
	function translate(key, params, fallback) {
		if (typeof window !== "undefined" && typeof window.t === "function") {
			return window.t(key, params, fallback);
		}
		return fallback !== void 0 ? fallback : key;
	}
	function resolveLang(pageConfig, fallbackDocLang) {
		const fromConfig = matchSupportedLang(pageConfig?.lang);
		if (fromConfig) {
			return fromConfig;
		}
		const docLang =
			fallbackDocLang ??
			(typeof document !== "undefined" ? document.documentElement?.lang : "");
		return matchSupportedLang(docLang) ?? "en";
	}
	function resolveAssetPrefix(rawConfig, fallbackPrefix = "./") {
		const pageConfig = rawConfig || {};
		const raw =
			typeof pageConfig.assetPrefix === "string" && pageConfig.assetPrefix
				? pageConfig.assetPrefix.endsWith("/")
					? pageConfig.assetPrefix
					: `${pageConfig.assetPrefix}/`
				: "";
		return (
			SAFE_ASSET_PREFIXES.find((allowed) => allowed === raw) ?? fallbackPrefix
		);
	}
	function resolveApiBase(rawConfig) {
		const pageConfig = rawConfig || {};
		const base = pageConfig.apiBase || `${pageConfig.assetPrefix || ""}api/`;
		return base.endsWith("/") ? base : `${base}/`;
	}
	function getTodayCotDateString(now = /* @__PURE__ */ new Date()) {
		try {
			const formatter = new Intl.DateTimeFormat("en-CA", {
				timeZone: "America/Bogota",
				year: "numeric",
				month: "2-digit",
				day: "2-digit",
			});
			return formatter.format(now);
		} catch {
			return now.toISOString().slice(0, 10);
		}
	}

	// src/client/routes.ts
	function pickAllowedRoute(routeMap, configuredRoute, fallbackLang) {
		if (typeof configuredRoute === "string" && configuredRoute) {
			const matched = Object.values(routeMap).find(
				(allowed) => allowed === configuredRoute,
			);
			if (matched) {
				return matched;
			}
		}
		return routeMap[fallbackLang] || routeMap.en;
	}
	function resolveRegistryUrl(rawConfig, lang, options) {
		const pageConfig = rawConfig || {};
		const safeLang =
			matchSupportedLang(lang) ?? matchSupportedLang(pageConfig.lang) ?? "en";
		const configuredRoute =
			pageConfig.lang === safeLang ? pageConfig.routes?.registry : void 0;
		const relativeRegistry = pickAllowedRoute(
			REGISTRY_PAGE_PATHS,
			configuredRoute,
			safeLang,
		);
		const prefix = resolveAssetPrefix(pageConfig, "../");
		const regParams = new URLSearchParams();
		if (options.property) {
			regParams.set("property", options.property);
		}
		if (options.reservationUid) {
			regParams.set("code", options.reservationUid);
		}
		if (options.checkIn) {
			regParams.set("check_in", options.checkIn);
		}
		if (options.checkOut) {
			regParams.set("check_out", options.checkOut);
		}
		const query = regParams.toString();
		return `${prefix}${relativeRegistry}${query ? `?${query}` : ""}`;
	}

	// src/client/telemetry.ts
	function getAnalyticsFacade() {
		return typeof window !== "undefined" &&
			window.ovfAnalytics &&
			typeof window.ovfAnalytics === "object"
			? window.ovfAnalytics
			: null;
	}
	function trackAnalyticsEvent(
		category,
		action,
		name,
		value,
		options = { allowPaqFallback: true },
	) {
		const analytics = getAnalyticsFacade();
		if (analytics && typeof analytics.trackEvent === "function") {
			return analytics.trackEvent(category, action, name, value);
		}
		if (
			options.allowPaqFallback === false ||
			typeof window === "undefined" ||
			!window._paq ||
			typeof window._paq.push !== "function" ||
			typeof category !== "string" ||
			!category ||
			typeof action !== "string" ||
			!action
		) {
			return false;
		}
		const cmd = ["trackEvent", category, action];
		const hasNumericValue = typeof value === "number" && Number.isFinite(value);
		const hasName = name !== void 0 && name !== null && String(name).length > 0;
		if (hasNumericValue) {
			cmd.push(hasName ? String(name) : "");
			cmd.push(value);
		} else if (hasName) {
			cmd.push(String(name));
		}
		window._paq.push(cmd);
		return true;
	}

	// src/client/urls.ts
	function sanitizeUrl(rawUrl, origin) {
		if (!rawUrl || typeof rawUrl !== "string") {
			return "#";
		}
		const trimmed = rawUrl.trim();
		if (!trimmed || trimmed.startsWith("//") || trimmed.startsWith("/\\")) {
			return "#";
		}
		if (
			trimmed.startsWith("/") ||
			trimmed.startsWith("./") ||
			trimmed.startsWith("../")
		) {
			return trimmed;
		}
		try {
			const baseOrigin =
				origin ??
				(typeof window !== "undefined" && window.location?.origin
					? window.location.origin
					: "https://www.oceanviewflats.com");
			const parsed = new URL(trimmed, baseOrigin);
			if (parsed.protocol === "http:" || parsed.protocol === "https:") {
				return parsed.href;
			}
		} catch {
			return "#";
		}
		return "#";
	}

	// src/client/entries/guide.ts
	document.addEventListener("DOMContentLoaded", () => {
		const greetingBox = document.getElementById("guide-greeting-box");
		const displayPropertyEl = document.getElementById("display-apartment");
		const displayCheckIn = document.getElementById("display-check-in");
		const displayCheckOut = document.getElementById("display-check-out");
		const displayDoorCode = document.getElementById("display-door-code");
		const displayWifiSSID = document.getElementById("display-wifi-ssid");
		const displayWifiPassword = document.getElementById(
			"display-wifi-password",
		);
		const displayAssignedParking = document.getElementById(
			"display-parking-spot",
		);
		const btnCopyDoorCode = document.getElementById("btn-copy-door-code");
		const btnCopyWifiSSID = document.getElementById("btn-copy-wifi-ssid");
		const btnCopyWifiPass = document.getElementById("btn-copy-wifi-pass");
		const btnCopyAssignedParking = document.getElementById(
			"btn-copy-parking-spot",
		);
		const registryBanner = document.getElementById("guide-registry-banner");
		const registryLink = document.getElementById("registry-link");
		const credentialLockedNotice = document.getElementById(
			"credential-locked-notice",
		);
		const credentialLockedDesc = document.getElementById(
			"credential-locked-desc",
		);
		const credentialLockedBtn = document.getElementById(
			"credential-locked-btn",
		);
		const wifiLockedNotice = document.getElementById("wifi-locked-notice");
		const parkingLockedNotice = document.getElementById(
			"parking-locked-notice",
		);
		const copyAlert = document.getElementById("copy-alert");
		const copyAlertText = document.getElementById("copy-alert-text");
		const doorCodeCard = document.getElementById("door-code-card");
		const pageConfig = readPageConfig();
		const lang = resolveLang(pageConfig);
		const assetPrefix = resolveAssetPrefix(pageConfig, "../");
		const apiBase = resolveApiBase(pageConfig);
		const trackGuideEvent = (action, name, value) => {
			trackAnalyticsEvent("Guest Guide", action, name, value, {
				allowPaqFallback: false,
			});
		};
		const CREDENTIAL_TYPE_BY_BUTTON_ID = {
			"btn-copy-door-code": "door_code",
			"btn-copy-wifi-ssid": "wifi_ssid",
			"btn-copy-wifi-pass": "wifi_password",
			"btn-copy-parking-spot": "parking_spot",
		};
		const CREDENTIAL_TYPE_BY_TARGET_ID = {
			"display-door-code": "door_code",
			"display-wifi-ssid": "wifi_ssid",
			"display-wifi-password": "wifi_password",
			"display-parking-spot": "parking_spot",
		};
		const msgLockedDesc = translate("guideCredentialsLockedDesc");
		const msgVerifying = translate("guideCredentialsVerifying");
		const msgNotFound = translate("guideNoReservationFound");
		const msgCopied = translate("guideCopySuccess");
		const msgConcluded = translate("guideConcluded");
		const msgConcludedBadge = translate("guideConcludedBadge", {}, "");
		const msgParkingPlaceholder = translate(
			"guideParkingPlaceholder",
			{},
			"--",
		);
		const urlParams = new URLSearchParams(window.location?.search || "");
		const reservationUid = (
			urlParams.get("code") ||
			urlParams.get("token") ||
			""
		).trim();
		const rawPropertyParam = (
			urlParams.get("property") ||
			urlParams.get("prop") ||
			urlParams.get("apt") ||
			""
		).trim();
		const hasPropertyContext = Boolean(rawPropertyParam || reservationUid);
		const propertyNumber =
			(rawPropertyParam || "1606").replace(/\D/g, "") || "1606";
		const rawGuestName = urlParams.get("guest") || urlParams.get("name") || "";
		const rawCheckIn =
			urlParams.get("check_in") || urlParams.get("checkin") || "";
		const rawCheckOut =
			urlParams.get("check_out") || urlParams.get("checkout") || "";
		const defaultRegistryUrl = resolveRegistryUrl(pageConfig, lang, {
			property: propertyNumber,
			reservationUid: reservationUid || void 0,
			checkIn: rawCheckIn || void 0,
			checkOut: rawCheckOut || void 0,
		});
		function setInitialDisplayDetails(name, checkIn, checkOut, prop) {
			if (displayPropertyEl) {
				displayPropertyEl.textContent = `OceanViewFlats ${prop || propertyNumber}`;
			}
			if (displayCheckIn && checkIn) {
				displayCheckIn.textContent = checkIn;
			}
			if (displayCheckOut && checkOut) {
				displayCheckOut.textContent = checkOut;
			}
			if (greetingBox) {
				if (name) {
					greetingBox.textContent = translate("guideWelcomeWithGuest", {
						guestName: name,
					});
				} else {
					greetingBox.textContent = translate("guideWelcomeGeneric");
				}
			}
		}
		function setCopyButtonsDisabled(buttons, disabled) {
			buttons.forEach((btn) => {
				if (!btn) return;
				btn.disabled = disabled;
				if (disabled) {
					btn.setAttribute("aria-disabled", "true");
					btn.classList.add("opacity-40", "cursor-not-allowed");
				} else {
					btn.removeAttribute("aria-disabled");
					btn.classList.remove("opacity-40", "cursor-not-allowed");
				}
			});
		}
		function setLockedState(targetRegistryUrl, reasonMsg) {
			if (displayDoorCode) displayDoorCode.textContent = "••••••";
			if (displayWifiSSID) displayWifiSSID.textContent = "••••••";
			if (displayWifiPassword) displayWifiPassword.textContent = "••••••";
			if (displayAssignedParking) {
				displayAssignedParking.textContent = hasPropertyContext
					? "••••••"
					: msgParkingPlaceholder;
			}
			setCopyButtonsDisabled(
				[
					btnCopyDoorCode,
					btnCopyWifiSSID,
					btnCopyWifiPass,
					btnCopyAssignedParking,
				],
				true,
			);
			if (credentialLockedNotice) {
				credentialLockedNotice.classList.remove("hidden");
			}
			if (wifiLockedNotice) wifiLockedNotice.classList.remove("hidden");
			if (parkingLockedNotice) {
				if (hasPropertyContext) {
					parkingLockedNotice.classList.remove("hidden");
				} else {
					parkingLockedNotice.classList.add("hidden");
				}
			}
			if (credentialLockedDesc && reasonMsg) {
				credentialLockedDesc.textContent = reasonMsg;
			}
			const effectiveRegistryUrl = sanitizeUrl(
				targetRegistryUrl || defaultRegistryUrl,
			);
			if (registryLink) registryLink.href = effectiveRegistryUrl;
			if (credentialLockedBtn) credentialLockedBtn.href = effectiveRegistryUrl;
			if (registryBanner) registryBanner.style.display = "";
		}
		function setUnlockedState(credentials, reservation) {
			if (displayDoorCode && credentials?.door_code) {
				const doorCode = credentials.door_code;
				displayDoorCode.textContent = doorCode.endsWith("#")
					? doorCode
					: `${doorCode}#`;
			}
			if (displayWifiSSID && credentials?.wifi_ssid) {
				displayWifiSSID.textContent = credentials.wifi_ssid;
			}
			if (displayWifiPassword && credentials?.wifi_password) {
				displayWifiPassword.textContent = credentials.wifi_password;
			}
			if (displayAssignedParking) {
				if (credentials?.parking_spot) {
					const bay = credentials.parking_spot;
					displayAssignedParking.textContent = bay.startsWith("#")
						? bay
						: `#${bay}`;
					setCopyButtonsDisabled([btnCopyAssignedParking], false);
				} else {
					displayAssignedParking.textContent = msgParkingPlaceholder;
					setCopyButtonsDisabled([btnCopyAssignedParking], true);
				}
			}
			setCopyButtonsDisabled(
				[btnCopyDoorCode, btnCopyWifiSSID, btnCopyWifiPass],
				false,
			);
			if (credentialLockedNotice)
				credentialLockedNotice.classList.add("hidden");
			if (wifiLockedNotice) wifiLockedNotice.classList.add("hidden");
			if (parkingLockedNotice) parkingLockedNotice.classList.add("hidden");
			if (registryBanner) {
				registryBanner.style.display = "none";
			}
			if (reservation) {
				setInitialDisplayDetails(
					reservation.guest_name,
					reservation.check_in,
					reservation.check_out,
					reservation.property_id,
				);
			}
		}
		function displayConcludedState(message) {
			const concludedBadge = (msgConcludedBadge || "").trim();
			const concludedText = message || msgConcluded;
			if (displayCheckIn) displayCheckIn.textContent = "--";
			if (displayCheckOut) displayCheckOut.textContent = "--";
			if (displayPropertyEl)
				displayPropertyEl.textContent = "OceanViewFlats --";
			if (displayDoorCode) displayDoorCode.textContent = "--";
			if (displayWifiSSID) displayWifiSSID.textContent = "--";
			if (displayWifiPassword) displayWifiPassword.textContent = "--";
			if (displayAssignedParking) displayAssignedParking.textContent = "--";
			if (greetingBox) {
				greetingBox.textContent = translate("guideWelcomeGeneric");
			}
			if (registryBanner) {
				registryBanner.style.display = "none";
			}
			if (credentialLockedNotice)
				credentialLockedNotice.classList.add("hidden");
			if (wifiLockedNotice) wifiLockedNotice.classList.add("hidden");
			if (parkingLockedNotice) parkingLockedNotice.classList.add("hidden");
			setCopyButtonsDisabled(
				[
					btnCopyDoorCode,
					btnCopyWifiSSID,
					btnCopyWifiPass,
					btnCopyAssignedParking,
				],
				true,
			);
			if (doorCodeCard) {
				doorCodeCard.className =
					"bg-gradient-to-br from-amber-500/10 via-slate-900/5 to-slate-900/10 rounded-3xl p-5 md:p-6 border border-amber-500/20 flex flex-col justify-between text-slate-800 shadow-sm";
				const topGroup = document.createElement("div");
				topGroup.className = "space-y-3";
				const headerRow = document.createElement("div");
				headerRow.className =
					"flex items-center space-x-2 text-amber-800 font-bold text-xs uppercase tracking-wider";
				const iconWrap = document.createElement("span");
				iconWrap.className =
					"p-1.5 bg-amber-500/15 text-amber-700 rounded-lg shrink-0";
				const svgNs = "http://www.w3.org/2000/svg";
				const calSvg = document.createElementNS(svgNs, "svg");
				calSvg.setAttribute("width", "16");
				calSvg.setAttribute("height", "16");
				calSvg.setAttribute("viewBox", "0 0 24 24");
				calSvg.setAttribute("fill", "none");
				calSvg.setAttribute("stroke", "currentColor");
				calSvg.setAttribute("stroke-width", "2");
				calSvg.setAttribute("stroke-linecap", "round");
				calSvg.setAttribute("stroke-linejoin", "round");
				const rect = document.createElementNS(svgNs, "rect");
				rect.setAttribute("width", "18");
				rect.setAttribute("height", "18");
				rect.setAttribute("x", "3");
				rect.setAttribute("y", "4");
				rect.setAttribute("rx", "2");
				rect.setAttribute("ry", "2");
				calSvg.appendChild(rect);
				for (const [x1, x2, y1, y2] of [
					["16", "16", "2", "6"],
					["8", "8", "2", "6"],
					["3", "21", "10", "10"],
				]) {
					const line = document.createElementNS(svgNs, "line");
					line.setAttribute("x1", x1);
					line.setAttribute("x2", x2);
					line.setAttribute("y1", y1);
					line.setAttribute("y2", y2);
					calSvg.appendChild(line);
				}
				iconWrap.appendChild(calSvg);
				const badgeEl = document.createElement("span");
				badgeEl.id = "concluded-badge-text";
				badgeEl.textContent = concludedBadge || concludedText;
				headerRow.appendChild(iconWrap);
				headerRow.appendChild(badgeEl);
				const bodyCard = document.createElement("div");
				bodyCard.className =
					"p-4 bg-slate-900 text-slate-100 rounded-2xl border border-slate-800";
				const bodyEl = document.createElement("p");
				bodyEl.id = "concluded-body-text";
				bodyEl.className = "text-xs leading-relaxed text-slate-300 font-medium";
				bodyEl.textContent = concludedText;
				bodyCard.appendChild(bodyEl);
				topGroup.appendChild(headerRow);
				topGroup.appendChild(bodyCard);
				const footerRow = document.createElement("div");
				footerRow.className =
					"mt-4 pt-3 border-t border-amber-500/15 text-[11px] text-slate-500 font-semibold flex items-center justify-between";
				const brandSpan = document.createElement("span");
				brandSpan.textContent = "OceanViewFlats";
				const footerBadgeEl = document.createElement("span");
				footerBadgeEl.id = "concluded-footer-badge";
				footerBadgeEl.className = "text-amber-700/80";
				if (concludedBadge) footerBadgeEl.textContent = `• ${concludedBadge}`;
				footerRow.appendChild(brandSpan);
				footerRow.appendChild(footerBadgeEl);
				doorCodeCard.replaceChildren(topGroup, footerRow);
			}
		}
		const todayCot = getTodayCotDateString();
		const isUrlCheckOutConcluded = Boolean(
			rawCheckOut &&
				/^\d{4}-\d{2}-\d{2}$/.test(rawCheckOut) &&
				rawCheckOut < todayCot,
		);
		if (isUrlCheckOutConcluded) {
			displayConcludedState(msgConcluded);
			trackGuideEvent("Access State", "concluded");
			return;
		}
		setInitialDisplayDetails(
			rawGuestName,
			rawCheckIn,
			rawCheckOut,
			propertyNumber,
		);
		setLockedState(
			defaultRegistryUrl,
			reservationUid ? msgVerifying : msgNotFound,
		);
		if (!reservationUid) {
			setLockedState(defaultRegistryUrl, msgNotFound);
			trackGuideEvent("Access State", "not_found");
		} else {
			const apiUrl = `${apiBase}guide-access.php?code=${encodeURIComponent(reservationUid)}&lang=${encodeURIComponent(lang)}`;
			fetch(apiUrl, {
				method: "GET",
				headers: {
					"X-Requested-With": "XMLHttpRequest",
					Accept: "application/json",
				},
			})
				.then((response) =>
					response.json().then((data) => ({
						status: response.status,
						data,
					})),
				)
				.then(({ status, data }) => {
					if (status === 403 && data.status === "concluded") {
						displayConcludedState(data.message || msgConcluded);
						trackGuideEvent("Access State", "concluded");
					} else if (status === 200 && data.verified && data.credentials) {
						setUnlockedState(data.credentials, data.reservation);
						trackGuideEvent("Access State", "unlocked");
					} else if (data.status === "registry_required") {
						if (data.reservation) {
							setInitialDisplayDetails(
								data.reservation.guest_name,
								data.reservation.check_in,
								data.reservation.check_out,
								data.reservation.property_id,
							);
						}
						let dynamicRegUrl = defaultRegistryUrl;
						if (data.registry_url) {
							if (
								data.registry_url.startsWith("http://") ||
								data.registry_url.startsWith("https://")
							) {
								dynamicRegUrl = data.registry_url;
							} else {
								dynamicRegUrl = `${assetPrefix}${data.registry_url.replace(/^\//, "")}`;
							}
						}
						setLockedState(dynamicRegUrl, data.message || msgLockedDesc);
						trackGuideEvent("Access State", "registry_required");
					} else if (
						status >= 500 ||
						data.status === "error" ||
						data.status === "service_unavailable"
					) {
						setLockedState(defaultRegistryUrl, msgLockedDesc);
						trackGuideEvent("Access State", "network_error");
					} else {
						setLockedState(defaultRegistryUrl, data.message || msgNotFound);
						trackGuideEvent("Access State", "not_found");
					}
				})
				.catch((err) => {
					console.error("Error verifying guide access:", err);
					setLockedState(defaultRegistryUrl, msgLockedDesc);
					trackGuideEvent("Access State", "network_error");
				});
		}
		const copyButtons = [
			btnCopyDoorCode,
			btnCopyWifiSSID,
			btnCopyWifiPass,
			btnCopyAssignedParking,
		];
		copyButtons.forEach((btn) => {
			if (!btn) return;
			btn.addEventListener("click", (e) => {
				e.preventDefault();
				if (btn.disabled || btn.classList.contains("cursor-not-allowed")) {
					return;
				}
				const targetId = btn.getAttribute("data-copy-target") || "";
				const targetEl = document.getElementById(targetId);
				if (!targetEl) return;
				const textToCopy = (targetEl.textContent || "").trim();
				if (
					textToCopy === "--" ||
					textToCopy === "••••••" ||
					textToCopy === msgParkingPlaceholder
				) {
					return;
				}
				navigator.clipboard
					.writeText(textToCopy)
					.then(() => {
						const credentialType =
							CREDENTIAL_TYPE_BY_BUTTON_ID[btn.id] ||
							CREDENTIAL_TYPE_BY_TARGET_ID[targetId] ||
							"";
						if (credentialType) {
							trackGuideEvent("Credential Copied", credentialType);
						}
						if (copyAlert && copyAlertText) {
							copyAlertText.textContent = msgCopied;
							copyAlert.classList.remove("opacity-0", "translate-y-24");
							copyAlert.classList.add("opacity-100", "translate-y-0");
							const originalNodes = Array.from(btn.childNodes).map((n) =>
								n.cloneNode(true),
							);
							const checkSvg = document.createElementNS(
								"http://www.w3.org/2000/svg",
								"svg",
							);
							checkSvg.setAttribute("width", "14");
							checkSvg.setAttribute("height", "14");
							checkSvg.setAttribute("viewBox", "0 0 24 24");
							checkSvg.setAttribute("fill", "none");
							checkSvg.setAttribute("stroke", "currentColor");
							checkSvg.setAttribute("stroke-width", "3");
							checkSvg.setAttribute("stroke-linecap", "round");
							checkSvg.setAttribute("stroke-linejoin", "round");
							checkSvg.setAttribute("class", "text-emerald-400");
							const poly = document.createElementNS(
								"http://www.w3.org/2000/svg",
								"polyline",
							);
							poly.setAttribute("points", "20 6 9 17 4 12");
							checkSvg.appendChild(poly);
							btn.replaceChildren(checkSvg);
							setTimeout(() => {
								copyAlert.classList.remove("opacity-100", "translate-y-0");
								copyAlert.classList.add("opacity-0", "translate-y-24");
								btn.replaceChildren(...originalNodes);
							}, 2e3);
						}
					})
					.catch((err) => {
						console.error("Failed to copy text: ", err);
					});
			});
		});
		if (registryLink) {
			registryLink.addEventListener("click", () => {
				trackGuideEvent("Unlock Registry Click", "banner");
			});
		}
		if (credentialLockedBtn) {
			credentialLockedBtn.addEventListener("click", () => {
				trackGuideEvent("Unlock Registry Click", "credential_card");
			});
		}
	});
})();
