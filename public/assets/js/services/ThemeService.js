const THEMES = new Set(["dark", "minimal", "glassmorphism", "retro", "cyberpunk", "neon", "monochrome", "custom"]);
const DENSITIES = new Set(["comfortable", "compact"]);
const PLAYER_STYLES = new Set(["standard", "compact", "expanded", "immersive"]);
const FONT_FAMILIES = new Set(["inter", "space-grotesk", "system", "monospace"]);

const CUSTOM_PROPERTIES = {
  accent: ["--user-color-accent", "color"],
  background: ["--user-color-background", "color"],
  surface: ["--user-color-surface", "color"],
  surfaceElevated: ["--user-color-surface-elevated", "color"],
  text: ["--user-color-text", "color"],
  textSecondary: ["--user-color-text-secondary", "color"],
  border: ["--user-color-border", "color"],
  transparency: ["--user-transparency", "percent"],
  blur: ["--user-blur", "pixels"],
  shadow: ["--user-shadow-opacity", "fraction"],
  fontFamily: ["--user-font-family", "font"],
  fontScale: ["--user-font-scale", "fraction"],
  spacing: ["--user-spacing-scale", "fraction"],
  radius: ["--user-radius", "pixels"]
};

const VISUAL_DEFAULTS = [
  "density",
  "appearance.accent",
  "appearance.background",
  "appearance.surface",
  "appearance.surfaceElevated",
  "appearance.text",
  "appearance.textSecondary",
  "appearance.border",
  "appearance.transparency",
  "appearance.blur",
  "appearance.shadow",
  "appearance.fontFamily",
  "appearance.fontScale",
  "appearance.spacing",
  "appearance.radius",
  "appearance.animations",
  "appearance.effects",
  "appearance.playerStyle"
];

const PLAYBACK_DEFAULTS = {
  "playback.autoAdvance": true,
  "playback.shuffleDefault": false,
  "playback.queueBehavior": "keep",
  "playback.volume": 0.8
};

function boundedNumber(value, min, max) {
  const number = Number(value);
  if (!Number.isFinite(number)) throw new Error("El valor de apariencia debe ser numérico.");
  return Math.min(max, Math.max(min, number));
}

export class ThemeService {
  constructor(library) {
    this.library = library;
    this.preferences = {};
  }

  async load() {
    const records = await this.library.getAll("settings");
    this.preferences = Object.fromEntries(records.map(record => [record.key, record.value]));

    if (this.preferences.theme === "glass") this.preferences.theme = "glassmorphism";
    if (!this.preferences["appearance.accent"] && this.preferences.accent) {
      this.preferences["appearance.accent"] = this.preferences.accent;
    }
    if (this.preferences["appearance.animations"] === undefined && this.preferences.motion !== undefined) {
      this.preferences["appearance.animations"] = this.preferences.motion;
    }
    this.apply();
    return this.preferences;
  }

  get(key, fallback) {
    return this.preferences[key] === undefined ? fallback : this.preferences[key];
  }

  async set(key, value) {
    const normalized = this.normalize(key, value);
    await this.library.saveSetting(key, normalized);
    this.preferences[key] = normalized;
    this.apply();
    return normalized;
  }

  async setAppearance(name, value) {
    if (!Object.prototype.hasOwnProperty.call(CUSTOM_PROPERTIES, name)) {
      if (name === "animations" || name === "effects") {
        value = Boolean(value);
      } else if (name === "playerStyle") {
        if (!PLAYER_STYLES.has(value)) throw new Error("Modo de reproductor no válido.");
      } else {
        throw new Error("Opción de apariencia no reconocida.");
      }
    } else {
      value = this.normalizeAppearance(name, value);
    }
    return this.set(`appearance.${name}`, value);
  }

  previewAppearance(name, value) {
    if (!Object.prototype.hasOwnProperty.call(CUSTOM_PROPERTIES, name)) return;
    const normalized = this.normalizeAppearance(name, value);
    this.setCustomProperty(name, normalized);
  }

  async resetAppearance() {
    const keys = new Set([
      ...VISUAL_DEFAULTS,
      ...Object.keys(this.preferences).filter(key => key.startsWith("appearance."))
    ]);
    await Promise.all([...keys].map(key => this.library.remove("settings", key)));
    await this.library.remove("settings", "accent");
    await this.library.remove("settings", "motion");
    for (const key of keys) delete this.preferences[key];
    delete this.preferences.accent;
    delete this.preferences.motion;
    this.apply();
  }

  normalize(key, value) {
    if (key === "theme") {
      if (!THEMES.has(value)) throw new Error("Tema no válido.");
      return value;
    }
    if (key === "density") {
      if (!DENSITIES.has(value)) throw new Error("Densidad no válida.");
      return value;
    }
    if (key.startsWith("appearance.")) {
      const name = key.slice("appearance.".length);
      if (name === "animations" || name === "effects") return Boolean(value);
      if (name === "playerStyle") {
        if (!PLAYER_STYLES.has(value)) throw new Error("Modo de reproductor no válido.");
        return value;
      }
      if (Object.prototype.hasOwnProperty.call(CUSTOM_PROPERTIES, name)) return this.normalizeAppearance(name, value);
    }
    if (key === "playback.autoAdvance" || key === "playback.shuffleDefault") return Boolean(value);
    if (key === "playback.queueBehavior") {
      if (value !== "keep" && value !== "clear") throw new Error("Comportamiento de cola no válido.");
      return value;
    }
    if (key === "playback.volume") return boundedNumber(value, 0, 1);
    if (key === "library.sort") {
      if (!["added", "title", "artist", "album"].includes(value)) throw new Error("Orden de biblioteca no válido.");
      return value;
    }
    if (key === "library.view") {
      if (value !== "detailed" && value !== "compact") throw new Error("Vista de biblioteca no válida.");
      return value;
    }
    if (key === "library.afterImport") {
      if (value !== "library" && value !== "stay") throw new Error("Preferencia de importación no válida.");
      return value;
    }
    if (key === "notifications.enabled" || key === "privacy.historyEnabled") return Boolean(value);
    if (key === "ui.language") {
      if (!["es", "pt-BR", "en"].includes(value)) throw new Error("Idioma no válido.");
      return value;
    }
    throw new Error("Preferencia no reconocida.");
  }

  normalizeAppearance(name, value) {
    if (name === "accent" || name === "background" || name === "surface" || name === "surfaceElevated" ||
        name === "text" || name === "textSecondary" || name === "border") {
      if (!/^#[0-9a-f]{6}$/i.test(String(value))) throw new Error("El color debe estar en formato hexadecimal de seis dígitos.");
      return String(value).toLowerCase();
    }
    if (name === "transparency") return boundedNumber(value, 55, 100);
    if (name === "blur") return boundedNumber(value, 0, 18);
    if (name === "shadow") return boundedNumber(value, 0, 50);
    if (name === "fontScale") return boundedNumber(value, 85, 120);
    if (name === "spacing") return boundedNumber(value, 70, 140);
    if (name === "radius") return boundedNumber(value, 2, 24);
    if (name === "fontFamily") {
      if (!FONT_FAMILIES.has(value)) throw new Error("Familia tipográfica no válida.");
      return value;
    }
    throw new Error("Opción de apariencia no válida.");
  }

  setCustomProperty(name, value) {
    const [property, type] = CUSTOM_PROPERTIES[name];
    let cssValue = String(value);
    if (type === "percent") cssValue = `${value}%`;
    else if (type === "pixels") cssValue = `${value}px`;
    else if (type === "fraction") {
      cssValue = name === "shadow" ? String(value / 100) : String(value / 100);
    } else if (type === "font") {
      cssValue = {
        inter: 'Inter, "Segoe UI", sans-serif',
        "space-grotesk": '"Space Grotesk", Inter, sans-serif',
        system: '"Segoe UI", sans-serif',
        monospace: 'ui-monospace, "Cascadia Code", monospace'
      }[value];
    }
    document.documentElement.style.setProperty(property, cssValue);
    if (name === "accent") {
      document.documentElement.style.setProperty("--playback-accent", cssValue);
    }
  }

  apply() {
    const theme = THEMES.has(this.get("theme")) ? this.get("theme") : "dark";
    const app = document.querySelector("#app");
    document.documentElement.dataset.theme = theme;
    if (app) {
      app.dataset.theme = theme;
      app.dataset.playerStyle = this.get("appearance.playerStyle", "standard");
      app.dataset.effects = this.get("appearance.effects", true) ? "on" : "off";
      app.dataset.animations = this.get("appearance.animations", true) ? "on" : "off";
      app.dataset.density = this.get("density", "comfortable");
      app.dataset.libraryView = this.get("library.view", "detailed");
    }

    for (const name of Object.keys(CUSTOM_PROPERTIES)) {
      const property = CUSTOM_PROPERTIES[name][0];
      const value = this.get(`appearance.${name}`);
      if (value === undefined) document.documentElement.style.removeProperty(property);
      else this.setCustomProperty(name, value);
    }
    if (this.get("appearance.accent") === undefined) {
      document.documentElement.style.removeProperty("--playback-accent");
    }
    document.body.dataset.motion = this.get("appearance.animations", true) ? "on" : "off";
  }
}

export { PLAYBACK_DEFAULTS };
