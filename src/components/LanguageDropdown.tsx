import { ChevronDown, Globe } from "lucide-react";
import React from "react";
import { getLocaleHref, SITE_LOCALE_OPTIONS } from "../constants/config";
import { CHROME_THEME } from "../constants/theme";
import { dict } from "../i18n/dict";
import type { Lang } from "../types";

interface LanguageDropdownProps {
	currentLang: Lang;
	englishHref?: string;
}

export const LanguageDropdown = ({
	currentLang,
	englishHref = "./",
}: LanguageDropdownProps) => {
	const t = dict[currentLang];
	const currentLangObj =
		SITE_LOCALE_OPTIONS.find((l) => l.code === currentLang) ||
		SITE_LOCALE_OPTIONS[0];
	const otherLangs = SITE_LOCALE_OPTIONS.filter((l) => l.code !== currentLang);

	return (
		<div className={CHROME_THEME.langGroup} id="lang-toggle-group">
			<button
				type="button"
				className={CHROME_THEME.langToggle}
				id="lang-toggle"
				aria-label={`${t.navLangAriaLabel}: ${currentLangObj.label}`}
				aria-haspopup="true"
				aria-expanded="false"
				aria-controls="lang-dropdown"
			>
				<Globe className={CHROME_THEME.langGlobeIcon} aria-hidden="true" />
				<span className={CHROME_THEME.langCodeMobile} aria-hidden="true">
					{currentLangObj.shortCode}
				</span>
				<span className={CHROME_THEME.langLabelDesktop}>
					{currentLangObj.label}
				</span>
				<ChevronDown
					className={CHROME_THEME.langChevronIcon}
					aria-hidden="true"
				/>
			</button>

			{/* Dropdown Menu */}
			<div id="lang-dropdown" className={CHROME_THEME.langDropdownWrapper}>
				<div className={CHROME_THEME.langDropdownCard}>
					<ul className={CHROME_THEME.langDropdownList}>
						{otherLangs.map((lang) => (
							<li key={lang.code}>
								<a
									href={getLocaleHref(lang.code, { englishHref })}
									className={CHROME_THEME.langDropdownItem}
									data-lang-target={lang.code}
								>
									{lang.label}
								</a>
							</li>
						))}
					</ul>
				</div>
			</div>
		</div>
	);
};
