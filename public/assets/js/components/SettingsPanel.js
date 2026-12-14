import { escapeHtml } from "./TrackCard.js?v=8";

const CATEGORIES = [
  ["account", "Cuenta", "◉"],
  ["playback", "Reproducción", "♫"],
  ["appearance", "Apariencia", "◐"],
  ["library", "Biblioteca", "▤"],
  ["notifications", "Notificaciones", "♧"],
  ["privacy", "Privacidad", "◇"]
];

const THEME_NAMES = {
  dark: "Dark Editorial",
  minimal: "Minimal",
  glassmorphism: "Glassmorphism",
  retro: "Retro",
  cyberpunk: "Cyberpunk",
  neon: "Neon",
  monochrome: "Monocromático",
  custom: "Personalizado"
};

const COLORS = {
  dark: { accent: "#ff7043", background: "#101114", surface: "#181a1f", surfaceElevated: "#252830", text: "#f1f1f2", textSecondary: "#a1a1aa", border: "#30323a" },
  minimal: { accent: "#262a30", background: "#f2f3f5", surface: "#fafafa", surfaceElevated: "#e8e9ec", text: "#202126", textSecondary: "#6d7077", border: "#dfe1e5" },
  glassmorphism: { accent: "#78d6cb", background: "#0b1327", surface: "#1b2a44", surfaceElevated: "#263c5c", text: "#edf5f5", textSecondary: "#a6b5ba", border: "#3c5159" },
  retro: { accent: "#e8ad61", background: "#1b1713", surface: "#28221b", surfaceElevated: "#393027", text: "#f3eadc", textSecondary: "#c5b8a4", border: "#514434" },
  cyberpunk: { accent: "#ff4fd8", background: "#0d1018", surface: "#151a26", surfaceElevated: "#202a39", text: "#f2f2fa", textSecondary: "#aab2c2", border: "#374354" },
  neon: { accent: "#b69aff", background: "#10101a", surface: "#191929", surfaceElevated: "#25253a", text: "#f4f1ff", textSecondary: "#b0abc4", border: "#3d3a56" },
  monochrome: { accent: "#dedede", background: "#111111", surface: "#1a1a1a", surfaceElevated: "#292929", text: "#f0f0f0", textSecondary: "#aaaaaa", border: "#393939" },
  custom: { accent: "#ff7043", background: "#101114", surface: "#181a1f", surfaceElevated: "#252830", text: "#f1f1f2", textSecondary: "#a1a1aa", border: "#30323a" }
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
  const themeOptions = Object.entries(THEME_NAMES).map(([value, label]) => option(value, label, theme)).join("");
  return `<section class="settings-section">
    <div class="settings-section-heading"><span class="eyebrow">IDENTIDAD VISUAL</span><h2>Tu interfaz, a tu manera</h2><p>El tema define la presentación. Tus ajustes personales se superponen sin desactivar su identidad.</p></div>
    ${row("Tema visual", "Cada tema modifica la estructura, los componentes y los efectos.", `<select data-preference="theme" aria-label="Tema visual">${themeOptions}</select>`)}
    <div class="appearance-group"><h3>Colores</h3>
      ${row("Color de acento", "Independiente del tema; destaca acciones e indicadores.", colorControl("accent", "Color de acento", pref("accent", colors.accent)))}
      ${row("Fondo general", "Superficie principal de la aplicación.", colorControl("background", "Color de fondo", pref("background", colors.background)))}
      ${row("Superficie", "Tarjetas, paneles y controles.", colorControl("surface", "Color de superficie", pref("surface", colors.surface)))}
      ${row("Superficie elevada", "Elementos seleccionados y capas superiores.", colorControl("surfaceElevated", "Color de superficie elevada", pref("surfaceElevated", colors.surfaceElevated)))}
      ${row("Texto principal", "Títulos y contenido principal.", colorControl("text", "Color del texto principal", pref("text", colors.text)))}
      ${row("Texto secundario", "Metadatos y descripciones.", colorControl("textSecondary", "Color del texto secundario", pref("textSecondary", colors.textSecondary)))}
      ${row("Bordes", "Separadores y contornos.", colorControl("border", "Color de los bordes", pref("border", colors.border)))}
    </div>
    <div class="appearance-group"><h3>Superficies y forma</h3>
      ${row("Transparencia", "Controla la opacidad de superficies y tarjetas.", rangeControl("transparency", "Transparencia", pref("transparency", theme === "glassmorphism" ? 82 : 100), 55, 100, "%"))}
      ${row("Desenfoque", "Se aplica solo a capas principales, no a toda la página.", rangeControl("blur", "Intensidad del desenfoque", pref("blur", theme === "glassmorphism" ? 8 : 0), 0, 18, " px"))}
      ${row("Sombras", "Intensidad de profundidad en tarjetas y paneles.", rangeControl("shadow", "Intensidad de sombras", pref("shadow", theme === "glassmorphism" ? 18 : 8), 0, 50, "%"))}
      ${row("Radio de borde", "Redondez de tarjetas y controles.", rangeControl("radius", "Radio de borde", pref("radius", 12), 2, 24, " px"))}
      ${row("Espaciado", "Densidad general entre componentes.", rangeControl("spacing", "Escala de espaciado", pref("spacing", 100), 70, 140, "%"))}
      ${row("Densidad", "Ajuste rápido de separación entre canciones.", `<select data-preference="density" aria-label="Densidad">${option("comfortable", "Cómoda", preferences.density || "comfortable")}${option("compact", "Compacta", preferences.density || "comfortable")}</select>`)}
    </div>
    <div class="appearance-group"><h3>Tipografía y movimiento</h3>
      ${row("Tipografía", "Elige la familia usada por la interfaz.", `<select data-appearance="fontFamily" aria-label="Tipografía">${option("inter", "Inter", pref("fontFamily", "inter"))}${option("space-grotesk", "Space Grotesk", pref("fontFamily", "inter"))}${option("system", "Sistema", pref("fontFamily", "inter"))}${option("monospace", "Monoespaciada", pref("fontFamily", "inter"))}</select>`)}
      ${row("Tamaño tipográfico", "Escala los textos de la aplicación.", rangeControl("fontScale", "Tamaño tipográfico", pref("fontScale", 100), 85, 120, "%"))}
      ${row("Animaciones", "Respeta también la preferencia reducir movimiento del sistema.", checkbox("appearance.animations", pref("animations", true), "Activar animaciones"))}
      ${row("Efectos visuales", "Activa gradientes, sombras y estados decorativos.", checkbox("appearance.effects", pref("effects", true), "Activar efectos visuales"))}
    </div>
    <div class="appearance-group"><h3>Reproductor</h3>
      ${row("Presentación del reproductor", "Cambia entre barra compacta, extendida y modo inmersivo.", `<select data-appearance="playerStyle" aria-label="Presentación del reproductor">${option("standard", "Estándar", pref("playerStyle", "standard"))}${option("compact", "Compacta", pref("playerStyle", "standard"))}${option("expanded", "Expandida", pref("playerStyle", "standard"))}${option("immersive", "Inmersiva", pref("playerStyle", "standard"))}</select>`)}
    </div>
    <div class="settings-actions"><button class="button button-secondary" data-action="reset-appearance">Restaurar valores originales del tema</button></div>
  </section>`;
}

function accountPanel(auth = {}) {
  if (auth.authenticated) {
    const user = auth.user || {};
    const localCount = Number(auth.localCount) || 0;
    return `<section class="settings-section"><div class="settings-section-heading"><span class="eyebrow">CUENTA</span><h2>Cuenta conectada</h2><p>Tu biblioteca, playlists, favoritos, historial y preferencias se cargan desde MySQL.</p></div>
      ${row("Usuario", "Nombre visible de tu cuenta.", `<span class="setting-status">${escapeHtml(user.username || "")}</span>`)}
      ${row("Correo", "Dirección asociada a la cuenta.", `<span class="setting-status">${escapeHtml(user.email || "")}</span>`)}
      ${row("Sesión", "Cierra la sesión en este navegador. Tus datos permanecen en la cuenta.", `<button class="button button-secondary" data-action="logout">Cerrar sesión</button>`)}
      ${localCount
        ? `<div class="settings-notice"><strong>Música local disponible</strong><p>Tienes ${localCount} ${localCount === 1 ? "canción guardada" : "canciones guardadas"} en este navegador. Puedes subirlas a tu cuenta; los originales no se borrarán hasta que lo confirmes.</p><button class="button button-primary" data-action="migrate-local">Migrar música local</button></div>`
        : `<p class="settings-footnote">No hay canciones locales pendientes de migrar.</p>`}
    </section>`;
  }

  return `<section class="settings-section"><div class="settings-section-heading"><span class="eyebrow">CUENTA</span><h2>Modo invitado</h2><p>Tu música y preferencias se almacenan localmente en este navegador.</p></div>
    <div class="settings-notice"><strong>Inicia sesión o crea una cuenta</strong><p>Sin cuenta, todo se guarda en IndexedDB y funciona sin MySQL. Con una cuenta, la biblioteca, playlists, favoritos, historial y preferencias se sincronizan con la base de datos.</p></div>
    <div class="settings-notice"><strong>Iniciar sesión</strong><p>Usa tu nombre de usuario o correo.</p>
      <form class="toolbar" data-auth-form="login">
        <input type="search" name="login" placeholder="Usuario o correo" aria-label="Usuario o correo" autocomplete="username" required>
        <input type="password" name="password" placeholder="Contraseña" aria-label="Contraseña" autocomplete="current-password" required>
        <button class="button button-primary" type="submit">Entrar</button>
      </form>
    </div>
    <div class="settings-notice"><strong>Crear cuenta</strong><p>La contraseña debe tener al menos 8 caracteres.</p>
      <form class="toolbar" data-auth-form="register">
        <input type="search" name="username" placeholder="Usuario" aria-label="Nombre de usuario" autocomplete="username" minlength="3" maxlength="50" required>
        <input type="email" name="email" placeholder="Correo" aria-label="Correo electrónico" autocomplete="email" required>
        <input type="password" name="password" placeholder="Contraseña" aria-label="Contraseña" autocomplete="new-password" minlength="8" required>
        <button class="button button-primary" type="submit">Crear cuenta</button>
      </form>
    </div>
    ${row("Perfil", "No hay una cuenta vinculada.", `<span class="setting-status">Invitado</span>`)}
  </section>`;
}

function playbackPanel(preferences) {
  return `<section class="settings-section"><div class="settings-section-heading"><span class="eyebrow">AUDIO</span><h2>Reproducción</h2><p>Controla cómo avanza el reproductor local.</p></div>
    ${row("Continuar con la siguiente canción", "Avanza automáticamente al terminar la canción actual.", checkbox("playback.autoAdvance", preferences["playback.autoAdvance"] !== false, "Reproducción automática"))}
    ${row("Aleatorio predeterminado", "Activa el modo aleatorio al abrir la aplicación.", checkbox("playback.shuffleDefault", Boolean(preferences["playback.shuffleDefault"]), "Aleatorio predeterminado"))}
    ${row("Cola al finalizar", "Elige si conservar o vaciar la cola cuando termina.", `<select data-preference="playback.queueBehavior" aria-label="Comportamiento de cola">${option("keep", "Conservar la cola", preferences["playback.queueBehavior"] || "keep")}${option("clear", "Vaciar la cola", preferences["playback.queueBehavior"] || "keep")}</select>`)}
    ${row("Volumen inicial", "Nivel utilizado al iniciar una nueva sesión.", rangeControl("playbackVolume", "Volumen inicial", Math.round((preferences["playback.volume"] ?? 0.8) * 100), 0, 100, "%"))}
    ${row("Calidad de reproducción", "Los archivos locales se reproducen con su calidad original.", `<select aria-label="Calidad de reproducción" disabled><option>Calidad del archivo</option></select>`)}
    ${row("Normalización de volumen", "El procesamiento de audio no está disponible en esta versión.", `<input type="checkbox" aria-label="Normalización no disponible" disabled>`)}
    <div class="settings-notice"><strong>Reproducción en segundo plano</strong><p>El audio continúa mientras el navegador y el sistema operativo lo permitan; Sakai-Sound no altera ese comportamiento.</p></div>
  </section>`;
}

function libraryPanel(preferences, libraryInfo, auth = {}) {
  return `<section class="settings-section"><div class="settings-section-heading"><span class="eyebrow">TU COLECCIÓN</span><h2>Biblioteca</h2><p>Organización y almacenamiento de tus archivos.</p></div>
    ${row("Orden predeterminado", "Orden usado al abrir la biblioteca.", `<select data-preference="library.sort" aria-label="Orden predeterminado">${option("added", "Añadidas recientemente", preferences["library.sort"] || "added")}${option("title", "Título", preferences["library.sort"] || "added")}${option("artist", "Artista", preferences["library.sort"] || "added")}${option("album", "Álbum", preferences["library.sort"] || "added")}</select>`)}
    ${row("Vista de lista", "La vista detallada conserva waveform y metadatos.", `<select data-preference="library.view" aria-label="Vista de biblioteca">${option("detailed", "Detallada", preferences["library.view"] || "detailed")}${option("compact", "Compacta", preferences["library.view"] || "detailed")}</select>`)}
    ${row("Después de importar", "Elige si abrir la biblioteca o permanecer en la página.", `<select data-preference="library.afterImport" aria-label="Después de importar">${option("library", "Abrir biblioteca", preferences["library.afterImport"] || "library")}${option("stay", "Mantener la página actual", preferences["library.afterImport"] || "library")}</select>`)}
    ${row("Almacenamiento de audio", `${libraryInfo.count} canciones · ${libraryInfo.size}`, `<button class="button button-secondary" data-action="clear-library">${auth.authenticated ? "Vaciar biblioteca de la cuenta" : "Vaciar biblioteca"}</button>`)}
    <p class="settings-footnote">${auth.authenticated ? "Con una cuenta, tus canciones se guardan en MySQL y se reproducen en streaming." : "Los archivos de audio se guardan en IndexedDB de este navegador y no se envían a un servidor."}</p>
  </section>`;
}

function notificationsPanel(preferences) {
  return `<section class="settings-section"><div class="settings-section-heading"><span class="eyebrow">AVISOS</span><h2>Notificaciones</h2><p>Controla los mensajes breves mostrados dentro de Sakai-Sound.</p></div>
    ${row("Mensajes de la aplicación", "Importaciones y acciones muestran avisos cuando está activado.", checkbox("notifications.enabled", preferences["notifications.enabled"] !== false, "Activar mensajes de la aplicación"))}
    ${row("Notificaciones del sistema", "Las notificaciones del sistema no están implementadas.", `<button class="button button-secondary" disabled>No disponible</button>`)}
  </section>`;
}

function privacyPanel(preferences) {
  return `<section class="settings-section"><div class="settings-section-heading"><span class="eyebrow">DATOS LOCALES</span><h2>Privacidad</h2><p>Gestiona los datos de escucha guardados en este dispositivo.</p></div>
    ${row("Guardar historial", "Registra las canciones reproducidas en esta biblioteca.", checkbox("privacy.historyEnabled", preferences["privacy.historyEnabled"] !== false, "Guardar historial"))}
    ${row("Borrar historial", "Elimina las reproducciones registradas, sin borrar canciones.", `<button class="button button-secondary" data-action="clear-history">Borrar historial</button>`)}
    <div class="settings-notice settings-danger"><strong>Eliminar datos locales</strong><p>Borra música importada, playlists, favoritos, historial y ajustes de este navegador. Esta acción no se puede deshacer.</p><button class="button button-danger" data-action="clear-local-data">Eliminar todos mis datos locales</button></div>
  </section>`;
}

export function SettingsPanel(category, preferences, libraryInfo, auth = {}) {
  const current = CATEGORIES.some(([id]) => id === category) ? category : "appearance";
  const content = {
    account: accountPanel(auth),
    playback: playbackPanel(preferences),
    appearance: appearancePanel(preferences),
    library: libraryPanel(preferences, libraryInfo, auth),
    notifications: notificationsPanel(preferences),
    privacy: privacyPanel(preferences)
  }[current];
  return `<div class="settings-layout">
    <nav class="settings-nav" aria-label="Categorías de configuración">${CATEGORIES.map(([id, label, icon]) =>
      `<button class="settings-nav-link${id === current ? " is-active" : ""}" data-settings-category="${id}" aria-current="${id === current ? "page" : "false"}"><span aria-hidden="true">${icon}</span>${label}</button>`
    ).join("")}</nav>
    <div class="settings-content">${content}</div>
  </div>`;
}

export { CATEGORIES };
