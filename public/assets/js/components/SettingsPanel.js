import { escapeHtml } from "./TrackCard.js?v=9";
import { t, LANGUAGE_NAMES } from "../i18n.js?v=1";

const CATEGORIES = [
  ["account", "settings.catAccount", "◉"],
  ["playback", "settings.catPlayback", "♫"],
  ["appearance", "settings.catAppearance", "◐"],
  ["library", "settings.catLibrary", "▤"],
  ["notifications", "settings.catNotifications", "♧"],
  ["privacy", "settings.catPrivacy", "◇"]
];

const THEME_NAMES = {
  dark: "Dark Editorial",
  minimal: "Minimal",
  glassmorphism: "Glassmorphism",
  retro: "Retro",
  cyberpunk: "Cyberpunk",
  neon: "Neon",
  monochrome: "themes.monochrome",
  custom: "themes.custom"
};

const COLORS = {
  dark: { accent: "#4f8ff7", background: "#070b14", surface: "#0d1524", surfaceElevated: "#152238", text: "#e8eef7", textSecondary: "#98a8bf", border: "#1e2e4a" },
  minimal: { accent: "#262a30", background: "#f2f3f5", surface: "#fafafa", surfaceElevated: "#e8e9ec", text: "#202126", textSecondary: "#6d7077", border: "#dfe1e5" },
  glassmorphism: { accent: "#5cc8e6", background: "#081226", surface: "#122544", surfaceElevated: "#1c3a66", text: "#e6f2fb", textSecondary: "#9db8d4", border: "#2a4d77" },
  retro: { accent: "#8fa8d8", background: "#0a0f1c", surface: "#101a2e", surfaceElevated: "#182740", text: "#dfe9f7", textSecondary: "#93a6c2", border: "#243754" },
  cyberpunk: { accent: "#6f7df0", background: "#050a14", surface: "#0b1626", surfaceElevated: "#122338", text: "#e6f0fd", textSecondary: "#93a9c9", border: "#1e3857" },
  neon: { accent: "#9a8cf5", background: "#0a0e1e", surface: "#121830", surfaceElevated: "#1b2348", text: "#edf0ff", textSecondary: "#a5add6", border: "#2b3463" },
  monochrome: { accent: "#c9d6e8", background: "#0d1117", surface: "#161c26", surfaceElevated: "#1f2837", text: "#eef2f8", textSecondary: "#9aa7ba", border: "#2a3648" },
  custom: { accent: "#4f8ff7", background: "#070b14", surface: "#0d1524", surfaceElevated: "#152238", text: "#e8eef7", textSecondary: "#98a8bf", border: "#1e2e4a" }
};

function option(value, label, selected) {
  return `<option value="${escapeHtml(value)}"${value === selected ? " selected" : ""}>${escapeHtml(label)}</option>`;
}

function row(title, description, control, className = "") {
  return `<div class="setting-row ${className}"><div class="setting-description"><strong>${title}</strong><span>${description}</span></div><div class="setting-control">${control}</div></div>`;
}

function checkbox(key, checked, label) {
  return `<input type="checkbox" data-preference="${key}" aria-label="${label}"${checked ? " checked" : ""}>`;
}

function colorControl(name, label, value) {
  return `<input type="color" data-appearance="${name}" aria-label="${label}" value="${escapeHtml(value)}">`;
}

function rangeControl(name, label, value, min, max, suffix = "") {
  return `<label class="range-control"><input type="range" data-appearance="${name}" aria-label="${label}" min="${min}" max="${max}" value="${value}"><output data-range-output="${name}">${value}${suffix}</output></label>`;
}

function appearancePanel(preferences) {
  const theme = preferences.theme || "dark";
  const colors = COLORS[theme] || COLORS.dark;
  const pref = (name, fallback) => preferences[`appearance.${name}`] ?? fallback;
  const themeOptions = Object.entries(THEME_NAMES)
    .map(([value, label]) => option(value, value === "monochrome" || value === "custom" ? t(label) : label, theme))
    .join("");
  return `<section class="settings-section">
    <div class="settings-section-heading"><span class="eyebrow">${t("appearance.eyebrow")}</span><h2>${t("appearance.title")}</h2><p>${t("appearance.desc")}</p></div>
    ${row(t("appearance.theme"), t("appearance.themeDesc"), `<select data-preference="theme" aria-label="${t("appearance.theme")}">${themeOptions}</select>`)}
    <div class="appearance-group"><h3>${t("appearance.groupColors")}</h3>
      ${row(t("appearance.accent"), t("appearance.accentDesc"), colorControl("accent", t("appearance.accent"), pref("accent", colors.accent)))}
      ${row(t("appearance.background"), t("appearance.backgroundDesc"), colorControl("background", t("appearance.backgroundAria"), pref("background", colors.background)))}
      ${row(t("appearance.surface"), t("appearance.surfaceDesc"), colorControl("surface", t("appearance.surfaceAria"), pref("surface", colors.surface)))}
      ${row(t("appearance.surfaceRaised"), t("appearance.surfaceRaisedDesc"), colorControl("surfaceElevated", t("appearance.surfaceRaisedAria"), pref("surfaceElevated", colors.surfaceElevated)))}
      ${row(t("appearance.text"), t("appearance.textDesc"), colorControl("text", t("appearance.textAria"), pref("text", colors.text)))}
      ${row(t("appearance.textSecondary"), t("appearance.textSecondaryDesc"), colorControl("textSecondary", t("appearance.textSecondaryAria"), pref("textSecondary", colors.textSecondary)))}
      ${row(t("appearance.border"), t("appearance.borderDesc"), colorControl("border", t("appearance.borderAria"), pref("border", colors.border)))}
    </div>
    <div class="appearance-group"><h3>${t("appearance.groupSurfaces")}</h3>
      ${row(t("appearance.transparency"), t("appearance.transparencyDesc"), rangeControl("transparency", t("appearance.transparency"), pref("transparency", theme === "glassmorphism" ? 82 : 100), 55, 100, "%"))}
      ${row(t("appearance.blur"), t("appearance.blurDesc"), rangeControl("blur", t("appearance.blurAria"), pref("blur", theme === "glassmorphism" ? 8 : 0), 0, 18, " px"))}
      ${row(t("appearance.shadow"), t("appearance.shadowDesc"), rangeControl("shadow", t("appearance.shadowAria"), pref("shadow", theme === "glassmorphism" ? 18 : 8), 0, 50, "%"))}
      ${row(t("appearance.radius"), t("appearance.radiusDesc"), rangeControl("radius", t("appearance.radius"), pref("radius", 12), 2, 24, " px"))}
      ${row(t("appearance.spacing"), t("appearance.spacingDesc"), rangeControl("spacing", t("appearance.spacing"), pref("spacing", 100), 70, 140, "%"))}
      ${row(t("appearance.density"), t("appearance.densityDesc"), `<select data-preference="density" aria-label="${t("appearance.density")}">${option("comfortable", t("appearance.densityComfortable"), preferences.density || "comfortable")}${option("compact", t("appearance.densityCompact"), preferences.density || "comfortable")}</select>`)}
    </div>
    <div class="appearance-group"><h3>${t("appearance.groupTypography")}</h3>
      ${row(t("appearance.fontFamily"), t("appearance.fontFamilyDesc"), `<select data-appearance="fontFamily" aria-label="${t("appearance.fontFamily")}">${option("inter", "Inter", pref("fontFamily", "inter"))}${option("space-grotesk", "Space Grotesk", pref("fontFamily", "inter"))}${option("system", t("appearance.fontSystem"), pref("fontFamily", "inter"))}${option("monospace", t("appearance.fontMonospace"), pref("fontFamily", "inter"))}</select>`)}
      ${row(t("appearance.fontScale"), t("appearance.fontScaleDesc"), rangeControl("fontScale", t("appearance.fontScale"), pref("fontScale", 100), 85, 120, "%"))}
      ${row(t("appearance.animations"), t("appearance.animationsDesc"), checkbox("appearance.animations", pref("animations", true), t("appearance.animationsAria")))}
      ${row(t("appearance.effects"), t("appearance.effectsDesc"), checkbox("appearance.effects", pref("effects", true), t("appearance.effectsAria")))}
    </div>
    <div class="appearance-group"><h3>${t("appearance.groupPlayer")}</h3>
      ${row(t("appearance.playerStyle"), t("appearance.playerStyleDesc"), `<select data-appearance="playerStyle" aria-label="${t("appearance.playerStyle")}">${option("standard", t("appearance.playerStyleStandard"), pref("playerStyle", "standard"))}${option("compact", t("appearance.playerStyleCompact"), pref("playerStyle", "standard"))}${option("expanded", t("appearance.playerStyleExpanded"), pref("playerStyle", "standard"))}${option("immersive", t("appearance.playerStyleImmersive"), pref("playerStyle", "standard"))}</select>`)}
    </div>
    <div class="settings-actions"><button class="button button-secondary" data-action="reset-appearance">${t("appearance.resetTheme")}</button></div>
  </section>`;
}

function languageRow(preferences) {
  const language = preferences["ui.language"] || "es";
  const options = Object.entries(LANGUAGE_NAMES)
    .map(([value, label]) => option(value, label, language))
    .join("");
  return row(t("account.language"), t("account.languageDesc"),
    `<select data-preference="ui.language" aria-label="${t("account.language")}">${options}</select>`);
}

function accountPanel(preferences, auth = {}) {
  if (auth.authenticated) {
    const user = auth.user || {};
    const localCount = Number(auth.localCount) || 0;
    return `<section class="settings-section"><div class="settings-section-heading"><span class="eyebrow">${t("account.eyebrow")}</span><h2>${t("account.connectedTitle")}</h2><p>${t("account.connectedDesc")}</p></div>
      ${languageRow(preferences)}
      ${row(t("account.user"), t("account.userDesc"), `<span class="setting-status">${escapeHtml(user.username || "")}</span>`)}
      ${row(t("account.email"), t("account.emailDesc"), `<span class="setting-status">${escapeHtml(user.email || "")}</span>`)}
      ${row(t("account.session"), t("account.sessionDesc"), `<button class="button button-secondary" data-action="logout">${t("account.logout")}</button>`)}
      ${localCount
        ? `<div class="settings-notice"><strong>${t("account.localMusicTitle")}</strong><p>${t("account.localMusicText", { count: localCount, thing: localCount === 1 ? t("account.savedSong") : t("account.savedSongs") })}</p><button class="button button-primary" data-action="migrate-local">${t("account.migrateLocal")}</button></div>`
        : `<p class="settings-footnote">${t("account.noLocalPending")}</p>`}
    </section>`;
  }

  return `<section class="settings-section"><div class="settings-section-heading"><span class="eyebrow">${t("account.eyebrow")}</span><h2>${t("account.guestTitle")}</h2><p>${t("account.guestDesc")}</p></div>
    ${languageRow(preferences)}
    <div class="settings-notice"><strong>${t("account.signInOrCreateTitle")}</strong><p>${t("account.signInOrCreateText")}</p></div>
    <div class="settings-notice"><strong>${t("account.signInTitle")}</strong><p>${t("account.signInHint")}</p>
      <form class="toolbar" data-auth-form="login">
        <input type="search" name="login" placeholder="${t("account.usernameOrEmail")}" aria-label="${t("account.usernameOrEmail")}" autocomplete="username" required>
        <input type="password" name="password" placeholder="${t("account.password")}" aria-label="${t("account.password")}" autocomplete="current-password" required>
        <button class="button button-primary" type="submit">${t("account.signIn")}</button>
      </form>
    </div>
    <div class="settings-notice"><strong>${t("account.createTitle")}</strong><p>${t("account.passwordHint")}</p>
      <form class="toolbar" data-auth-form="register">
        <input type="search" name="username" placeholder="${t("account.username")}" aria-label="${t("account.usernameAria")}" autocomplete="username" minlength="3" maxlength="50" required>
        <input type="email" name="email" placeholder="${t("account.email")}" aria-label="${t("account.emailAria")}" autocomplete="email" required>
        <input type="password" name="password" placeholder="${t("account.password")}" aria-label="${t("account.password")}" autocomplete="new-password" minlength="8" required>
        <button class="button button-primary" type="submit">${t("account.createAccount")}</button>
      </form>
    </div>
    ${row(t("account.profile"), t("account.noProfile"), `<span class="setting-status">${t("account.guest")}</span>`)}
  </section>`;
}

function playbackPanel(preferences) {
  return `<section class="settings-section"><div class="settings-section-heading"><span class="eyebrow">${t("playback.eyebrow")}</span><h2>${t("playback.title")}</h2><p>${t("playback.desc")}</p></div>
    ${row(t("playback.autoAdvance"), t("playback.autoAdvanceDesc"), checkbox("playback.autoAdvance", preferences["playback.autoAdvance"] !== false, t("playback.autoAdvanceAria")))}
    ${row(t("playback.shuffleDefault"), t("playback.shuffleDesc"), checkbox("playback.shuffleDefault", Boolean(preferences["playback.shuffleDefault"]), t("playback.shuffleDefault")))}
    ${row(t("playback.queueBehavior"), t("playback.queueDesc"), `<select data-preference="playback.queueBehavior" aria-label="${t("playback.queueAria")}">${option("keep", t("playback.keepQueue"), preferences["playback.queueBehavior"] || "keep")}${option("clear", t("playback.clearQueue"), preferences["playback.queueBehavior"] || "keep")}</select>`)}
    ${row(t("playback.volume"), t("playback.volumeDesc"), rangeControl("playbackVolume", t("playback.volume"), Math.round((preferences["playback.volume"] ?? 0.8) * 100), 0, 100, "%"))}
    ${row(t("playback.quality"), t("playback.qualityDesc"), `<select aria-label="${t("playback.quality")}" disabled><option>${t("playback.qualityOption")}</option></select>`)}
    ${row(t("playback.normalization"), t("playback.normalizationDesc"), `<input type="checkbox" aria-label="${t("playback.normalizationAria")}" disabled>`)}
    <div class="settings-notice"><strong>${t("playback.backgroundTitle")}</strong><p>${t("playback.backgroundText")}</p></div>
  </section>`;
}

function libraryPanel(preferences, libraryInfo, auth = {}) {
  const songWord = libraryInfo.count === 1 ? t("common.song") : t("common.songs");
  return `<section class="settings-section"><div class="settings-section-heading"><span class="eyebrow">${t("nav.yourCollection")}</span><h2>${t("page.library.title")}</h2><p>${t("libSettings.desc")}</p></div>
    ${row(t("libSettings.sort"), t("libSettings.sortDesc"), `<select data-preference="library.sort" aria-label="${t("libSettings.sort")}">${option("added", t("common.sortAdded"), preferences["library.sort"] || "added")}${option("title", t("common.sortTitle"), preferences["library.sort"] || "added")}${option("artist", t("common.sortArtist"), preferences["library.sort"] || "added")}${option("album", t("common.sortAlbum"), preferences["library.sort"] || "added")}</select>`)}
    ${row(t("libSettings.view"), t("libSettings.viewDesc"), `<select data-preference="library.view" aria-label="${t("libSettings.viewAria")}">${option("detailed", t("libSettings.viewDetailed"), preferences["library.view"] || "detailed")}${option("compact", t("appearance.densityCompact"), preferences["library.view"] || "detailed")}</select>`)}
    ${row(t("libSettings.afterImport"), t("libSettings.afterImportDesc"), `<select data-preference="library.afterImport" aria-label="${t("libSettings.afterImport")}">${option("library", t("libSettings.openLibrary"), preferences["library.afterImport"] || "library")}${option("stay", t("libSettings.stayPage"), preferences["library.afterImport"] || "library")}</select>`)}
    ${row(t("libSettings.storage"), `${libraryInfo.count} ${songWord} · ${libraryInfo.size}`, `<button class="button button-secondary" data-action="clear-library">${auth.authenticated ? t("libSettings.clearAccount") : t("libSettings.clearGuest")}</button>`)}
    <p class="settings-footnote">${auth.authenticated ? t("libSettings.footnoteAccount") : t("libSettings.footnoteGuest")}</p>
  </section>`;
}

function notificationsPanel(preferences) {
  return `<section class="settings-section"><div class="settings-section-heading"><span class="eyebrow">${t("notifSettings.eyebrow")}</span><h2>${t("settings.catNotifications")}</h2><p>${t("notifSettings.desc")}</p></div>
    ${row(t("notifSettings.appMessages"), t("notifSettings.appMessagesDesc"), checkbox("notifications.enabled", preferences["notifications.enabled"] !== false, t("notifSettings.appMessagesAria")))}
    ${row(t("notifSettings.system"), t("notifSettings.systemDesc"), `<button class="button button-secondary" disabled>${t("common.unavailable")}</button>`)}
  </section>`;
}

function privacyPanel(preferences) {
  return `<section class="settings-section"><div class="settings-section-heading"><span class="eyebrow">${t("privacySettings.eyebrow")}</span><h2>${t("settings.catPrivacy")}</h2><p>${t("privacySettings.desc")}</p></div>
    ${row(t("privacySettings.saveHistory"), t("privacySettings.saveHistoryDesc"), checkbox("privacy.historyEnabled", preferences["privacy.historyEnabled"] !== false, t("privacySettings.saveHistory")))}
    ${row(t("privacySettings.clearHistory"), t("privacySettings.clearHistoryDesc"), `<button class="button button-secondary" data-action="clear-history">${t("privacySettings.clearHistory")}</button>`)}
    <div class="settings-notice settings-danger"><strong>${t("privacySettings.dangerTitle")}</strong><p>${t("privacySettings.dangerText")}</p><button class="button button-danger" data-action="clear-local-data">${t("privacySettings.dangerButton")}</button></div>
  </section>`;
}

export function SettingsPanel(category, preferences, libraryInfo, auth = {}) {
  const current = CATEGORIES.some(([id]) => id === category) ? category : "appearance";
  const content = {
    account: accountPanel(preferences, auth),
    playback: playbackPanel(preferences),
    appearance: appearancePanel(preferences),
    library: libraryPanel(preferences, libraryInfo, auth),
    notifications: notificationsPanel(preferences),
    privacy: privacyPanel(preferences)
  }[current];
  return `<div class="settings-layout">
    <nav class="settings-nav" aria-label="${t("settings.navAria")}">${CATEGORIES.map(([id, labelKey, icon]) =>
      `<button class="settings-nav-link${id === current ? " is-active" : ""}" data-settings-category="${id}" aria-current="${id === current ? "page" : "false"}"><span aria-hidden="true">${icon}</span>${t(labelKey)}</button>`
    ).join("")}</nav>
    <div class="settings-content">${content}</div>
  </div>`;
}

export { CATEGORIES };
