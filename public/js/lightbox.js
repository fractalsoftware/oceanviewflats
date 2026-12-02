(() => {
	// src/client/runtime.ts
	function readPageConfig() {
		if (
			typeof window !== "undefined" &&
			typeof window.getPageConfig === "function"
		) {
			return window.getPageConfig() || {};
		}
		if (
			typeof document !== "undefined" &&
			typeof document.getElementById === "function"
		) {
			try {
				const el = document.getElementById("ovf-page-config");
				return el?.textContent ? JSON.parse(el.textContent) : {};
			} catch {
				return {};
			}
		}
		return {};
	}
	function translate(key, params, fallback) {
		if (typeof window !== "undefined" && typeof window.t === "function") {
			return window.t(key, params, fallback);
		}
		return fallback !== void 0 ? fallback : key;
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
	function resolvePagePropertyId(pageConfig, defaultPropertyId = "1707") {
		const analytics = getAnalyticsFacade();
		if (analytics && typeof analytics.getContext === "function") {
			const ctxProperty = analytics.getContext().propertyId;
			if (ctxProperty === "1707" || ctxProperty === "1606") {
				return ctxProperty;
			}
		}
		const cfg =
			pageConfig && typeof pageConfig === "object"
				? pageConfig
				: readPageConfig();
		const bookingProp = cfg.booking?.propertyId;
		if (bookingProp === "1707" || bookingProp === "1606") {
			return bookingProp;
		}
		const cfgProperty = cfg.analytics?.propertyId;
		if (cfgProperty === "1707" || cfgProperty === "1606") {
			return cfgProperty;
		}
		const pathname =
			typeof window !== "undefined" ? window.location?.pathname || "" : "";
		if (pathname.includes("1606")) return "1606";
		if (pathname.includes("1707")) return "1707";
		return defaultPropertyId;
	}

	// src/client/entries/lightbox.ts
	document.addEventListener("DOMContentLoaded", () => {
		const dialog = document.getElementById("lightbox-dialog");
		if (!dialog) return;
		const triggers = document.querySelectorAll(".gallery-trigger");
		const btnViewAll = document.getElementById("btn-view-all-photos");
		const imgActive = document.getElementById("lightbox-active-img");
		const txtCounter = document.getElementById("lightbox-counter");
		const txtCaption = document.getElementById("lightbox-caption");
		const btnClose = document.getElementById("lightbox-close");
		const btnPrev = document.getElementById("lightbox-prev");
		const btnNext = document.getElementById("lightbox-next");
		const announcer = document.getElementById("lightbox-announcer");
		let currentIndex = 0;
		let lastFocusedElement = null;
		const imagesData = [];
		const viewedPhotoIndices = /* @__PURE__ */ new Set();
		const galleryPropertyId = resolvePagePropertyId(null, "portfolio");
		triggers.forEach((trigger) => {
			const rawIdx = trigger.getAttribute("data-index");
			const index = rawIdx !== null ? Number.parseInt(rawIdx, 10) : Number.NaN;
			if (Number.isNaN(index)) return;
			imagesData[index] = {
				src: trigger.getAttribute("data-src") || "",
				alt: trigger.getAttribute("data-alt") || "",
				caption: trigger.getAttribute("data-caption") || "",
			};
		});
		const cleanImages = imagesData.filter((item) => item !== void 0);
		function showImage(index) {
			if (cleanImages.length === 0 || !imgActive) return;
			if (index < 0) {
				currentIndex = cleanImages.length - 1;
			} else if (index >= cleanImages.length) {
				currentIndex = 0;
			} else {
				currentIndex = index;
			}
			if (!viewedPhotoIndices.has(currentIndex)) {
				viewedPhotoIndices.add(currentIndex);
				trackAnalyticsEvent(
					"Gallery",
					"Photo Viewed",
					`${galleryPropertyId}:photo_${currentIndex + 1}`,
					viewedPhotoIndices.size,
				);
			}
			const activeImg = cleanImages[currentIndex];
			imgActive.classList.remove("opacity-100", "scale-100");
			imgActive.classList.add("opacity-0", "scale-95");
			setTimeout(() => {
				if (!imgActive) return;
				imgActive.src = activeImg.src;
				imgActive.alt = activeImg.alt;
				if (txtCaption) txtCaption.textContent = activeImg.caption;
				if (txtCounter) {
					txtCounter.textContent = translate(
						"imageCounter",
						{
							current: currentIndex + 1,
							total: cleanImages.length,
						},
						`${currentIndex + 1} / ${cleanImages.length}`,
					);
				}
				imgActive.onload = () => {
					imgActive.classList.remove("opacity-0", "scale-95");
					imgActive.classList.add("opacity-100", "scale-100");
				};
				if (announcer) {
					announcer.textContent = translate("lightboxAnnounceFormat", {
						current: currentIndex + 1,
						total: cleanImages.length,
						caption: activeImg.caption,
					});
				}
			}, 150);
		}
		function openLightbox(index, source = "thumbnail") {
			if (!dialog) return;
			lastFocusedElement = document.activeElement;
			dialog.showModal();
			dialog.classList.remove("opacity-0", "pointer-events-none");
			dialog.classList.add("opacity-100", "pointer-events-auto");
			if (document.body?.style) {
				document.body.style.overflow = "hidden";
			}
			const triggerSource = source === "view_all" ? "view_all" : "thumbnail";
			trackAnalyticsEvent(
				"Gallery",
				"Lightbox Open",
				`${galleryPropertyId}:${triggerSource}`,
			);
			showImage(index);
			if (btnClose && typeof btnClose.focus === "function") {
				setTimeout(() => btnClose.focus(), 50);
			}
		}
		function closeLightbox() {
			if (!dialog) return;
			dialog.classList.remove("opacity-100", "pointer-events-auto");
			dialog.classList.add("opacity-0", "pointer-events-none");
			setTimeout(() => {
				if (!dialog) return;
				dialog.close();
				if (document.body?.style) {
					document.body.style.overflow = "";
				}
				if (
					lastFocusedElement &&
					typeof lastFocusedElement.focus === "function"
				) {
					lastFocusedElement.focus();
				}
			}, 300);
		}
		triggers.forEach((trigger) => {
			trigger.addEventListener("click", (e) => {
				if (e && typeof e.preventDefault === "function") {
					e.preventDefault();
				}
				const rawIdx = trigger.getAttribute("data-index");
				const index =
					rawIdx !== null ? Number.parseInt(rawIdx, 10) : Number.NaN;
				openLightbox(Number.isNaN(index) ? 0 : index, "thumbnail");
			});
		});
		if (btnViewAll) {
			btnViewAll.addEventListener("click", (e) => {
				if (e && typeof e.preventDefault === "function") {
					e.preventDefault();
				}
				openLightbox(0, "view_all");
			});
		}
		if (btnClose) btnClose.addEventListener("click", closeLightbox);
		if (btnPrev) {
			btnPrev.addEventListener("click", () => showImage(currentIndex - 1));
		}
		if (btnNext) {
			btnNext.addEventListener("click", () => showImage(currentIndex + 1));
		}
		dialog.addEventListener("cancel", (e) => {
			if (e && typeof e.preventDefault === "function") {
				e.preventDefault();
			}
			closeLightbox();
		});
		if (
			typeof HTMLDialogElement !== "undefined" &&
			!("closedBy" in HTMLDialogElement.prototype)
		) {
			dialog.addEventListener("click", (event) => {
				if (event.target !== dialog) return;
				const rect = dialog.getBoundingClientRect();
				const isDialogContent =
					rect.top <= event.clientY &&
					event.clientY <= rect.top + rect.height &&
					rect.left <= event.clientX &&
					event.clientX <= rect.left + rect.width;
				if (!isDialogContent) {
					closeLightbox();
				}
			});
		}
		dialog.addEventListener("keydown", (e) => {
			if (e.key === "ArrowRight") {
				if (typeof e.preventDefault === "function") e.preventDefault();
				showImage(currentIndex + 1);
			} else if (e.key === "ArrowLeft") {
				if (typeof e.preventDefault === "function") e.preventDefault();
				showImage(currentIndex - 1);
			}
		});
		dialog.addEventListener("keydown", (e) => {
			if (e.key === "Tab") {
				const focusables = dialog.querySelectorAll("button:not([disabled])");
				if (focusables.length === 0) return;
				const first = focusables[0];
				const last = focusables[focusables.length - 1];
				if (e.shiftKey) {
					if (document.activeElement === first) {
						last.focus();
						e.preventDefault();
					}
				} else if (document.activeElement === last) {
					first.focus();
					e.preventDefault();
				}
			}
		});
		let touchStartX = 0;
		let touchStartY = 0;
		let touchEndX = 0;
		let touchEndY = 0;
		dialog.addEventListener(
			"touchstart",
			(e) => {
				if (!e.changedTouches?.[0]) return;
				touchStartX = e.changedTouches[0].screenX;
				touchStartY = e.changedTouches[0].screenY;
			},
			{ passive: true },
		);
		dialog.addEventListener(
			"touchend",
			(e) => {
				if (!e.changedTouches?.[0]) return;
				touchEndX = e.changedTouches[0].screenX;
				touchEndY = e.changedTouches[0].screenY;
				const deltaX = touchEndX - touchStartX;
				const deltaY = touchEndY - touchStartY;
				if (Math.abs(deltaX) > 50 && Math.abs(deltaY) < 40) {
					showImage(deltaX < 0 ? currentIndex + 1 : currentIndex - 1);
				}
			},
			{ passive: true },
		);
	});
})();
