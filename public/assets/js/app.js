import { LibraryService } from "./services/LibraryService.js?v=15";
import { PlaybackManager } from "./playback/PlaybackManager.js?v=8";
import { ThemeService } from "./services/ThemeService.js?v=7";
import { TrackCard, escapeHtml, formatTime } from "./components/TrackCard.js?v=8";
import { SettingsPanel } from "./components/SettingsPanel.js?v=8";
import { Router } from "./router.js?v=7";

const library = new LibraryService();
const themeService = new ThemeService(library);
const player = new PlaybackManager();
const router = new Router();
const page = document.querySelector("#page-content");
const fileInput = document.querySelector("#audio-files");
const toast = document.createElement("div");
toast.className = "toast";
toast.setAttribute("role", "status");
toast.setAttribute("aria-live", "polite");
document.body.append(toast);
const youtubeModal = document.createElement("div");
youtubeModal.id = "youtube-player-modal";
youtubeModal.className = "youtube-modal";
youtubeModal.hidden = true;
youtubeModal.innerHTML = `<div class="youtube-modal-backdrop" data-close-youtube></div><section class="youtube-modal-dialog" role="dialog" aria-modal="true" aria-label="Reproductor de YouTube"><header><strong>Reproduciendo desde YouTube</strong><button type="button" class="icon-button" data-close-youtube aria-label="Cerrar reproductor">×</button></header><div id="youtube-player-host"><div id="youtube-player-frame"></div></div><p>La reproducción está sujeta a las restricciones de inserción del video y a las condiciones de YouTube.</p></section>`;
document.body.append(youtubeModal);

let songs = [];
let playlists = [];
let history = [];
let localSongCount = 0;
let searchTerm = "";
let youtubeResults = [];
let youtubeSearchStatus = "idle";
let youtubeSearchError = "";
let youtubeSearchRequest = 0;
let lyricResults = [];
let lyricSearchStatus = "idle";
let lyricSearchError = "";
let selectedLyrics = null;
let lyricSearchRequest = 0;
let youtubeEmbedPlayer = null;
let youtubeApiPromise = null;
// Vídeo cargado actualmente en el iframe (evita recrearlo sin necesidad).
let youtubeLoadedVideoId = null;
// Pistas de YouTube conocidas en esta sesión: permiten resolver la cola, las
// playlists y los favoritos aunque la biblioteca aún no se haya recargado.
const youtubeTracks = new Map();
const youtubeById = new Map();
let selectedPlaylistId = "";
let selectedAlbum = "";
let contextPanelMode = "queue";
let toastTimer;
let settingsCategory = "appearance";

const pageInfo = {
  "/": ["TU MÚSICA, A TU MANERA", "Tu espacio musical", "Tu colección local, lista para acompañarte."],
  "/discover": ["DESCUBRE", "Descubre música", "Explora tu colección y encuentra un sonido para este momento."],
  "/explore": ["BUSCAR", "Explora música", "Busca en tu biblioteca y descubre videos musicales de YouTube."],
  "/library": ["TU COLECCIÓN", "Biblioteca", "Tus archivos de música en este dispositivo."],
  "/favorites": ["TU COLECCIÓN", "Favoritos", "Las canciones que guardaste para volver a ellas."],
  "/playlists": ["TU COLECCIÓN", "Playlists", "Colecciones creadas por ti y guardadas localmente."],
  "/uploads": ["TU COLECCIÓN", "Mis subidas", "Archivos que importaste y guardaste en este dispositivo."],
  "/albums": ["TU COLECCIÓN", "Álbumes", "Álbumes agrupados desde los metadatos de tu biblioteca."],
  "/history": ["TU COLECCIÓN", "Historial", "Vuelve a escuchar lo que has reproducido."],
  "/settings": ["PREFERENCIAS", "Configuración", "Adapta Sakai-Sound a tu forma de escuchar."]
};

function notify(message, { duration = 3300, force = false } = {}) {
  // Los errores se muestran siempre, aunque el usuario haya desactivado los avisos.
  if (!force && themeService.get("notifications.enabled", true) === false) return;
  toast.textContent = message;
  toast.classList.add("is-visible");
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => toast.classList.remove("is-visible"), duration);
}

function sectionHeading(title, route = "") {
  return `<div class="section-heading"><div><span class="eyebrow">SAKAI-SOUND</span><h2>${escapeHtml(title)}</h2></div>${route ? `<a href="#${route}">Ver todo <span aria-hidden="true">↗</span></a>` : ""}</div>`;
}

function emptyState(title, message, action = "") {
  return `<div class="empty-state"><span class="empty-icon" aria-hidden="true">♫</span><strong>${escapeHtml(title)}</strong><p>${escapeHtml(message)}</p>${action}</div>`;
}

function getSong(id) {
  const key = String(id);
  const local = songs.find(song => String(song.id) === key);
  if (local) return local;
  // Videos de YouTube aún no insertados en `songs` (cola de resultados).
  if (key.startsWith("yt:")) {
    const videoId = key.slice(3);
    const known = youtubeTracks.get(videoId);
    if (known) return known;
    // Se reconstruye desde los resultados de búsqueda para que la cola pueda
    // avanzar (siguiente/anterior) aunque el vídeo todavía no se haya guardado.
    const meta = youtubeResults.find(item => youtubeVideoIdFrom(item.id) === videoId);
    if (meta) return buildYouTubeTrack(videoId, { title: meta.title, artist: meta.channel });
  }
  return youtubeById.get(key);
}

function sortedSongs(list = songs) {
  return [...list].sort((a, b) => (b.addedAt || 0) - (a.addedAt || 0));
}

function songList(list, options = {}) {
  if (!list.length) return "";
  return `<div class="track-list">${list.map(song => TrackCard(song, {
    favorite: Boolean(song.favorite),
    currentId: player.currentTrack?.id || "",
    progress: song.id === player.currentTrack?.id && player.duration
      ? player.currentTime / player.duration : 0,
    ...options
  })).join("")}</div>`;
}

function renderHome() {
  const recent = sortedSongs().slice(0, 5);
  const favoriteSongs = songs.filter(song => song.favorite).slice(0, 4);
  return `<section class="hero">
    <div class="hero-copy"><span class="eyebrow">SAKAI-SOUND / TU ESPACIO MUSICAL</span>
      <h2>Tu música.<br>Tu propio ritmo.</h2>
      <p>Importa tus archivos, organízalos y escucha sin salir de tu dispositivo.</p>
      <button class="button button-primary" data-action="import">＋ Importar música</button>
    </div><img class="hero-logo" src="assets/images/sakai-sound-logo.jpg" alt="Logo de Sakai-Sound">
  </section>
  ${recent.length ? `<section class="section">${sectionHeading("Añadido recientemente", "/library")}${songList(recent)}</section>` :
    emptyState("Tu biblioteca empieza aquí", "Importa archivos MP3, WAV, OGG o FLAC compatibles con tu navegador. Se guardarán en este dispositivo.", `<button class="button button-primary" data-action="import">Importar canciones</button>`)}
  ${favoriteSongs.length ? `<section class="section">${sectionHeading("Tus favoritos", "/favorites")}${songList(favoriteSongs)}</section>` : ""}
  ${playlists.length ? `<section class="section">${sectionHeading("Tus playlists", "/playlists")}${renderPlaylistCards(playlists.slice(0, 4))}</section>` : ""}`;
}

function renderPlaylistCards(items) {
  return `<div class="collection-list">${items.map(playlist => {
    const count = playlist.songIds.length;
    return `<article class="collection-card">
      <div class="collection-art" aria-hidden="true">♫</div>
      <div class="collection-copy"><strong>${escapeHtml(playlist.name)}</strong><span>${count} ${count === 1 ? "canción" : "canciones"}</span></div>
      <button class="icon-button" data-action="delete-playlist" data-playlist-id="${escapeHtml(playlist.id)}" aria-label="Eliminar ${escapeHtml(playlist.name)}">×</button>
      <button class="icon-button" data-action="open-playlist" data-playlist-id="${escapeHtml(playlist.id)}" aria-label="Abrir ${escapeHtml(playlist.name)}">›</button>
    </article>`;
  }).join("")}</div>`;
}

function renderLibrary(route) {
  let list = songs;
  if (route === "/favorites") list = songs.filter(song => song.favorite);
  if (route === "/uploads") list = sortedSongs();
  if (route === "/history") list = history.map(item => getSong(item.songId)).filter(Boolean);
  if (route === "/explore" && searchTerm) {
    const query = searchTerm.toLocaleLowerCase();
    list = songs.filter(song => `${song.title} ${song.artist} ${song.album}`.toLocaleLowerCase().includes(query));
  }
  const sortBy = document.querySelector("#library-sort")?.value || themeService.get("library.sort", "added");
  list = [...list];
  if (sortBy === "title") list.sort((a, b) => a.title.localeCompare(b.title));
  else if (sortBy === "artist") list.sort((a, b) => a.artist.localeCompare(b.artist));
  else if (sortBy === "album") list.sort((a, b) => a.album.localeCompare(b.album));
  else list = sortedSongs(list);

  const emptyCopy = route === "/favorites" ? ["Todavía no hay favoritos", "Marca una canción con el corazón para guardarla aquí."] :
    route === "/history" ? ["Aún no has reproducido música", "Cuando escuches una canción, aparecerá en tu historial."] :
    route === "/explore" ? ["No encontramos resultados", "Prueba con otro nombre o importa más música a tu biblioteca."] :
    ["Tu biblioteca está vacía", "Importa tus canciones locales para empezar a escuchar."];

  return `<div class="toolbar">
    ${route === "/library" ? `<input id="library-filter" type="search" placeholder="Filtrar tu biblioteca..." aria-label="Filtrar biblioteca">` : ""}
    ${route === "/library" ? `<label class="visually-hidden" for="library-sort">Ordenar canciones</label><select id="library-sort" aria-label="Ordenar canciones"><option value="added">Añadidas recientemente</option><option value="title">Título</option><option value="artist">Artista</option><option value="album">Álbum</option></select>` : ""}
    ${route === "/explore" ? `<input id="explore-filter" type="search" value="${escapeHtml(searchTerm)}" placeholder="Canción, artista o álbum..." aria-label="Filtrar resultados locales">` : ""}
    ${["/library", "/uploads"].includes(route) ? `<button class="button button-primary" data-action="import">＋ Importar</button>` : ""}
  </div>
  <div id="library-results">${list.length ? songList(list, { showDelete: ["/library", "/uploads"].includes(route) }) : emptyState(...emptyCopy, ["/library", "/uploads"].includes(route) ? `<button class="button button-primary" data-action="import">Importar canciones</button>` : "")}</div>
  ${route === "/explore" ? renderYouTubeResults() : ""}`;
}

function renderYouTubeResults() {
  let body = "";
  if (youtubeSearchStatus === "loading") body = `<p class="search-status">Buscando en YouTube…</p>`;
  else if (youtubeSearchStatus === "error") body = `<p class="search-status search-status-error">${escapeHtml(youtubeSearchError)}</p>`;
  else if (youtubeSearchStatus === "done" && youtubeResults.length) body = `<div class="youtube-grid">${youtubeResults.map(video => `<article class="youtube-card">
    <button class="youtube-thumb" type="button" data-play-youtube="${escapeHtml(video.id)}" aria-label="Reproducir ${escapeHtml(video.title)} en Sakai-Sound">
      <img src="${escapeHtml(video.thumbnail)}" alt="" loading="lazy"><span class="youtube-play" aria-hidden="true">▶</span>
    </button>
    <div class="youtube-card-copy"><strong>${escapeHtml(video.title)}</strong><span>${escapeHtml(video.channel)}</span>
      <div class="youtube-card-actions"><button class="text-button" type="button" data-play-youtube="${escapeHtml(video.id)}">Reproducir aquí</button><a href="${escapeHtml(video.url)}" target="_blank" rel="noopener noreferrer">YouTube ↗</a></div></div>
  </article>`).join("")}</div>`;
  else if (youtubeSearchStatus === "done") body = `<p class="search-status">No encontramos videos para esta búsqueda.</p>`;
  else body = `<p class="search-status">Usa el buscador superior para encontrar canciones y videos en YouTube.</p>`;

  let lyricsBody = "";
  if (lyricSearchStatus === "loading") lyricsBody = `<p class="search-status">Buscando letras en LRCLIB…</p>`;
  else if (lyricSearchStatus === "error") lyricsBody = `<p class="search-status search-status-error">${escapeHtml(lyricSearchError)}</p>`;
  else if (lyricSearchStatus === "done" && lyricResults.length) lyricsBody = `<div class="lyrics-track-list">${lyricResults.map(track => `<article class="lyrics-track"><div><strong>${escapeHtml(track.title)}</strong><span>${escapeHtml(track.artist)}${track.album ? ` · ${escapeHtml(track.album)}` : ""}</span></div><button class="button button-secondary" type="button" data-show-lyrics="${track.id}">Ver letra</button></article>`).join("")}</div>`;
  else if (lyricSearchStatus === "done") lyricsBody = `<p class="search-status">LRCLIB no encontró letras para esta búsqueda.</p>`;
  else lyricsBody = `<p class="search-status">Las letras disponibles aparecerán aquí cuando busques una canción.</p>`;

  const selectedLyricsHtml = selectedLyrics ? `<article class="lyrics-view"><div class="section-heading"><div><span class="eyebrow">LETRA</span><h3>${escapeHtml(selectedLyrics.title)} · ${escapeHtml(selectedLyrics.artist)}</h3></div><button class="icon-button" type="button" data-close-lyrics aria-label="Cerrar letra">×</button></div><pre>${escapeHtml(selectedLyrics.lyrics || "No hay texto de letra disponible.")}</pre><small>${escapeHtml(selectedLyrics.copyright || "Letras proporcionadas por LRCLIB")}</small></article>` : "";

  return `<section class="section youtube-section"><div class="section-heading"><div><span class="eyebrow">DESCUBRIMIENTO EXTERNO</span><h2>Resultados de YouTube</h2></div><span class="youtube-source">YouTube Data API + IFrame Player</span></div>${body}</section>
  <section class="section lyrics-section"><div class="section-heading"><div><span class="eyebrow">LETRAS</span><h2>Encuentra la letra</h2></div><span class="youtube-source">LRCLIB</span></div>${lyricsBody}${selectedLyricsHtml}</section>`;
}

async function searchYouTube(query) {
  const requestId = ++youtubeSearchRequest;
  const lyricsRequestId = ++lyricSearchRequest;
  youtubeSearchStatus = "loading";
  youtubeSearchError = "";
  youtubeResults = [];
  lyricSearchStatus = "loading";
  lyricSearchError = "";
  lyricResults = [];
  selectedLyrics = null;
  renderPage("/explore");
  // Precalienta el reproductor mientras el usuario revisa los resultados.
  ensureYouTubeIframeAPI().catch(() => {});

  const youtubeTask = library.searchYouTube(query, { limit: 15 }).then(result => {
    if (requestId !== youtubeSearchRequest) return;
    youtubeResults = Array.isArray(result.items) ? result.items : [];
    youtubeSearchStatus = "done";
  }).catch(error => {
    if (requestId !== youtubeSearchRequest) return;
    youtubeSearchStatus = "error";
    youtubeSearchError = error.message || "No se pudo buscar en YouTube.";
  });

  const lyricsTask = library.api.searchLyrics(query, { limit: 8 }).then(result => {
    if (lyricsRequestId !== lyricSearchRequest) return;
    lyricResults = Array.isArray(result.items) ? result.items : [];
    lyricSearchStatus = "done";
  }).catch(error => {
    if (lyricsRequestId !== lyricSearchRequest) return;
    lyricSearchStatus = "error";
    lyricSearchError = error.message || "No se pudo buscar en LRCLIB.";
  });

  await Promise.all([youtubeTask, lyricsTask]);
  if (router.route === "/explore" && requestId === youtubeSearchRequest) renderPage("/explore");
}

async function showLrclibLyrics(trackId) {
  selectedLyrics = null;
  renderPage("/explore");
  try {
    const result = await library.api.getLyrics(trackId);
    const track = lyricResults.find(item => Number(item.id) === Number(trackId));
    selectedLyrics = { ...result, title: track?.title || "Canción", artist: track?.artist || "Artista" };
  } catch (error) {
    notify(error.message || "No se pudo cargar la letra.", { force: true });
  }
  if (router.route === "/explore") renderPage("/explore");
}

/** Acceso directo a las letras desde el reproductor: abre la sección de
 *  letras en Explorar y, si hay una canción en reproducción, busca y muestra
 *  su letra LRCLIB de inmediato. */
async function openLyricsShortcut() {
  if (router.route !== "/explore") router.navigate("/explore");

  const current = player.currentTrack;
  if (!current) {
    lyricSearchStatus = "idle";
    lyricResults = [];
    selectedLyrics = null;
    renderPage("/explore");
    scrollToLyrics();
    notify("Reproduce una canción para ver su letra aquí.");
    return;
  }

  lyricSearchStatus = "loading";
  lyricSearchError = "";
  lyricResults = [];
  selectedLyrics = null;
  renderPage("/explore");
  scrollToLyrics();

  const query = [current.title, current.artist].filter(Boolean).join(" ").trim();
  try {
    const result = await library.api.searchLyrics(query, { limit: 8 });
    lyricResults = Array.isArray(result.items) ? result.items : [];
    lyricSearchStatus = "done";
  } catch (error) {
    lyricSearchStatus = "error";
    lyricSearchError = error.message || "No se pudo buscar en LRCLIB.";
  }

  if (lyricResults.length) {
    try {
      const first = lyricResults[0];
      const detail = await library.api.getLyrics(first.id);
      selectedLyrics = { ...detail, title: first.title || current.title, artist: first.artist || current.artist };
    } catch (error) {
      notify(error.message || "No se pudo cargar la letra.", { force: true });
    }
  }

  if (router.route === "/explore") {
    renderPage("/explore");
    scrollToLyrics();
  }
}

function scrollToLyrics() {
  window.requestAnimationFrame(() => {
    document.querySelector(".lyrics-section")?.scrollIntoView({ behavior: "smooth", block: "start" });
  });
}

function ensureYouTubeIframeAPI() {
  if (window.YT?.Player) return Promise.resolve(window.YT);
  if (youtubeApiPromise) return youtubeApiPromise;
  const pending = new Promise((resolve, reject) => {
    const previous = window.onYouTubeIframeAPIReady;
    window.onYouTubeIframeAPIReady = () => {
      if (typeof previous === "function") previous();
      resolve(window.YT);
    };
    // Tras un intento fallido queda un <script> huérfano: se retira para que
    // la siguiente petición vuelva a cargar la API en lugar de quedarse
    // esperando un evento que ya no llegará.
    const stale = document.querySelector('script[data-youtube-iframe-api]');
    if (stale) stale.remove();
    const script = document.createElement("script");
    script.src = "https://www.youtube.com/iframe_api";
    script.async = true;
    script.dataset.youtubeIframeApi = "true";
    script.onerror = () => reject(new Error("No se pudo cargar YouTube IFrame Player API."));
    document.head.append(script);
    window.setTimeout(() => reject(new Error("YouTube Player tardó demasiado en cargar.")), 15000);
  });
  youtubeApiPromise = pending;
  // Si la carga falla se limpia la promesa: el próximo clic reintenta en
  // lugar de reutilizar siempre el mismo error.
  pending.catch(() => {
    if (youtubeApiPromise === pending) youtubeApiPromise = null;
  });
  return pending;
}

/** Determina el identificador de un vídeo de YouTube desde una URL o un id. */
function youtubeVideoIdFrom(value) {
  const text = String(value || "").trim();
  if (!text) return null;
  if (/^[A-Za-z0-9_-]{5,64}$/.test(text)) return text;
  const match = text.match(/(?:youtube\.com\/watch\?(?:.*&)?v=|youtube\.com\/embed\/|youtu\.be\/)([A-Za-z0-9_-]{5,64})/i);
  return match ? match[1] : null;
}

/**
 * Construye la pista local que representa a un vídeo de YouTube. Mientras el
 * usuario no lo guarde en su biblioteca el id es `yt:<videoId>`; al guardarlo
 * se sustituye por el id definitivo (`registerYouTubeTrack`).
 */
function buildYouTubeTrack(videoId, meta = {}) {
  return {
    id: `yt:${videoId}`,
    youtubeId: videoId,
    title: String(meta.title || "Video de YouTube").trim() || "Video de YouTube",
    artist: String(meta.artist || "YouTube").trim() || "YouTube",
    album: meta.album || "Sin álbum",
    duration: Math.max(0, Math.round(Number(meta.duration) || 0)),
    genre: null,
    format: "youtube",
    type: null,
    origin: "youtube",
    favorite: Boolean(meta.favorite),
    addedAt: Date.now(),
    updatedAt: Date.now(),
    remote: Boolean(meta.remote),
    streamUrl: null,
    size: 0,
    checksum: null
  };
}

/**
 * Registra una pista de YouTube guardada: la mantiene disponible para la cola,
 * las playlists y los favoritos aunque la biblioteca aún no se recargue.
 */
function registerYouTubeTrack(track) {
  if (!track?.youtubeId) return track;

  // La pista puede cambiar de id (`yt:...` → id real de la base): se reescriben
  // la cola y la pista actual para no interrumpir la reproducción.
  const staleIds = [`yt:${track.youtubeId}`];
  const known = youtubeTracks.get(track.youtubeId);
  if (known && known.id !== track.id) staleIds.push(known.id);

  for (const staleId of staleIds) {
    if (staleId === track.id) continue;
    const index = player.queue.indexOf(staleId);
    if (index >= 0) player.queue[index] = track.id;
    if (player.currentTrack?.id === staleId) player.currentTrack = track;
  }
  player.emit("queue");

  youtubeTracks.set(track.youtubeId, track);
  youtubeById.set(track.id, track);

  const existing = songs.findIndex(song => song.id === track.id);
  if (existing >= 0) songs[existing] = track;
  else songs.push(track);

  // Los resultados de búsqueda que aún usaban el id temporal se reasignan.
  youtubeResults = youtubeResults.map(item => (youtubeVideoIdFrom(item.id) === track.youtubeId ? { ...item, savedId: track.id } : item));

  return track;
}

/**
 * Guarda el vídeo en la biblioteca (base de datos con sesión, almacenamiento
 * local sin sesión) y devuelve la pista con su id definitivo.
 * @param {{youtubeId: string, title?: string, artist?: string, duration?: number}} meta
 */
async function ensureYouTubeTrack(meta) {
  const videoId = youtubeVideoIdFrom(meta?.youtubeId);
  if (!videoId) throw new Error("No se pudo identificar el vídeo de YouTube.");

  const known = youtubeTracks.get(videoId);
  const saved = known && known.id !== `yt:${videoId}` ? known : null;
  // Ya está guardado y conocemos su duración: no hace falta volver a pedirlo.
  if (saved && Number(saved.duration) > 0) return saved;

  const track = await library.saveYouTubeTrack({ ...meta, youtubeId: videoId });
  return registerYouTubeTrack(track);
}

let youtubeAdapter = null;
let youtubeStateHandler = null;

/**
 * Expone la API de YouTube con la misma forma que el `<audio>` de la barra:
 * `paused`, `currentTime`, `duration`, `state`, `play`, `pause`, `seekTo` y
 * `setVolume`. La API no emite eventos de tiempo, así que la barra hace polling.
 */
function createYouTubeAdapter(instance, videoId = null) {
  if (youtubeAdapter?.instance === instance && youtubeAdapter.videoId === videoId) return youtubeAdapter;

  let intent = "play"; // última acción pedida por el usuario

  const adapter = {
    instance,
    videoId,
    get paused() {
      const state = instance.getPlayerState?.();
      if (state === YT.PlayerState.PLAYING) return false;
      if (state === YT.PlayerState.PAUSED) return true;
      // BUFFERING/CUED/UNSTARTED: se asume la última acción del usuario.
      return intent === "pause";
    },
    get currentTime() {
      const value = instance.getCurrentTime?.();
      return Number.isFinite(value) ? value : 0;
    },
    get duration() {
      const value = instance.getDuration?.();
      return Number.isFinite(value) && value > 0 ? value : 0;
    },
    get state() {
      const value = instance.getPlayerState?.();
      return Number.isFinite(value) ? value : -1;
    },
    play() {
      intent = "play";
      instance.playVideo?.();
    },
    pause() {
      intent = "pause";
      instance.pauseVideo?.();
    },
    seekTo(seconds) {
      instance.seekTo?.(Math.max(0, Number(seconds) || 0), true);
    },
    /** La API de YouTube usa 0-100; la barra usa 0-1. */
    setVolume(value) {
      instance.setVolume?.(Math.round(Math.max(0, Math.min(1, Number(value) || 0)) * 100));
    },
    /** Ajusta la intención cuando YouTube cambia de estado por su cuenta. */
    syncState(state) {
      if (state === YT.PlayerState.PLAYING) intent = "play";
      else if (state === YT.PlayerState.PAUSED) intent = "pause";
    }
  };

  // Se retira el oyente anterior para no acumularlos al reutilizar el iframe.
  if (youtubeStateHandler && typeof instance.removeEventListener === "function") {
    try { instance.removeEventListener("onStateChange", youtubeStateHandler); } catch { /* sin oyentes previos */ }
  }
  youtubeStateHandler = event => adapter.syncState(event.data);
  if (typeof instance.addEventListener === "function") instance.addEventListener("onStateChange", youtubeStateHandler);
  instance.onStateChange = youtubeStateHandler;

  youtubeAdapter = adapter;
  return adapter;
}

function showYouTubePanel(show = true) {
  const modal = document.querySelector("#youtube-player-modal");
  if (modal) modal.hidden = !show;
}

/**
 * Carga el reproductor de YouTube para el vídeo indicado (o lo reutiliza si ya
 * está cargado) y devuelve el adaptador que usa la barra de reproducción.
 * @param {{youtubeId: string}} track
 */
async function prepareYouTubeEmbed(track) {
  const videoId = youtubeVideoIdFrom(track?.youtubeId || track?.id);
  if (!videoId) throw new Error("No se pudo identificar el vídeo de YouTube.");

  await ensureYouTubeIframeAPI();
  showYouTubePanel(true);

  if (youtubeEmbedPlayer && youtubeLoadedVideoId === videoId) {
    if (typeof youtubeEmbedPlayer.playVideo === "function") youtubeEmbedPlayer.playVideo();
    return createYouTubeAdapter(youtubeEmbedPlayer, videoId);
  }

  if (youtubeEmbedPlayer && typeof youtubeEmbedPlayer.loadVideoById === "function") {
    youtubeEmbedPlayer.loadVideoById(videoId);
    youtubeLoadedVideoId = videoId;
    // YouTube no notifica cuándo terminó de cargar el nuevo vídeo: se espera
    // un estado de reproducción (con tope) para conocer su duración real.
    await new Promise(resolve => {
      let settled = false;
      const finish = () => {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        try { youtubeEmbedPlayer?.removeEventListener?.("onStateChange", handler); } catch { /* sin oyente */ }
        resolve();
      };
      const timer = setTimeout(finish, 6000);
      const handler = event => {
        if ([YT.PlayerState.PLAYING, YT.PlayerState.PAUSED, YT.PlayerState.BUFFERING].includes(event.data)) finish();
      };
      youtubeEmbedPlayer?.addEventListener?.("onStateChange", handler);
    });
    return createYouTubeAdapter(youtubeEmbedPlayer, videoId);
  }

  const host = document.querySelector("#youtube-player-host");
  host.innerHTML = '<div id="youtube-player-frame"></div>';
  youtubeEmbedPlayer = await new Promise((resolve, reject) => {
    const instance = new YT.Player("youtube-player-frame", {
      width: "100%",
      height: "100%",
      videoId,
      playerVars: { autoplay: 1, playsinline: 1, rel: 0, origin: window.location.origin },
      events: {
        onReady: () => resolve(instance),
        onError: () => reject(new Error("Este video no permite reproducción integrada o ya no está disponible."))
      }
    });
  });
  youtubeLoadedVideoId = videoId;
  return createYouTubeAdapter(youtubeEmbedPlayer, videoId);
}

/**
 * Reproduce un vídeo de YouTube desde el reproductor de la barra y lo guarda en
 * la biblioteca para poder usarlo en playlists, favoritos e historial.
 * @param {Record<string, any>} track
 * @param {Record<string, any>[]} [sourceTracks]
 */
async function playYouTubeTrack(track, sourceTracks = [track]) {
  const videoId = youtubeVideoIdFrom(track?.youtubeId || track?.id);
  if (!videoId) throw new Error("No se pudo identificar el vídeo de YouTube.");

  const adapter = await prepareYouTubeEmbed({ ...track, youtubeId: videoId });
  player.setExternal(adapter);

  // Se guarda antes de reproducir: si falla (p. ej. sin sesión), el vídeo
  // igualmente suena y se reintentará al añadirlo a una playlist.
  let saved = track;
  try {
    saved = await ensureYouTubeTrack({
      youtubeId: videoId,
      title: track.title,
      artist: track.artist,
      // La duración ya conocida (BD o reproductor) se persiste en el mismo
      // guardado: evita una segunda llamada cuando el IFrame aún no la dio.
      duration: track.duration || adapter.duration
    });
  } catch (error) {
    notify(error?.message || "No se pudo guardar el vídeo en tu biblioteca.", { force: true });
    // Se registra como pista local para que la cola siga pudiendo resolverla.
    saved = registerYouTubeTrack(buildYouTubeTrack(videoId, {
      title: track.title,
      artist: track.artist,
      duration: track.duration,
      favorite: track.favorite
    }));
  }

  const playlist = sourceTracks.map(item => (item.id === track.id ? saved : item));
  await player.playExternal(saved, playlist);
}

/** Punto de entrada de los resultados de YouTube (`data-play-youtube`). */
async function playYouTubeVideo(videoId) {
  const id = youtubeVideoIdFrom(videoId);
  if (!id) { notify("URL de YouTube inválida.", { force: true }); return; }

  const meta = youtubeResults.find(item => youtubeVideoIdFrom(item.id) === id);
  const known = youtubeTracks.get(id) || getSong(`yt:${id}`);
  const track = known?.youtubeId === id
    ? known
    : buildYouTubeTrack(id, { title: meta?.title, artist: meta?.channel });

  // La cola recoge el resto de resultados: "siguiente/anterior" navega por los
  // vídeos encontrados en lugar de quedar en uno solo.
  const queue = youtubeResults.length
    ? youtubeResults.map(item => {
      const itemVideoId = youtubeVideoIdFrom(item.id);
      const itemTrack = youtubeTracks.get(itemVideoId) || getSong(`yt:${itemVideoId}`);
      return itemTrack?.youtubeId === itemVideoId
        ? itemTrack
        : buildYouTubeTrack(itemVideoId, { title: item.title, artist: item.channel });
    })
    : [track];

  const listened = listenedSecondsFor(track);
  await playYouTubeTrack(track, queue);
  // Igual que en `playTracks`: la reproducción también cuenta en el historial.
  await startHistorySafe(player.currentTrack || track, listened);
  renderPage();
  renderQueue();
}

/**
 * Cierra el panel visual de YouTube. La reproducción se detiene porque el
 * iframe es la fuente de audio; la pista actual sigue en la barra y se vuelve
 * a montar al pulsar reproducir.
 */
function closeYouTubePlayer() {
  const modal = document.querySelector("#youtube-player-modal");
  if (modal) modal.hidden = true;
  if (youtubeEmbedPlayer?.destroy) {
    try { youtubeEmbedPlayer.destroy(); } catch { /* el iframe ya se fue */ }
  }
  youtubeEmbedPlayer = null;
  youtubeLoadedVideoId = null;
  youtubeAdapter = null;
  youtubeStateHandler = null;
  player.setExternal(null);
  const host = document.querySelector("#youtube-player-host");
  if (host) host.innerHTML = '<div id="youtube-player-frame"></div>';
}

function renderPlaylists() {
  if (selectedPlaylistId) {
    const playlist = playlists.find(item => item.id === selectedPlaylistId);
    if (!playlist) selectedPlaylistId = "";
    else {
      const tracks = playlist.songIds.map(getSong).filter(Boolean);
      return `<div class="playlist-row"><div><span class="eyebrow">PLAYLIST</span><h2>${escapeHtml(playlist.name)}</h2></div>
        <div class="track-actions"><button class="button button-secondary" data-action="rename-playlist" data-playlist-id="${escapeHtml(playlist.id)}">Renombrar</button>
        <button class="button button-secondary" data-action="open-playlist-songs" data-playlist-id="${escapeHtml(playlist.id)}">＋ Agregar a playlist</button>
        <button class="button button-secondary" data-action="delete-playlist" data-playlist-id="${escapeHtml(playlist.id)}">Eliminar</button>
        <button class="button button-primary" data-action="play-playlist" data-playlist-id="${escapeHtml(playlist.id)}">▶ Reproducir</button></div></div>
        ${tracks.length ? `<div class="track-list">${tracks.map(track => TrackCard(track, { favorite: Boolean(track.favorite), currentId: player.currentTrack?.id || "", playlistId: playlist.id })).join("")}</div>` :
          emptyState("Playlist vacía", "Añade canciones desde la biblioteca o crea una nueva playlist.")}`;
    }
  }
  return `<div class="toolbar"><button class="button button-primary" data-action="create-playlist">＋ Crear playlist</button></div>
    ${playlists.length ? renderPlaylistCards(playlists) : emptyState("Crea tu primera playlist", "Agrupa canciones para cada momento y vuelve a ellas cuando quieras.", `<button class="button button-primary" data-action="create-playlist">＋ Crear playlist</button>`)}`;
}

function renderAlbums() {
  const albums = new Map();
  for (const song of songs) {
    const name = song.album || "Sin álbum";
    if (!albums.has(name)) albums.set(name, []);
    albums.get(name).push(song);
  }
  if (selectedAlbum && albums.has(selectedAlbum)) {
    const tracks = albums.get(selectedAlbum);
    return `<div class="playlist-row"><div><span class="eyebrow">ÁLBUM · ${tracks.length} CANCIONES</span><h2>${escapeHtml(selectedAlbum)}</h2></div>
      <button class="button button-primary" data-action="play-album" data-album="${escapeHtml(selectedAlbum)}">▶ Reproducir álbum</button></div>${songList(tracks)}`;
  }
  if (!albums.size) return emptyState("Aún no hay álbumes", "Los álbumes aparecen al importar canciones con ese dato en su nombre de archivo.");
  return `<div class="collection-list">${[...albums.entries()].map(([name, tracks]) => `<article class="collection-card">
    <div class="collection-art" aria-hidden="true">▣</div><div class="collection-copy"><strong>${escapeHtml(name)}</strong><span>${tracks.length} ${tracks.length === 1 ? "canción" : "canciones"}</span></div>
    <button class="icon-button" data-action="open-album" data-album="${escapeHtml(name)}" aria-label="Abrir ${escapeHtml(name)}">›</button>
  </article>`).join("")}</div>`;
}

function renderSettings() {
  const size = songs.reduce((total, song) => total + (Number(song.size) || 0), 0);
  const sizeLabel = size > 1024 * 1024 ? `${(size / 1024 / 1024).toFixed(1)} MB` : size ? `${Math.round(size / 1024)} KB` : "0 B";
  const auth = {
    authenticated: library.isAccount(),
    user: library.getUser(),
    localCount: localSongCount
  };
  return SettingsPanel(settingsCategory, themeService.preferences, { count: songs.length, size: sizeLabel }, auth);
}

function renderPage(route = router.route) {
  const [kicker, title, description] = pageInfo[route] || pageInfo["/"];
  document.title = `${title} · Sakai-Sound`;
  document.querySelectorAll("[data-route]").forEach(link => link.classList.toggle("is-active", link.dataset.route === route));
  let content = "";
  if (route === "/") content = renderHome();
  else if (["/library", "/favorites", "/history", "/explore", "/uploads"].includes(route)) content = renderLibrary(route);
  else if (route === "/playlists") content = renderPlaylists();
  else if (route === "/albums") content = renderAlbums();
  else if (route === "/settings") content = renderSettings();
  else if (route === "/discover") {
    content = songs.length ? `<section class="hero"><div class="hero-copy"><span class="eyebrow">DESCUBRE DESDE TU BIBLIOTECA</span><h2>Una nueva escucha está cerca.</h2><p>Empieza por tus canciones añadidas recientemente.</p><a class="button button-primary" href="#/library">Explorar biblioteca</a></div></section>${songList(sortedSongs().slice(0, 6))}` :
      emptyState("Tu música, por descubrir", "Importa tus canciones para empezar a explorar tu colección.", `<button class="button button-primary" data-action="import">Importar música</button>`);
  }
  page.innerHTML = `<div class="page-kicker">${kicker}</div><h1 class="page-title">${title}</h1><p class="page-description">${description}</p>${content}`;
  if (route === "/settings") applyCurrentPlaybackPreferences();
  const exploreInput = document.querySelector("#explore-filter");
  if (exploreInput) exploreInput.focus({ preventScroll: true });
}

function applyCurrentPlaybackPreferences() {
  player.autoAdvance = themeService.get("playback.autoAdvance", true);
  player.shuffle = themeService.get("playback.shuffleDefault", false);
  player.queueBehavior = themeService.get("playback.queueBehavior", "keep");
  player.setVolume(themeService.get("playback.volume", 0.8));
  const shuffleButton = document.querySelector('[data-action="shuffle"]');
  if (shuffleButton) shuffleButton.classList.toggle("is-on", player.shuffle);
  const volumeInput = document.querySelector("#volume");
  if (volumeInput) volumeInput.value = String(themeService.get("playback.volume", 0.8));
}

async function refreshData() {
  const names = ["biblioteca", "playlists", "historial"];
  const results = await Promise.allSettled([
    library.getSongs(), library.getPlaylists(), library.getHistory()
  ]);
  const warnings = [];

  const targets = [
    value => { songs = value; },
    value => { playlists = value; },
    value => { history = value; }
  ];

  results.forEach((result, index) => {
    if (result.status === "fulfilled") {
      targets[index](Array.isArray(result.value) ? result.value : []);
      return;
    }

    // Una sección caída no debe invalidar el resto de la sesión ni bloquear
    // el inicio de sesión. El error detallado queda disponible en consola.
    targets[index]([]);
    warnings.push(names[index]);
    console.warn(`[Sakai-Sound] No se pudo sincronizar ${names[index]}.`, result.reason);
  });

  try {
    localSongCount = (await library.getLocalSongs()).length;
  } catch (error) {
    localSongCount = 0;
    warnings.push("almacenamiento local");
    console.warn("[Sakai-Sound] No se pudo consultar el almacenamiento local.", error);
  }

  updateShell();
  return warnings;
}

function updateShell() {
  const avatar = document.querySelector(".avatar");
  const note = document.querySelector(".storage-note");
  const user = library.getUser();

  if (avatar) {
    const label = library.isAccount() && user ? String(user.username || "U").slice(0, 1).toUpperCase() : "G";
    avatar.textContent = label;
    avatar.title = library.isAccount() && user ? `Sesión: ${user.username}` : "Modo invitado";
    avatar.setAttribute("aria-label", avatar.title);
  }

  if (note) {
    note.innerHTML = `<span class="status-dot"></span> ${library.isAccount() ? "Sincronizado con tu cuenta" : "Guardado en este dispositivo"}`;
  }
}

function getTrackFromCard(target) {
  const card = target.closest("[data-track-id]");
  return card ? getSong(card.dataset.trackId) : null;
}

function parseFilename(fileName) {
  const base = fileName.replace(/\.[^.]+$/, "");
  const parts = base.split(/\s+-\s+/, 2);
  return parts.length === 2 ? { artist: parts[0].trim(), title: parts[1].trim() } : { artist: "Artista desconocido", title: base };
}

function readDuration(file) {
  return new Promise(resolve => {
    const audio = new Audio();
    const url = URL.createObjectURL(file);
    const timeout = setTimeout(() => done(0), 5000);
    const done = duration => {
      clearTimeout(timeout);
      audio.removeAttribute("src");
      URL.revokeObjectURL(url);
      resolve(Number.isFinite(duration) ? duration : 0);
    };
    audio.addEventListener("loadedmetadata", () => done(audio.duration), { once: true });
    audio.addEventListener("error", () => done(0), { once: true });
    audio.src = url;
  });
}

function makeId() {
  return window.crypto?.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

async function importFiles(files) {
  const selected = [...files].filter(file => file.type.startsWith("audio/") || /\.(mp4|wav|ogg|flac|m4a|aac)$/i.test(file.name));
  if (!selected.length) {
    notify("Selecciona al menos un archivo de audio compatible.");
    return;
  }
  let imported = 0;
  const errors = [];

  for (const file of selected) {
    try {
      const details = parseFilename(file.name);
      const duration = await readDuration(file);
      await library.saveSong({
        id: makeId(), title: details.title, artist: details.artist, album: "Sin álbum",
        duration, size: file.size, type: file.type, audio: file, fileName: file.name,
        favorite: false, addedAt: Date.now()
      });
      imported += 1;
    } catch (error) {
      errors.push(`${file.name}: ${error instanceof Error ? error.message : "error desconocido"}`);
    }
  }

  await refreshData();
  renderPage();

  const place = library.isAccount() ? "en tu cuenta" : "en este dispositivo";
  const verb = library.isAccount() ? "subidas" : "importadas";
  let message = imported === 0
    ? "No se pudo importar ningún archivo."
    : imported === 1
      ? `1 canción ${library.isAccount() ? "subida y guardada" : "importada y guardada"} ${place}.`
      : `${imported} canciones ${verb} y guardadas ${place}.`;

  if (errors.length) {
    message += ` ${errors.length === 1 ? "1 archivo falló" : `${errors.length} archivos fallaron`}. Primer error: ${errors[0]}`;
    console.error("Errores de importación:", errors);
  }

  notify(message, { duration: errors.length ? 6500 : 3300 });
  if (themeService.get("library.afterImport", "library") === "library") router.navigate("/library");
}

async function toggleFavorite(track) {
  if (!track) return;
  const target = await resolveLibraryTrack(track);
  await library.saveSong({ ...target, favorite: !target.favorite });
  await refreshData();
  renderPage();
}

async function editTrack(track) {
  const title = window.prompt("Título de la canción:", track.title);
  if (title === null) return;
  const artist = window.prompt("Artista:", track.artist);
  if (artist === null) return;
  const album = window.prompt("Álbum:", track.album);
  if (album === null) return;
  await library.saveSong({ ...track, title: title.trim() || "Sin título", artist: artist.trim() || "Artista desconocido", album: album.trim() || "Sin álbum" });
  await refreshData();
  renderPage();
  notify("Información de la canción actualizada.");
}

async function deleteTrack(track) {
  // Una pista `yt:` aún no está en la base de datos: no hay nada que borrar.
  if (library.isAccount() && String(track.id).startsWith("yt:")) {
    notify("Este video aún no está guardado en tu cuenta.");
    return;
  }
  const where = library.isAccount() ? "de tu cuenta" : "de la biblioteca local";
  if (!window.confirm(`¿Eliminar "${track.title}" ${where}?`)) return;
  await library.deleteSong(track.id);

  // En MySQL las relaciones de playlist se eliminan en cascada.
  if (!library.isAccount()) {
    for (const playlist of playlists) {
      if (playlist.songIds.includes(track.id)) {
        await library.savePlaylist({ ...playlist, songIds: playlist.songIds.filter(id => id !== track.id) });
      }
    }
  }

  await refreshData();
  renderPage();
  notify("Canción eliminada de la biblioteca.");
}

async function createPlaylist(track = null) {
  const name = window.prompt("Nombre de la nueva playlist:");
  if (name === null || !name.trim()) return;
  const target = track ? await resolveLibraryTrack(track) : null;
  const playlist = { id: makeId(), name: name.trim(), songIds: target ? [String(target.id)] : [], createdAt: Date.now() };
  const saved = await library.savePlaylist(playlist);
  await refreshData();
  selectedPlaylistId = saved.id;
  router.navigate("/playlists");
  if (track) document.querySelector("#context-panel").classList.remove("is-open");
  notify(track ? "Playlist creada y canción añadida." : "Playlist creada.");
}

async function renamePlaylist(playlist) {
  const name = window.prompt("Nuevo nombre:", playlist.name);
  if (name === null || !name.trim()) return;
  await library.savePlaylist({ ...playlist, name: name.trim() });
  await refreshData();
  renderPage("/playlists");
  notify("Playlist renombrada.");
}

function setContextPanel(mode, eyebrow, title, content) {
  const panel = document.querySelector("#context-panel");
  contextPanelMode = mode;
  document.querySelector("#context-panel-eyebrow").textContent = eyebrow;
  document.querySelector("#context-panel-title").textContent = title;
  document.querySelector("#context-content").innerHTML = content;
  panel.setAttribute("aria-label", title);
  panel.classList.add("is-open");
}

function openPlaylistChooser(track) {
  const content = playlists.length
    ? playlists.map(playlist => {
      const alreadyAdded = (playlist.songIds || []).some(id => String(id) === String(track.id));
      const count = (playlist.songIds || []).length;
      return `<div class="queue-item">
        <div class="cover" aria-hidden="true">♫</div>
        <div><strong>${escapeHtml(playlist.name)}</strong><span>${count} ${count === 1 ? "canción" : "canciones"}</span></div>
        <button class="icon-button ${alreadyAdded ? "is-on" : ""}" data-action="add-track-to-playlist" data-picker="playlists"
          data-playlist-id="${escapeHtml(playlist.id)}" data-track-id="${escapeHtml(track.id)}"
          aria-label="${alreadyAdded ? "La canción ya está en " : "Agregar a "}${escapeHtml(playlist.name)}" ${alreadyAdded ? "disabled" : ""}>
          ${alreadyAdded ? "✓" : "＋"}
        </button>
      </div>`;
    }).join("")
    : emptyState("Todavía no tienes playlists", "Crea una playlist para guardar esta canción.",
      `<button class="button button-primary" data-action="create-playlist-with-track" data-track-id="${escapeHtml(track.id)}">＋ Crear playlist</button>`);

  setContextPanel("playlist-chooser", "PLAYLISTS", "Agregar a playlist", content);
}

function openPlaylistSongPicker(playlist) {
  const existingIds = new Set((playlist.songIds || []).map(String));
  const availableSongs = songs.filter(track => !existingIds.has(String(track.id)));
  let content = "";

  if (!songs.length) {
    content = emptyState("Tu biblioteca está vacía", "Las canciones de tu biblioteca aparecerán aquí para agregarlas a esta playlist.");
  } else if (!availableSongs.length) {
    content = emptyState("No hay más canciones", "Todas las canciones de tu biblioteca ya están en esta playlist.");
  } else {
    content = availableSongs.map(track => `<div class="queue-item" data-track-id="${escapeHtml(track.id)}">
      <div class="cover" aria-hidden="true">${escapeHtml((track.title || "♫").slice(0, 1).toUpperCase())}</div>
      <div><strong>${escapeHtml(track.title || "Sin título")}</strong><span>${escapeHtml(track.artist || "Artista desconocido")}</span></div>
      <button class="icon-button" data-action="add-track-to-playlist" data-picker="songs"
        data-playlist-id="${escapeHtml(playlist.id)}" data-track-id="${escapeHtml(track.id)}"
        aria-label="Agregar ${escapeHtml(track.title || "canción")} a ${escapeHtml(playlist.name)}">＋</button>
    </div>`).join("");
  }

  setContextPanel("playlist-songs", "PLAYLIST", "Agregar canciones", content);
}

async function addTrackFromPicker(track, playlistId, picker) {
  const playlist = playlists.find(item => String(item.id) === String(playlistId));
  if (!playlist || !track) {
    notify("No se encontró la canción o la playlist.");
    return;
  }
  // Un vídeo de YouTube necesita su id definitivo antes de entrar a una playlist.
  const target = await resolveLibraryTrack(track);
  if ((playlist.songIds || []).some(id => String(id) === String(target.id))) {
    notify("La canción ya está en esa playlist.");
    return;
  }

  await library.addTrackToPlaylist(playlist, target.id);
  await refreshData();
  renderPage();

  const updatedPlaylist = playlists.find(item => String(item.id) === String(playlistId));
  if (picker === "songs" && updatedPlaylist) openPlaylistSongPicker(updatedPlaylist);
  else openPlaylistChooser(getSong(target.id) || target);
  notify("Canción añadida a la playlist.");
}

function listenedSecondsFor(nextTrack) {
  if (!player.currentTrack || !nextTrack || player.currentTrack.id === nextTrack.id) return 0;
  const seconds = Number(player.currentTime);
  return Number.isFinite(seconds) && seconds > 0 ? seconds : 0;
}

async function startHistory(track, listened = 0) {
  if (!themeService.get("privacy.historyEnabled", true)) return;

  // Cierra el evento anterior con los segundos realmente escuchados.
  await library.finishHistory(listened);
  await library.saveHistory(track.id, 0);
  history = await library.getHistory();
}

async function playTracks(track, list) {
  if (track?.youtubeId) {
    // El vídeo se guarda en la biblioteca y pasa a controlar la barra.
    const listened = listenedSecondsFor(track);
    await playYouTubeTrack(track, list);
    await startHistorySafe(player.currentTrack || track, listened);
    renderPage();
    renderQueue();
    return;
  }
  // Una pista local cierra el panel de YouTube si estaba abierto.
  if (youtubeEmbedPlayer) closeYouTubePlayer();
  if (!track?.audio && !track?.streamUrl) throw new Error("No se encontró el archivo de audio de esta canción.");
  const listened = listenedSecondsFor(track);
  await player.play(track, list);
  await startHistorySafe(track, listened);
  renderPage();
  renderQueue();
}

async function playById(id) {
  const track = getSong(id);
  if (!track) return;
  if (track.youtubeId) {
    // Asegura el id definitivo antes de encolar/reproducir el vídeo.
    const resolved = await resolveLibraryTrack(track);
    const listened = listenedSecondsFor(resolved);
    await player.loadNext(resolved);
    await startHistorySafe(resolved, listened);
    renderPage();
    return;
  }
  if (youtubeEmbedPlayer) closeYouTubePlayer();
  const listened = listenedSecondsFor(track);
  await player.loadNext(track);
  await startHistorySafe(track, listened);
  renderPage();
}

/**
 * Garantiza que un vídeo de YouTube esté guardado en la biblioteca antes de
 * usarlo en favoritos, playlists o la cola. Si el guardado falla se devuelve
 * la pista original para no bloquear la acción.
 */
async function resolveLibraryTrack(track) {
  if (!track?.youtubeId) return track;
  try {
    return await ensureYouTubeTrack({
      youtubeId: track.youtubeId,
      title: track.title,
      artist: track.artist,
      duration: track.duration
    });
  } catch (error) {
    notify(error?.message || "No se pudo guardar el vídeo en tu biblioteca.", { force: true });
    return track;
  }
}

/** El historial nunca debe interrumpir la reproducción. */
async function startHistorySafe(track, listened) {
  try {
    await startHistory(track, listened);
  } catch {
    // p. ej. una pista `yt:` que aún no se pudo guardar en la base de datos.
  }
}

function renderQueue() {
  if (contextPanelMode !== "queue") return;
  document.querySelector("#context-panel-eyebrow").textContent = "REPRODUCTOR";
  document.querySelector("#context-panel-title").textContent = "Tu cola";
  document.querySelector("#context-panel").setAttribute("aria-label", "Cola de reproducción");
  const content = document.querySelector("#context-content");
  const items = player.queue.map((id, index) => ({ track: getSong(id), index })).filter(item => item.track);
  if (!items.length) {
    content.innerHTML = `<div class="queue-empty">Tu cola está vacía.<br>Añade canciones con el botón +.</div>`;
    return;
  }
  content.innerHTML = items.map(({ track, index }) => `<div class="queue-item">
    <div class="cover">${escapeHtml(track.title.slice(0, 1).toUpperCase())}</div>
    <button class="queue-track-button" data-action="play-queue-index" data-index="${index}" aria-label="Reproducir ${escapeHtml(track.title)}"><strong>${escapeHtml(track.title)}</strong><span>${escapeHtml(track.artist)}</span></button>
    <span class="queue-item-tools"><button class="icon-button" data-action="move-queue" data-direction="-1" data-index="${index}" aria-label="Subir canción en la cola">↑</button><button class="icon-button" data-action="move-queue" data-direction="1" data-index="${index}" aria-label="Bajar canción en la cola">↓</button>
    <button class="icon-button" data-action="remove-queue" data-index="${index}" aria-label="Quitar de la cola">×</button>
    </span>
  </div>`).join("");
}

function showError(error) {
  console.error(error);
  notify(error instanceof Error ? error.message : "Ocurrió un error inesperado.", { duration: 7000, force: true });
}

async function handleAction(action, target) {
  const track = getTrackFromCard(target) || getSong(target.dataset.trackId);
  if (action === "import") fileInput.click();
  else if (action === "reset-appearance") {
    await themeService.resetAppearance();
    renderPage("/settings");
    notify("Se restauraron los valores originales del tema.");
  } else if (action === "clear-history") {
    await library.clear("history");
    await refreshData();
    renderPage("/settings");
    notify("Historial eliminado.");
  } else if (action === "clear-library") {
    const scope = library.isAccount() ? "de tu cuenta" : "de este navegador";
    if (!window.confirm(`¿Eliminar todas las canciones y playlists ${scope}? Esta acción no se puede deshacer.`)) return;
    player.cleanup();
    await library.clear("songs");
    await library.clear("playlists");
    await refreshData();
    renderPage("/settings");
    notify("Biblioteca y playlists eliminadas.");
  } else if (action === "clear-local-data") {
    if (!window.confirm("¿Eliminar todos los datos locales de Sakai-Sound? Esta acción no se puede deshacer y no afecta a tu cuenta.")) return;
    player.cleanup();
    await Promise.all(["songs", "playlists", "history", "settings"].map(store => library.clearLocal(store)));
    await refreshData();
    await themeService.load();
    renderPage("/settings");
    notify("Todos los datos locales fueron eliminados.");
  } else if (action === "logout") {
    player.cleanup();
    await library.logout();
    await themeService.load();
    applyCurrentPlaybackPreferences();
    await refreshData();
    renderPage("/settings");
    notify("Sesión cerrada. Sigues en modo invitado.");
  } else if (action === "migrate-local") {
    const local = await library.getLocalSongs();
    if (!local.length) {
      notify("No hay canciones locales pendientes de migrar.");
      return;
    }
    if (!window.confirm(`Se subirán ${local.length} ${local.length === 1 ? "canción local" : "canciones locales"} a tu cuenta. Los archivos originales no se borrarán automáticamente. ¿Continuar?`)) return;
    notify("Migrando música local a tu cuenta...", { duration: 60000 });
    const result = await library.migrateLocal((current, total) => {
      notify(`Migrando música local: ${current} de ${total}...`, { duration: 60000 });
    });
    await refreshData();
    renderPage("/settings");
    const summary = `${result.migrated.length} migradas, ${result.skipped.length} omitidas, ${result.failed.length} con error.`;
    let detail = "";

    if (result.failed.length) {
      const failures = result.failed.map(item => ({
        archivo: item.song.fileName || item.song.title || String(item.song.id),
        error: item.error
      }));
      console.error("[Sakai-Sound] Canciones que no se pudieron migrar:", failures);
      detail = ` Primer error (${failures[0].archivo}): ${failures[0].error}`;
    }

    notify(`Migración completada: ${summary}${detail}`, { duration: result.failed.length ? 12000 : 5000, force: true });
    if (result.migrated.length && window.confirm(`Se migraron ${result.migrated.length} canciones. ¿Eliminar ahora las copias locales ya subidas?`)) {
      await library.deleteLocalSongs(result.migrated.map(item => item.localId));
      await refreshData();
      renderPage("/settings");
      notify("Copias locales migradas eliminadas.");
    }
  }
  else if (action === "toggle-menu") {
    const open = document.querySelector("#sidebar").classList.toggle("is-mobile-open");
    target.setAttribute("aria-expanded", String(open));
  } else if (action === "play-track" && track) {
    await playTracks(track, songs);
  } else if (action === "favorite" && track) await toggleFavorite(track);
  else if (action === "edit-track" && track) await editTrack(track);
  else if (action === "delete-track" && track) await deleteTrack(track);
  else if (action === "queue-track" && track) {
    player.addToQueue(await resolveLibraryTrack(track));
    renderQueue();
    notify("Añadida a la cola.");
  } else if (action === "create-playlist") await createPlaylist();
  else if (action === "create-playlist-with-track" && track) await createPlaylist(track);
  else if (action === "open-playlist-songs") {
    const playlist = playlists.find(item => String(item.id) === String(target.dataset.playlistId));
    if (playlist) openPlaylistSongPicker(playlist);
  }
  else if (action === "open-playlist") {
    selectedPlaylistId = target.dataset.playlistId;
    router.navigate("/playlists");
  } else if (action === "rename-playlist") {
    const playlist = playlists.find(item => item.id === target.dataset.playlistId);
    if (playlist) await renamePlaylist(playlist);
  } else if (action === "delete-playlist") {
    const playlist = playlists.find(item => item.id === target.dataset.playlistId);
    if (playlist && window.confirm(`¿Eliminar la playlist "${playlist.name}"?`)) {
      await library.deletePlaylist(playlist.id);
      if (selectedPlaylistId === playlist.id) selectedPlaylistId = "";
      await refreshData();
      renderPage("/playlists");
      notify("Playlist eliminada.");
    }
  } else if (action === "play-playlist") {
    const playlist = playlists.find(item => item.id === target.dataset.playlistId);
    const tracks = playlist ? playlist.songIds.map(getSong).filter(Boolean) : [];
    if (tracks.length) await playTracks(tracks[0], tracks);
    else notify("Esta playlist aún no tiene canciones.");
  } else if (action === "remove-playlist-track" && track) {
    const playlist = playlists.find(item => item.id === target.dataset.playlistId);
    if (playlist) {
      await library.savePlaylist({ ...playlist, songIds: playlist.songIds.filter(id => id !== track.id) });
      await refreshData();
      renderPage("/playlists");
      notify("Canción retirada de la playlist.");
    }
  } else if (action === "move-playlist-track" && track) {
    const playlist = playlists.find(item => item.id === target.dataset.playlistId);
    if (playlist) {
      const currentIndex = playlist.songIds.indexOf(track.id);
      const nextIndex = currentIndex + Number(target.dataset.direction);
      if (currentIndex >= 0 && nextIndex >= 0 && nextIndex < playlist.songIds.length) {
        const songIds = [...playlist.songIds];
        [songIds[currentIndex], songIds[nextIndex]] = [songIds[nextIndex], songIds[currentIndex]];
        await library.savePlaylist({ ...playlist, songIds });
        await refreshData();
        renderPage("/playlists");
      }
    }
  } else if (action === "add-to-playlist" && track) openPlaylistChooser(track);
  else if (action === "add-current-to-playlist") {
    const currentTrack = player.currentTrack ? getSong(player.currentTrack.id) : null;
    if (currentTrack) openPlaylistChooser(currentTrack);
    else notify("Reproduce una canción para agregarla a una playlist.");
  } else if (action === "add-track-to-playlist" && track) {
    await addTrackFromPicker(track, target.dataset.playlistId, target.dataset.picker);
  }
  else if (action === "open-album") {
    selectedAlbum = target.dataset.album;
    renderPage("/albums");
  } else if (action === "play-album") {
    const tracks = songs.filter(song => song.album === target.dataset.album);
    if (tracks.length) await playTracks(tracks[0], tracks);
  } else if (action === "toggle-play") player.toggle();
  else if (action === "next") await player.step(1);
  else if (action === "previous") await player.step(-1);
  else if (action === "shuffle") {
    player.shuffle = !player.shuffle;
    target.classList.toggle("is-on", player.shuffle);
    notify(player.shuffle ? "Reproducción aleatoria activada." : "Reproducción aleatoria desactivada.");
  } else if (action === "repeat") {
    player.repeat = player.repeat === "off" ? "all" : player.repeat === "all" ? "one" : "off";
    target.classList.toggle("is-on", player.repeat !== "off");
    target.setAttribute("aria-label", `Repetir: ${player.repeat === "off" ? "desactivado" : player.repeat === "all" ? "cola" : "canción"}`);
    notify(`Repetición: ${player.repeat === "off" ? "desactivada" : player.repeat === "all" ? "cola" : "una canción"}.`);
  } else if (action === "toggle-current-favorite" && player.currentTrack) await toggleFavorite(getSong(player.currentTrack.id));
  else if (action === "open-queue") {
    contextPanelMode = "queue";
    renderQueue();
    document.querySelector("#context-panel").classList.add("is-open");
  } else if (action === "close-panel") {
    contextPanelMode = "queue";
    document.querySelector("#context-panel").classList.remove("is-open");
  }
  else if (action === "open-lyrics") {
    await openLyricsShortcut();
  } else if (action === "remove-queue") {
    player.removeFromQueue(Number(target.dataset.index));
    renderQueue();
  } else if (action === "move-queue") {
    player.moveQueue(Number(target.dataset.index), Number(target.dataset.direction));
  } else if (action === "play-queue-index") {
    player.currentIndex = Number(target.dataset.index);
    const id = player.queue[player.currentIndex];
    await playById(id);
  }
}

document.addEventListener("click", event => {
  const youtubeButton = event.target.closest("[data-play-youtube]");
  if (youtubeButton) { playYouTubeVideo(youtubeButton.dataset.playYoutube); return; }
  const lyricsButton = event.target.closest("[data-show-lyrics]");
  if (lyricsButton) { showLrclibLyrics(lyricsButton.dataset.showLyrics); return; }
  if (event.target.closest("[data-close-lyrics]")) { selectedLyrics = null; renderPage("/explore"); return; }
  if (event.target.closest("[data-close-youtube]")) { closeYouTubePlayer(); return; }
  const settingsCategoryButton = event.target.closest("[data-settings-category]");
  if (settingsCategoryButton) {
    settingsCategory = settingsCategoryButton.dataset.settingsCategory;
    renderPage("/settings");
    return;
  }
  const actionButton = event.target.closest("[data-action]");
  if (actionButton) {
    handleAction(actionButton.dataset.action, actionButton).catch(showError);
    return;
  }
  const wave = event.target.closest(".waveform");
  if (wave) {
    const card = wave.closest("[data-track-id]");
    const track = card ? getSong(card.dataset.trackId) : null;
    if (track?.id === player.currentTrack?.id) {
      const rect = wave.getBoundingClientRect();
      player.seek(Math.max(0, Math.min(1, (event.clientX - rect.left) / rect.width)));
    } else if (track) {
      const rect = wave.getBoundingClientRect();
      const fraction = Math.max(0, Math.min(1, (event.clientX - rect.left) / rect.width));
      playTracks(track, songs).then(() => player.seek(fraction)).catch(showError);
    }
  }
  if (event.target.closest("[data-route]")) document.querySelector("#sidebar").classList.remove("is-mobile-open");
});

document.querySelector("#search-form").addEventListener("submit", event => {
  event.preventDefault();
  searchTerm = document.querySelector("#global-search").value.trim();
  if (searchTerm.length < 2) {
    notify("Escribe al menos 2 caracteres para buscar.");
    return;
  }
  router.navigate("/explore");
  searchYouTube(searchTerm);
});

async function applySessionChange(message) {
  const warnings = [];

  try {
    await themeService.load();
  } catch (error) {
    warnings.push("preferencias");
    console.warn("[Sakai-Sound] La sesión está activa, pero no se pudieron cargar las preferencias.", error);
  }

  applyCurrentPlaybackPreferences();
  warnings.push(...await refreshData());
  renderPage(router.route);

  notify(warnings.length
    ? `${message} La sesión está activa, pero algunas secciones no pudieron sincronizarse: ${[...new Set(warnings)].join(", ")}.`
    : message);
}

document.addEventListener("submit", event => {
  const form = event.target.closest("[data-auth-form]");
  if (!form) return;
  event.preventDefault();

  const mode = form.dataset.authForm;
  const values = Object.fromEntries(new FormData(form).entries());
  const submit = form.querySelector('button[type="submit"]');
  if (submit) submit.disabled = true;

  const action = mode === "register"
    ? library.register(values.username, values.email, values.password)
    : library.login(values.login, values.password);

  action
    .then(user => applySessionChange(
      mode === "register"
        ? `Cuenta creada. Bienvenido, ${user.username}.`
        : `Sesión iniciada. Bienvenido, ${user.username}.`
    ))
    .catch(showError)
    .finally(() => { if (submit) submit.disabled = false; });
});

document.addEventListener("input", event => {
  if (event.target.dataset.appearance) {
    const name = event.target.dataset.appearance;
    themeService.previewAppearance(name, event.target.value);
    const output = event.target.parentElement.querySelector("output");
    if (output) {
      const suffix = name === "transparency" || name === "fontScale" || name === "spacing" || name === "shadow"
        ? "%"
        : name === "blur" || name === "radius" ? " px" : "";
      output.textContent = `${event.target.value}${suffix}`;
    }
  }
  if (event.target.dataset.preference === "playbackVolume") {
    const volume = Number(event.target.value) / 100;
    player.setVolume(volume);
    themeService.set("playback.volume", volume).catch(showError);
  }
  if (event.target.id === "explore-filter") {
    searchTerm = event.target.value.trim();
    const query = searchTerm.toLocaleLowerCase();
    const result = songs.filter(song => `${song.title} ${song.artist} ${song.album}`.toLocaleLowerCase().includes(query));
    document.querySelector("#library-results").innerHTML = result.length ? songList(result) : emptyState("No hay coincidencias locales", "Los resultados de YouTube aparecen en la sección inferior.");
  }
  if (event.target.id === "library-filter") {
    const query = event.target.value.toLocaleLowerCase();
    const result = sortedSongs().filter(song => `${song.title} ${song.artist} ${song.album}`.toLocaleLowerCase().includes(query));
    document.querySelector("#library-results").innerHTML = result.length ? songList(result, { showDelete: true }) : emptyState("Sin resultados", "Prueba con otro término.");
  }
  if (event.target.id === "volume") player.setVolume(event.target.value);
  if (event.target.id === "seek") {
    player.seek(Number(event.target.value) / 1000);
  }
});

document.addEventListener("change", event => {
  if (event.target === fileInput) {
    importFiles(event.target.files).catch(showError);
    fileInput.value = "";
  }
  if (event.target.id === "library-sort") {
    const list = [...songs];
    if (event.target.value === "title") list.sort((a, b) => a.title.localeCompare(b.title));
    else if (event.target.value === "artist") list.sort((a, b) => a.artist.localeCompare(b.artist));
    else if (event.target.value === "album") list.sort((a, b) => a.album.localeCompare(b.album));
    else list.sort((a, b) => b.addedAt - a.addedAt);
    document.querySelector("#library-results").innerHTML = songList(list, { showDelete: true });
  }
  if (event.target.dataset.preference) {
    const key = event.target.dataset.preference;
    const value = event.target.type === "checkbox" ? event.target.checked :
      event.target.type === "range" ? Number(event.target.value) : event.target.value;
    themeService.set(key, value).then(() => {
      applyCurrentPlaybackPreferences();
      if (key === "theme" || key === "density") renderPage("/settings");
    }).catch(showError);
  }
  if (event.target.dataset.appearance) {
    if (event.target.dataset.appearance === "playbackVolume") {
      themeService.set("playback.volume", Number(event.target.value) / 100).catch(showError);
    } else {
      themeService.setAppearance(event.target.dataset.appearance, event.target.value).catch(showError);
    }
  }
  if (event.target.dataset.rangeOutput) {
    const output = event.target.parentElement.querySelector("output");
    if (output) output.textContent = `${event.target.value}${event.target.dataset.appearance === "transparency" ? "%" : event.target.dataset.appearance === "blur" ? " px" : event.target.dataset.appearance === "radius" ? " px" : "%"}`;
  }
});

router.addEventListener("change", event => {
  selectedPlaylistId = event.detail === "/playlists" ? selectedPlaylistId : "";
  selectedAlbum = event.detail === "/albums" ? selectedAlbum : "";
  renderPage(event.detail);
  document.querySelector("#main-content").scrollTop = 0;
});

// El gestor de reproducción monta el iframe de YouTube bajo demanda: al
// reproducir un vídeo, al cambiar de pista y al reanudar tras cerrar el panel.
player.attachExternal = async track => {
  const adapter = await prepareYouTubeEmbed(track);
  player.setExternal(adapter);
  return adapter;
};

player.addEventListener("track", event => {
  const track = event.detail;
  document.querySelector("#player-title").textContent = track.title;
  document.querySelector("#player-artist").textContent = track.artist;
  document.querySelector("#player-art").textContent = (track.title || "♫").slice(0, 1).toUpperCase();
  document.querySelector(".play-button").textContent = "Ⅱ";
  document.querySelector(".play-button").setAttribute("aria-label", "Pausar");
});
player.addEventListener("state", () => {
  const playing = !player.paused;
  document.querySelector(".play-button").textContent = playing ? "Ⅱ" : "▶";
  document.querySelector(".play-button").setAttribute("aria-label", playing ? "Pausar" : "Reproducir");
});
player.addEventListener("time", () => {
  const duration = player.duration || 0;
  const current = player.currentTime || 0;
  document.querySelector("#current-time").textContent = formatTime(current);
  document.querySelector("#duration").textContent = formatTime(duration);
  document.querySelector("#seek").value = duration ? String(Math.round(current / duration * 1000)) : "0";
  document.querySelectorAll(".track-card").forEach(card => {
    if (card.dataset.trackId !== player.currentTrack?.id) return;
    const fraction = duration ? current / duration : 0;
    card.querySelectorAll(".waveform i").forEach(bar => bar.classList.toggle("played", Number(bar.dataset.seek) <= fraction));
  });
});
// YouTube solo reporta la duración cuando el iframe la conoce: la primera vez
// que se reproduce un vídeo se completa en la biblioteca (y así queda guardada).
const youtubeDurationKnown = new Set();
player.addEventListener("time", () => {
  const track = player.currentTrack;
  if (!track?.youtubeId || youtubeDurationKnown.has(track.youtubeId)) return;
  const duration = Math.round(player.duration || 0);
  if (duration <= 0) return;
  youtubeDurationKnown.add(track.youtubeId);
  if (Number(track.duration) > 0) return;
  track.duration = duration;
  library.saveYouTubeTrack({ youtubeId: track.youtubeId, title: track.title, artist: track.artist, duration })
    .then(saved => registerYouTubeTrack(saved))
    .catch(() => {});
});

player.addEventListener("queue", renderQueue);
player.addEventListener("request-track", event => {
  playById(event.detail).catch(showError);
});
player.addEventListener("ended", event => {
  const seconds = Number(event.detail?.seconds) || 0;
  library.finishHistory(seconds)
    .then(() => library.getHistory())
    .then(items => { history = items; })
    .catch(() => {});

  // El video terminó y no habrá pista siguiente: se cierra el panel.
  // Si la reproducción continúa (repetir, autoavance o cola), se queda abierto.
  const atEnd = player.currentIndex >= player.queue.length - 1;
  const willAdvance = player.repeat === "one"
    || (player.autoAdvance
      && !(player.queueBehavior === "clear" && atEnd)
      && (player.repeat === "all" || !atEnd));
  if (!willAdvance && youtubeEmbedPlayer) closeYouTubePlayer();
});
player.addEventListener("error", event => showError(event.detail));

document.addEventListener("keydown", event => {
  if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === "k") {
    event.preventDefault();
    document.querySelector("#global-search").focus();
  }
  const waveform = event.target.closest(".waveform");
  if (waveform && (event.key === "ArrowLeft" || event.key === "ArrowRight")) {
    event.preventDefault();
    const card = waveform.closest("[data-track-id]");
    const track = card ? getSong(card.dataset.trackId) : null;
    if (!track) return;
    const step = event.key === "ArrowRight" ? 0.05 : -0.05;
    if (track.id === player.currentTrack?.id) player.seek(Math.max(0, Math.min(1, player.currentTime / (player.duration || 1) + step)));
    else playTracks(track, songs).then(() => player.seek(step > 0 ? 0.05 : 0)).catch(showError);
  }
});

window.addEventListener("beforeunload", () => player.cleanup());

async function init() {
  await library.open();
  await refreshData();
  await themeService.load();
  applyCurrentPlaybackPreferences();
  renderPage();
  renderQueue();
}

init().catch(showError);
