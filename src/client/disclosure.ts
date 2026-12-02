export interface DisclosureElements {
	group: HTMLElement | null;
	toggle: HTMLElement | null;
	panel: HTMLElement | null;
	closeButton?: HTMLElement | null;
	focusOutContainer?: HTMLElement | null;
	mode?: "visibility" | "hidden";
	openAriaLabel?: string;
	closeAriaLabel?: string;
	closeOnLinkClick?: boolean;
	focusFirstOnOpen?: boolean;
}

export function bindDisclosure({
	group,
	toggle,
	panel,
	closeButton = null,
	focusOutContainer = null,
	mode = "visibility",
	openAriaLabel = "",
	closeAriaLabel = "",
	closeOnLinkClick = false,
	focusFirstOnOpen = false,
}: DisclosureElements) {
	if (!group || !panel) return null;

	const groupEl = group;
	const panelEl = panel;
	const trigger = toggle || groupEl;

	function isOpen(): boolean {
		if (mode === "hidden") {
			return (
				Boolean(toggle && toggle.getAttribute("aria-expanded") === "true") &&
				!panelEl.classList.contains("hidden")
			);
		}
		if (toggle && toggle.getAttribute("aria-expanded") === "true") {
			return true;
		}
		return (
			panelEl.classList.contains("opacity-100") &&
			!panelEl.classList.contains("invisible")
		);
	}

	function isInside(node: Node | null): boolean {
		if (!node) return false;
		return (
			node === groupEl ||
			node === toggle ||
			node === panelEl ||
			(typeof groupEl.contains === "function" && groupEl.contains(node)) ||
			Boolean(
				toggle &&
					typeof toggle.contains === "function" &&
					toggle.contains(node),
			) ||
			(typeof panelEl.contains === "function" && panelEl.contains(node))
		);
	}

	function close(restoreFocus = false): void {
		if (mode === "hidden") {
			panelEl.classList.add("hidden");
			if (typeof panelEl.setAttribute === "function") {
				panelEl.setAttribute("hidden", "");
			}
			panelEl.hidden = true;
		} else {
			panelEl.classList.remove("opacity-100", "visible");
			panelEl.classList.add("opacity-0", "invisible");
		}
		if (toggle) {
			toggle.setAttribute("aria-expanded", "false");
			if (openAriaLabel) {
				toggle.setAttribute("aria-label", openAriaLabel);
			}
			if (restoreFocus && typeof toggle.focus === "function") {
				toggle.focus();
			}
		}
	}

	function open(): void {
		if (mode === "hidden") {
			panelEl.classList.remove("hidden");
			if (typeof panelEl.removeAttribute === "function") {
				panelEl.removeAttribute("hidden");
			}
			panelEl.hidden = false;
		} else {
			panelEl.classList.remove("hidden", "opacity-0", "invisible");
			panelEl.classList.add("opacity-100", "visible");
		}
		if (toggle) {
			toggle.setAttribute("aria-expanded", "true");
			if (closeAriaLabel) {
				toggle.setAttribute("aria-label", closeAriaLabel);
			}
		}
		if (focusFirstOnOpen) {
			const firstFocusable =
				closeButton ||
				(typeof panelEl.querySelector === "function"
					? (panelEl.querySelector("a, button") as HTMLElement | null)
					: null);
			if (firstFocusable && typeof firstFocusable.focus === "function") {
				firstFocusable.focus();
			}
		}
	}

	trigger.addEventListener("click", (e) => {
		if (e && typeof e.stopPropagation === "function") {
			e.stopPropagation();
		}
		if (isOpen()) {
			close(false);
		} else {
			open();
		}
	});

	if (closeButton) {
		closeButton.addEventListener("click", (e) => {
			if (e && typeof e.stopPropagation === "function") {
				e.stopPropagation();
			}
			close(true);
		});
	}

	if (closeOnLinkClick && typeof panelEl.querySelectorAll === "function") {
		const links = panelEl.querySelectorAll("a");
		links.forEach((link) => {
			link.addEventListener("click", () => {
				close(false);
			});
		});
	}

	document.addEventListener("click", (e) => {
		const target = (e?.target as Node | null) ?? null;
		if (isOpen() && !isInside(target)) {
			close(false);
		}
	});

	const handleKeydown = (e: KeyboardEvent) => {
		if (e && (e.key === "Escape" || e.key === "Esc") && isOpen()) {
			if (typeof e.preventDefault === "function") {
				e.preventDefault();
			}
			close(true);
		}
	};

	document.addEventListener("keydown", handleKeydown);
	if (toggle) {
		toggle.addEventListener("keydown", handleKeydown);
	}
	panelEl.addEventListener("keydown", handleKeydown);

	const focusTarget = focusOutContainer || groupEl;
	focusTarget.addEventListener("focusout", (e: FocusEvent) => {
		const relatedTarget = (e?.relatedTarget as Node | null) ?? null;
		if (isOpen() && relatedTarget && !isInside(relatedTarget)) {
			close(false);
		}
	});

	return { isOpen, open, close };
}
