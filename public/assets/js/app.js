import { LibraryService } from "./services/LibraryService.js?v=16";
import { PlaybackManager } from "./playback/PlaybackManager.js?v=9";
import { ThemeService } from "./services/ThemeService.js?v=8";
import { TrackCard, escapeHtml, formatTime } from "./components/TrackCard.js?v=9";
import { SettingsPanel } from "./components/SettingsPanel.js?v=9";
import { Router } from "./router.js?v=7";
import { t, setLanguage, applyI18n } from "./i18n.js?v=1";

const library = new LibraryService();
const themeService = new ThemeService(library);
const player = new PlaybackManager();
const router = new Router();
const page = document.querySelector("#page-content");
const nowPlayingScreen = document.querySelector("#now-playing-screen");
const npsDrawer = document.querySelector("#nps-drawer");
const npsDrawerTitle = document.querySelector("#nps-drawer-title");
const npsDrawerContent = document.querySelector("#nps-drawer-content");
let npsDrawerMode = null; // 'queue' | 'lyrics'
let npsArtTrackId = null;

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
youtubeModal.innerHTML = `<div class="youtube-modal-backdrop" data-close-youtube></div><section class="youtube-modal-dialog" role="dialog" aria-modal="true" aria-label="${t("youtubeModal.aria")}" data-i18n-aria="youtubeModal.aria"><header><strong data-i18n="youtubeModal.title">${t("youtubeModal.title")}</strong><button type="button" class="icon-button" data-close-youtube aria-label="${t("youtubeModal.closeAria")}" data-i18n-aria="youtubeModal.closeAria">×</button></header><div id="youtube-player-host"><div id="youtube-player-frame"></div></div><p data-i18n="youtubeModal.note">${t("youtubeModal.note")}</p></section>`;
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
  "/": ["page.home.eyebrow", "page.home.title", "page.home.subtitle"],
  "/discover": ["page.discover.eyebrow", "page.discover.title", "page.discover.subtitle"],
  "/explore": ["page.explore.eyebrow", "page.explore.title", "page.explore.subtitle"],
  "/library": ["nav.yourCollection", "page.library.title", "page.library.subtitle"],
  "/favorites": ["nav.yourCollection", "page.favorites.title", "page.favorites.subtitle"],
  "/playlists": ["nav.yourCollection", "page.playlists.title", "page.playlists.subtitle"],
  "/uploads": ["nav.yourCollection", "page.uploads.title", "page.uploads.subtitle"],
  "/albums": ["nav.yourCollection", "page.albums.title", "page.albums.subtitle"],
  "/history": ["nav.yourCollection", "page.history.title", "page.history.subtitle"],
  "/settings": ["page.settings.eyebrow", "page.settings.title", "page.settings.subtitle"]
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
  return `<div class="section-heading"><div><span class="eyebrow">SAKAI-SOUND</span><h2>${escapeHtml(title)}</h2></div>${route ? `<a href="#${route}">${t("common.seeAll")} <span aria-hidden="true">↗</span></a>` : ""}</div>`;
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

function isUploadSong(song) {
  return song?.origin === "upload";
}

function isLibrarySong(song) {
  // Biblioteca/Álbumes: colección real del usuario (subidas/locales).
  // Excluye YouTube para no mostrar búsquedas/reproducciones auto-guardadas.
  return song?.origin === "upload" || song?.origin === "local";
}

function librarySongs() { return songs.filter(isLibrarySong); }
function uploadSongs() { return songs.filter(isUploadSong); }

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

function trackInitials(track) {
  return escapeHtml((track.title || "♫").trim().slice(0, 1).toUpperCase());
}

function quickChip(track) {
  const artist = track.artist || t("common.unknownArtist");
  const typeLabel = track.origin === "youtube" || track.youtubeId ? "YouTube" : t("common.noAlbum");
  return `<article class="quick-chip${player.currentTrack?.id === track.id ? " is-playing" : ""}" data-track-id="${escapeHtml(track.id)}">
    <button class="quick-chip-play" type="button" data-action="play-track" aria-label="${escapeHtml(t("track.playSong", { title: track.title || t("common.noTitle") }))}">
      <span class="cover cover-sm" aria-hidden="true">${trackInitials(track)}</span>
      <span class="quick-chip-copy"><strong>${escapeHtml(track.title || t("common.noTitle"))}</strong><span>${escapeHtml(artist)} · ${typeLabel}</span></span>
      <span class="quick-chip-icon" aria-hidden="true">▶</span>
    </button>
  </article>`;
}

function albumTile(name, tracks) {
  const first = tracks[0];
  return `<article class="album-tile">
    <button type="button" class="album-tile-main" data-action="open-album" data-album="${escapeHtml(name)}" aria-label="${escapeHtml(t("albums.openAria", { name }))}">
      <span class="cover cover-lg" aria-hidden="true">${first ? trackInitials(first) : "▣"}</span>
      <span class="album-tile-copy"><strong>${escapeHtml(name)}</strong><span>${tracks.length} ${tracks.length === 1 ? t("common.song") : t("common.songs")}</span></span>
    </button>
  </article>`;
}

function renderHome() {
  const collection = librarySongs();
  const recent = sortedSongs(collection).slice(0, 6);
  const favoriteSongs = songs.filter(song => song.favorite).slice(0, 4);
  const recentHistory = history.slice(0, 4).map(item => getSong(item.songId)).filter(Boolean);
  const quickItems = [...recentHistory, ...recent.filter(song => !recentHistory.some(item => item.id === song.id))].slice(0, 6);

  const albumsMap = new Map();
  for (const song of collection) {
    const name = song.album || t("common.noAlbum");
    if (!albumsMap.has(name)) albumsMap.set(name, []);
    albumsMap.get(name).push(song);
  }
  const albumEntries = [...albumsMap.entries()].slice(0, 4);
  const keepListening = [...recentHistory, ...favoriteSongs.filter(song => !recentHistory.some(item => item.id === song.id))].slice(0, 6);

  const categories = [
    ["/favorites", t("nav.favorites")],
    ["/playlists", t("nav.playlists")],
    ["/albums", t("nav.albums")],
    ["/history", t("nav.history")],
    ["/discover", t("nav.discover")]
  ];

  const header = `<div class="home-header">
      <div class="home-title-block">
        <span class="eyebrow">${t("home.heroEyebrow")}</span>
        <h2>${t("home.heroTitle")}</h2>
      </div>
      <div class="home-header-actions">
        <button class="icon-button home-import" type="button" data-action="import" aria-label="${t("shell.importMusic")}">＋</button>
        <a class="icon-button" href="#/settings" aria-label="${t("nav.settings")}">⚙</a>
      </div>
    </div>
    <nav class="category-chips" aria-label="${t("nav.yourCollection")}">
      ${categories.map(([route, label]) => `<a href="#${route}" class="category-chip">${escapeHtml(label)}</a>`).join("")}
    </nav>`;

  const quickSection = quickItems.length
    ? `<section class="quick-section" aria-label="${t("home.recentAdded")}">${sectionHeading(t("home.recentAdded"), "/library")}<div class="quick-grid">${quickItems.map(quickChip).join("")}</div></section>`
    : "";

  const keepSection = keepListening.length
    ? `<section class="section keep-section">${sectionHeading(t("home.yourFavorites"), "/favorites")}<div class="keep-track">${keepListening.map(track => `<article class="keep-card${player.currentTrack?.id === track.id ? " is-playing" : ""}" data-track-id="${escapeHtml(track.id)}">
        <button type="button" class="keep-card-main" data-action="play-track" aria-label="${escapeHtml(t("track.playSong", { title: track.title || t("common.noTitle") }))}">
          <span class="cover cover-xl" aria-hidden="true">${trackInitials(track)}</span>
          <span class="keep-card-copy"><strong>${escapeHtml(track.title || t("common.noTitle"))}</strong><span>${escapeHtml(track.artist || t("common.unknownArtist"))}</span></span>
        </button>
      </article>`).join("")}</div></section>`
    : "";

  return `${header}
  ${quickSection}
  ${keepSection}
  ${recent.length ? `<section class="section">${sectionHeading(t("home.recentAdded"), "/library")}${songList(recent)}</section>` :
    emptyState(t("home.emptyTitle"), t("home.emptyText"), `<button class="button button-primary" data-action="import">${t("common.importSongs")}</button>`)}
  ${playlists.length ? `<section class="section">${sectionHeading(t("home.yourPlaylists"), "/playlists")}${renderPlaylistCards(playlists.slice(0, 4))}</section>` : ""}
  ${albumEntries.length ? `<section class="section">${sectionHeading(t("page.albums.title"), "/albums")}<div class="album-grid">${albumEntries.map(([name, tracks]) => albumTile(name, tracks)).join("")}</div></section>` : ""}`;
}

function renderPlaylistCards(items) {
  return `<div class="collection-list">${items.map(playlist => {
    const count = playlist.songIds.length;
    const firstTrack = (playlist.songIds || []).map(getSong).find(Boolean);
    return `<article class="collection-card">
      <button type="button" class="collection-main" data-action="open-playlist" data-playlist-id="${escapeHtml(playlist.id)}" aria-label="${escapeHtml(t("albums.openAria", { name: playlist.name }))}">
        <span class="cover cover-lg" aria-hidden="true">${firstTrack ? trackInitials(firstTrack) : "♫"}</span>
        <span class="collection-copy"><strong>${escapeHtml(playlist.name)}</strong><span>${count} ${count === 1 ? t("common.song") : t("common.songs")}</span></span>
      </button>
      <button class="icon-button" data-action="delete-playlist" data-playlist-id="${escapeHtml(playlist.id)}" aria-label="${escapeHtml(t("collection.deleteAria", { name: playlist.name }))}">×</button>
    </article>`;
  }).join("")}</div>`;
}

function renderLibrary(route) {
  let list = librarySongs();
  if (route === "/favorites") list = songs.filter(song => song.favorite);
  if (route === "/uploads") list = uploadSongs();
  if (route === "/history") list = history.map(item => getSong(item.songId)).filter(Boolean);
  if (route === "/explore" && searchTerm) {
    const query = searchTerm.toLocaleLowerCase();
    list = librarySongs().filter(song => `${song.title} ${song.artist} ${song.album}`.toLocaleLowerCase().includes(query));
  }
  const sortBy = document.querySelector("#library-sort")?.value || themeService.get("library.sort", "added");
  list = [...list];
  if (sortBy === "title") list.sort((a, b) => a.title.localeCompare(b.title));
  else if (sortBy === "artist") list.sort((a, b) => a.artist.localeCompare(b.artist));
  else if (sortBy === "album") list.sort((a, b) => a.album.localeCompare(b.album));
  else list = sortedSongs(list);

  const emptyCopy = route === "/favorites" ? [t("empty.favoritesTitle"), t("empty.favoritesText")] :
    route === "/history" ? [t("empty.historyTitle"), t("empty.historyText")] :
    route === "/explore" ? [t("empty.exploreTitle"), t("empty.exploreText")] :
    [t("empty.libraryTitle"), t("empty.libraryText")];

  return `<div class="toolbar">
    ${route === "/library" ? `<input id="library-filter" type="search" placeholder="${t("library.filterPlaceholder")}" aria-label="${t("library.filterAria")}">` : ""}
    ${route === "/library" ? `<label class="visually-hidden" for="library-sort">${t("library.sortAria")}</label><select id="library-sort" aria-label="${t("library.sortAria")}"><option value="added">${t("common.sortAdded")}</option><option value="title">${t("common.sortTitle")}</option><option value="artist">${t("common.sortArtist")}</option><option value="album">${t("common.sortAlbum")}</option></select>` : ""}
    ${route === "/explore" ? `<form id="explore-search-form" class="explore-search-form" role="search"><input id="explore-filter" type="search" value="${escapeHtml(searchTerm)}" placeholder="${t("explore.filterPlaceholder")}" aria-label="${t("explore.filterAria")}"><button class="button button-primary" type="submit">${t("shell.searchAria")}</button></form>` : ""}
    ${["/library", "/uploads"].includes(route) ? `<button class="button button-primary" data-action="import">＋ ${t("common.importShort")}</button>` : ""}
  </div>
  <div id="library-results">${list.length ? songList(list, { showDelete: ["/library", "/uploads"].includes(route) }) : emptyState(...emptyCopy, ["/library", "/uploads"].includes(route) ? `<button class="button button-primary" data-action="import">${t("common.importSongs")}</button>` : "")}</div>
  ${route === "/explore" ? renderYouTubeResults() : ""}`;
}

function renderYouTubeResults() {
  let body = "";
  if (youtubeSearchStatus === "loading") body = `<p class="search-status">${t("youtube.searching")}</p>`;
  else if (youtubeSearchStatus === "error") body = `<p class="search-status search-status-error">${escapeHtml(youtubeSearchError)}</p>`;
  else if (youtubeSearchStatus === "done" && youtubeResults.length) body = `<div class="youtube-grid">${youtubeResults.map(video => `<article class="youtube-card">
    <button class="youtube-thumb" type="button" data-play-youtube="${escapeHtml(video.id)}" aria-label="${escapeHtml(t("youtube.playAria", { title: video.title }))}">
      <img src="${escapeHtml(video.thumbnail)}" alt="" loading="lazy"><span class="youtube-play" aria-hidden="true">▶</span>
    </button>
    <div class="youtube-card-copy"><strong>${escapeHtml(video.title)}</strong><span>${escapeHtml(video.channel)}</span>
      <div class="youtube-card-actions"><button class="text-button" type="button" data-play-youtube="${escapeHtml(video.id)}">${t("youtube.playHere")}</button><a href="${escapeHtml(video.url)}" target="_blank" rel="noopener noreferrer">YouTube ↗</a></div></div>
  </article>`).join("")}</div>`;
  else if (youtubeSearchStatus === "done") body = `<p class="search-status">${t("youtube.noVideos")}</p>`;
  else body = `<p class="search-status">${t("youtube.searchHint")}</p>`;

  let lyricsBody = "";
  if (lyricSearchStatus === "loading") lyricsBody = `<p class="search-status">${t("lyrics.searching")}</p>`;
  else if (lyricSearchStatus === "error") lyricsBody = `<p class="search-status search-status-error">${escapeHtml(lyricSearchError)}</p>`;
  else if (lyricSearchStatus === "done" && lyricResults.length) lyricsBody = `<div class="lyrics-track-list">${lyricResults.map(track => `<article class="lyrics-track"><div><strong>${escapeHtml(track.title)}</strong><span>${escapeHtml(track.artist)}${track.album ? ` · ${escapeHtml(track.album)}` : ""}</span></div><button class="button button-secondary" type="button" data-show-lyrics="${track.id}">${t("lyrics.view")}</button></article>`).join("")}</div>`;
  else if (lyricSearchStatus === "done") lyricsBody = `<p class="search-status">${t("lyrics.noneFound")}</p>`;
  else lyricsBody = `<p class="search-status">${t("lyrics.hint")}</p>`;

  const selectedLyricsHtml = selectedLyrics ? `<article class="lyrics-view"><div class="section-heading"><div><span class="eyebrow">${t("lyrics.viewEyebrow")}</span><h3>${escapeHtml(selectedLyrics.title)} · ${escapeHtml(selectedLyrics.artist)}</h3></div><button class="icon-button" type="button" data-close-lyrics aria-label="${t("lyrics.closeAria")}">×</button></div><pre>${escapeHtml(selectedLyrics.lyrics || t("lyrics.noText"))}</pre><small>${escapeHtml(selectedLyrics.copyright || t("lyrics.providedBy"))}</small></article>` : "";

  return `<section class="section youtube-section"><div class="section-heading"><div><span class="eyebrow">${t("youtube.externalEyebrow")}</span><h2>${t("youtube.resultsTitle")}</h2></div><span class="youtube-source">YouTube Data API + IFrame Player</span></div>${body}</section>
  <section class="section lyrics-section"><div class="section-heading"><div><span class="eyebrow">${t("lyrics.externalEyebrow")}</span><h2>${t("lyrics.findTitle")}</h2></div><span class="youtube-source">LRCLIB</span></div>${lyricsBody}${selectedLyricsHtml}</section>`;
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
    youtubeSearchError = error.message || t("youtube.searchError");
  });

  const lyricsTask = library.api.searchLyrics(query, { limit: 8 }).then(result => {
    if (lyricsRequestId !== lyricSearchRequest) return;
    lyricResults = Array.isArray(result.items) ? result.items : [];
    lyricSearchStatus = "done";
  }).catch(error => {
    if (lyricsRequestId !== lyricSearchRequest) return;
    lyricSearchStatus = "error";
    lyricSearchError = error.message || t("lyrics.searchError");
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
    selectedLyrics = { ...result, title: track?.title || t("lyrics.songFallback"), artist: track?.artist || t("lyrics.artistFallback") };
  } catch (error) {
    notify(error.message || t("lyrics.loadError"), { force: true });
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
    notify(t("lyrics.playFirstHint"));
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
    lyricSearchError = error.message || t("lyrics.searchError");
  }

  if (lyricResults.length) {
    try {
      const first = lyricResults[0];
      const detail = await library.api.getLyrics(first.id);
      selectedLyrics = { ...detail, title: first.title || current.title, artist: first.artist || current.artist };
    } catch (error) {
      notify(error.message || t("lyrics.loadError"), { force: true });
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
    script.onerror = () => reject(new Error(t("error.youtubeApiLoad")));
    document.head.append(script);
    window.setTimeout(() => reject(new Error(t("error.youtubeTimeout"))), 15000);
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
    title: String(meta.title || t("common.youTubeVideo")).trim() || t("common.youTubeVideo"),
    artist: String(meta.artist || "YouTube").trim() || "YouTube",
    album: meta.album || t("common.noAlbum"),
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
    // Limpia cualquier residuo temporal del pool de colección.
    const staleSongIndex = songs.findIndex(song => String(song.id) === String(staleId));
    if (staleSongIndex >= 0) songs.splice(staleSongIndex, 1);
  }
  player.emit("queue");

  youtubeTracks.set(track.youtubeId, track);
  youtubeById.set(track.id, track);

  const isTempYouTube = String(track.id).startsWith("yt:") && track.origin === "youtube";
  const existing = songs.findIndex(song => String(song.id) === String(track.id));
  if (isTempYouTube) {
    // Las pistas temporales (solo reproducción/búsqueda) no deben entrar al pool
    // global usado por Biblioteca/Álbumes/Subidas. Se resuelven por mapas de YouTube.
    if (existing >= 0) songs.splice(existing, 1);
  } else {
    if (existing >= 0) songs[existing] = track;
    else songs.push(track);
  }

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
  if (!videoId) throw new Error(t("error.videoIdInvalid"));

  const known = youtubeTracks.get(videoId);
  const saved = known && known.id !== `yt:${videoId}` ? known : null;
  // Ya está guardado y conocemos su duración: no hace falta volver a pedirlo.
  if (saved && Number(saved.duration) > 0) return saved;

  const track = await library.saveYouTubeTrack({ ...meta, youtubeId: videoId });
  return registerYouTubeTrack(track);
}

let youtubeAdapter = null;
let youtubeStateHandler = null;

function isNowPlayingOpen() {
  return Boolean(nowPlayingScreen) && !nowPlayingScreen.hidden;
}

function currentTrack() {
  return player.currentTrack ? (getSong(player.currentTrack.id) || player.currentTrack) : null;
}

function sourceLabelForTrack(track) {
  if (!track) return t("player.yourLocalLibrary");
  if (track.origin === "youtube" || track.youtubeId || track.format === "youtube") return "YouTube";
  if (track.origin === "local") return "Música local";
  return "Sakai-Sound";
}

const coverObjectUrls = new Map(); // trackId -> objectURL (embedded art)

function youtubeCoverUrl(track) {
  const id = track?.youtubeId ? String(track.youtubeId) : "";
  if (!id) return "";
  return `https://i.ytimg.com/vi/${encodeURIComponent(id)}/hqdefault.jpg`;
}

function trackCoverFallbackLabel(track) {
  return ((track?.title || "♫").slice(0, 1).toUpperCase()) || "♫";
}

function trackCoverUrlSync(track) {
  if (!track) return "";
  if (typeof track.coverUrl === "string" && track.coverUrl) return track.coverUrl;
  if (track.youtubeId) return youtubeCoverUrl(track);
  if (coverObjectUrls.has(track.id)) return coverObjectUrls.get(track.id);
  return "";
}

function parseId3v2Picture(buffer) {
  const bytes = new Uint8Array(buffer);
  if (bytes.length < 10) return null;
  if (String.fromCharCode(bytes[0], bytes[1], bytes[2]) !== "ID3") return null;
  const ver = bytes[3];
  const size = ((bytes[6] & 0x7f) << 21) | ((bytes[7] & 0x7f) << 14) | ((bytes[8] & 0x7f) << 7) | (bytes[9] & 0x7f);
  let offset = 10;
  const end = Math.min(bytes.length, 10 + size);
  const frameIdLen = ver === 2 ? 3 : 4;
  const frameSizeLen = ver === 2 ? 3 : 4;
  while (offset + frameIdLen + frameSizeLen <= end) {
    let id = "";
    for (let i = 0; i < frameIdLen; i++) id += String.fromCharCode(bytes[offset + i]);
    offset += frameIdLen;
    if (!id.replace(/\0/g, "").trim()) break;
    let frameSize = 0;
    if (ver === 4) {
      frameSize = ((bytes[offset] & 0x7f) << 21) | ((bytes[offset + 1] & 0x7f) << 14) | ((bytes[offset + 2] & 0x7f) << 7) | (bytes[offset + 3] & 0x7f);
    } else if (ver === 3) {
      frameSize = ((bytes[offset] << 24) >>> 0) + (bytes[offset + 1] << 16) + (bytes[offset + 2] << 8) + bytes[offset + 3];
    } else {
      frameSize = (bytes[offset] << 16) | (bytes[offset + 1] << 8) | bytes[offset + 2];
    }
    offset += frameSizeLen;
    if (ver === 3 || ver === 4) { offset += 2; } // flags
    if (frameSize <= 0 || offset + frameSize > end) break;
    const isPic = (ver === 2 && id === "PIC") || (ver !== 2 && id === "APIC");
    if (isPic) {
      const d = bytes.slice(offset, offset + frameSize);
      let p = 0;
      const encoding = d[p++] ?? 0;
      let mime = "";
      if (ver === 2) {
        const img = String.fromCharCode(d[p] || 0, d[p + 1] || 0, d[p + 2] || 0).toLowerCase();
        p += 3;
        mime = img === "png" ? "image/png" : "image/jpeg";
      } else {
        while (p < d.length && d[p] !== 0) { mime += String.fromCharCode(d[p++]); }
        p++;
      }
      mime = mime || "image/jpeg";
      p++; // picture type
      if (encoding === 0 || encoding === 3) { while (p < d.length && d[p] !== 0) p++; p++; }
      else { while (p + 1 < d.length && !(d[p] === 0 && d[p + 1] === 0)) p += 2; p += 2; }
      if (p < d.length) {
        const pic = d.slice(p);
        if (pic.length > 16) return new Blob([pic], { type: mime });
      }
    }
    offset += frameSize;
  }
  return null;
}

function parseMp4Cover(buffer) {
  const bytes = new Uint8Array(buffer);
  const view = new DataView(buffer);
  const len = bytes.length;
  function readAtom(off) {
    if (off + 8 > len) return null;
    let size = view.getUint32(off);
    const type = String.fromCharCode(bytes[off+4], bytes[off+5], bytes[off+6], bytes[off+7]);
    let header = 8;
    if (size === 1) { if (off + 16 > len) return null; size = Number(view.getBigUint64(off + 8)); header = 16; }
    if (size === 0) size = len - off;
    if (size < header || off + size > len + 1) return null;
    return { type, size, header, start: off, end: off + size };
  }
  function findChildren(start, end) {
    const out = [];
    let off = start;
    while (off + 8 <= end) {
      const a = readAtom(off);
      if (!a || a.size < 8) break;
      out.push(a);
      off = a.end;
    }
    return out;
  }
  const top = findChildren(0, len);
  const moov = top.find(a => a.type === "moov");
  if (!moov) return null;
  const udta = (findChildren(moov.start + moov.header, moov.end)).find(a => a.type === "udta");
  if (!udta) return null;
  const meta = (findChildren(udta.start + udta.header, udta.end)).find(a => a.type === "meta");
  if (!meta) return null;
  const metaChildren = findChildren(meta.start + meta.header + 4, meta.end);
  const ilst = metaChildren.find(a => a.type === "ilst");
  if (!ilst) return null;
  const covr = (findChildren(ilst.start + ilst.header, ilst.end)).find(a => a.type === "covr");
  if (!covr) return null;
  const dataAtom = (findChildren(covr.start + covr.header, covr.end)).find(a => a.type === "data");
  if (!dataAtom) return null;
  const payloadStart = dataAtom.start + dataAtom.header + 8;
  if (payloadStart >= dataAtom.end) return null;
  const flags = view.getUint32(dataAtom.start + dataAtom.header);
  const typeFlag = flags & 0x00ffffff;
  const mime = typeFlag === 13 ? "image/jpeg" : typeFlag === 14 ? "image/png" : "image/jpeg";
  const payload = bytes.slice(payloadStart, dataAtom.end);
  if (payload.length < 16) return null;
  return new Blob([payload], { type: mime });
}

async function extractEmbeddedCover(track) {
  if (!track || track.youtubeId) return "";
  if (coverObjectUrls.has(track.id)) return coverObjectUrls.get(track.id);
  const blob = track.audio instanceof Blob ? track.audio : null;
  if (!blob) return "";
  try {
    const buffer = await blob.arrayBuffer();
    let pic = parseId3v2Picture(buffer);
    if (!pic) pic = parseMp4Cover(buffer);
    if (!pic) return "";
    const url = URL.createObjectURL(pic);
    coverObjectUrls.set(track.id, url);
    return url;
  } catch {
    return "";
  }
}

async function resolveTrackCoverUrl(track) {
  const sync = trackCoverUrlSync(track);
  if (sync) return sync;
  return extractEmbeddedCover(track);
}

const NPS_FALLBACK_THEME = {
  accent: "#4f8fe6",
  accentSoft: "rgba(79,143,230,0.28)",
  bgA: "#10233f",
  bgB: "#0a1424",
  glow: "rgba(79,143,230,0.22)"
};

function clampColor(n) { return Math.max(0, Math.min(255, Math.round(n))); }
function rgbToHex(r,g,b) { return "#" + [r,g,b].map(v => clampColor(v).toString(16).padStart(2,"0")).join(""); }
function mixRgb(a,b,t) { return [a[0]+(b[0]-a[0])*t, a[1]+(b[1]-a[1])*t, a[2]+(b[2]-a[2])*t]; }
function luminance(r,g,b){ return (0.2126*r + 0.7152*g + 0.0722*b)/255; }

function extractPaletteFromImageUrl(url) {
  return new Promise((resolve) => {
    if (!url) return resolve(null);
    const img = new Image();
    img.decoding = "async";
    // Solo intentamos CORS para http(s); object/blob/data no lo necesitan.
    if (/^https?:/i.test(url)) img.crossOrigin = "anonymous";
    img.onload = () => {
      try {
        const canvas = document.createElement("canvas");
        const ctx = canvas.getContext("2d", { willReadFrequently: true });
        if (!ctx) return resolve(null);
        const w = 24, h = 24;
        canvas.width = w; canvas.height = h;
        ctx.drawImage(img, 0, 0, w, h);
        const data = ctx.getImageData(0, 0, w, h).data;
        let r=0,g=0,b=0,count=0, r2=0,g2=0,b2=0,count2=0;
        for (let i=0; i<data.length; i+=4) {
          const a = data[i+3];
          if (a < 40) continue;
          const pr=data[i], pg=data[i+1], pb=data[i+2];
          const lum = luminance(pr,pg,pb);
          const sat = Math.max(pr,pg,pb) - Math.min(pr,pg,pb);
          // color de acento: prioriza píxeles con algo de saturación/luz media
          const weight = 1 + (sat/255)*1.5;
          r += pr*weight; g += pg*weight; b += pb*weight; count += weight;
          // base oscura
          const darkWeight = 1 + (1-lum)*0.8;
          r2 += pr*darkWeight; g2 += pg*darkWeight; b2 += pb*darkWeight; count2 += darkWeight;
        }
        if (!count || !count2) return resolve(null);
        const accent = [r/count, g/count, b/count];
        const darkBase = [r2/count2, g2/count2, b2/count2];
        // Asegurar acento visible pero no chillón
        const accLum = luminance(accent[0],accent[1],accent[2]);
        const accentAdjusted = accLum < 0.25 ? mixRgb(accent,[255,255,255],0.25) : accLum > 0.82 ? mixRgb(accent,[0,0,0],0.25) : accent;
        const bgA = mixRgb(darkBase, [10,18,32], 0.45);
        const bgB = mixRgb(darkBase, [5,10,18], 0.7);
        const glow = mixRgb(accentAdjusted, [80,120,200], 0.15);
        resolve({
          accent: rgbToHex(accentAdjusted[0],accentAdjusted[1],accentAdjusted[2]),
          accentSoft: `rgba(${clampColor(accentAdjusted[0])},${clampColor(accentAdjusted[1])},${clampColor(accentAdjusted[2])},0.28)`,
          bgA: rgbToHex(bgA[0],bgA[1],bgA[2]),
          bgB: rgbToHex(bgB[0],bgB[1],bgB[2]),
          glow: `rgba(${clampColor(glow[0])},${clampColor(glow[1])},${clampColor(glow[2])},0.30)`
        });
      } catch {
        resolve(null); // canvas tainted (CORS) u otro fallo
      }
    };
    img.onerror = () => resolve(null);
    img.src = url;
  });
}

function applyNpsTheme(theme) {
  if (!nowPlayingScreen) return;
  const t = theme || NPS_FALLBACK_THEME;
  nowPlayingScreen.style.setProperty("--nps-accent", t.accent);
  nowPlayingScreen.style.setProperty("--nps-accent-soft", t.accentSoft);
  nowPlayingScreen.style.setProperty("--nps-bg-a", t.bgA);
  nowPlayingScreen.style.setProperty("--nps-bg-b", t.bgB);
  nowPlayingScreen.style.setProperty("--nps-glow", t.glow);
}

function applyNpsBackground(url) {
  const bg = document.querySelector("#nps-bg-image");
  if (!bg) return;
  if (!url) {
    bg.style.backgroundImage = "";
    bg.classList.remove("has-image");
    return;
  }
  const img = new Image();
  img.decoding = "async";
  img.onload = () => {
    bg.style.backgroundImage = `url("${url.replace(/"/g, '\\"')}")`;
    bg.classList.add("has-image");
  };
  img.onerror = () => {
    bg.style.backgroundImage = "";
    bg.classList.remove("has-image");
  };
  img.src = url;
}


function npsFallbackHtml() {
  return `<div class="nps-art-fallback" aria-hidden="true">
    <div class="nps-art-fallback-visual">
      <span class="nps-af-orb nps-af-orb-a"></span>
      <span class="nps-af-orb nps-af-orb-b"></span>
      <svg class="nps-af-wave" viewBox="0 0 120 120" focusable="false" aria-hidden="true">
        <path d="M18 68c10-18 18-18 28 0s18 18 28 0 18-18 28 0" fill="none" stroke="currentColor" stroke-width="3.2" stroke-linecap="round"/>
        <path d="M24 50c8-12 14-12 22 0s14 12 22 0 14-12 22 0" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" opacity=".7"/>
        <circle cx="60" cy="60" r="28" fill="none" stroke="currentColor" stroke-width="1.5" opacity=".35"/>
      </svg>
      <span class="nps-af-note">♫</span>
    </div>
  </div>`;
}
function applyNpsArtwork(track, url) {
  const art = document.querySelector("#nps-art");
  if (!art) return;
  const label = trackCoverFallbackLabel(track);
  if (!url) {
    art.innerHTML = npsFallbackHtml();
    art.classList.remove("has-image");
    return;
  }
  const img = new Image();
  img.alt = "";
  img.decoding = "async";
  img.className = "nps-art-image";
  img.onload = () => {
    const current = currentTrack();
    if ((current?.id || null) !== (track?.id || null)) return;
    art.innerHTML = "";
    art.appendChild(img);
    art.classList.add("has-image");
  };
  img.onerror = () => {
    const current = currentTrack();
    if ((current?.id || null) !== (track?.id || null)) return;
    art.innerHTML = npsFallbackHtml();
    art.classList.remove("has-image");
  };
  img.src = url;
}

function syncNowPlayingScreen() {
  if (!nowPlayingScreen) return;
  const track = currentTrack();
  const title = track?.title || "Elige una canción";
  const artist = track?.artist || "Tu biblioteca local";
  const album = track?.album && track.album !== t("common.noAlbum") ? track.album : "";
  const art = document.querySelector("#nps-art");
  const fav = nowPlayingScreen.querySelector(".nps-favorite");
  document.querySelector("#nps-title").textContent = title;
  document.querySelector("#nps-artist").textContent = artist;
  const albumEl = document.querySelector("#nps-album");
  albumEl.textContent = album;
  albumEl.hidden = !album;
  document.querySelector("#nps-source").textContent = sourceLabelForTrack(track);
  document.querySelector("#nps-context").textContent = track ? "REPRODUCIENDO DESDE" : "SAKAI SOUND";
  const trackId = track?.id || null;
  const artChanged = trackId !== npsArtTrackId;
  if (art && artChanged) {
    npsArtTrackId = trackId;
    art.innerHTML = npsFallbackHtml();
    art.classList.remove("has-image");
  }
  if (fav) {
    const favOn = Boolean(track?.favorite);
    fav.classList.toggle("is-on", favOn);
    fav.setAttribute("aria-label", favOn ? t("player.removeFavorites") : t("player.addFavorites"));
    if (fav.classList.contains('nps-favorite')) {
      fav.innerHTML = favOn
        ? '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 21s-7.5-4.35-10.2-8.7C.33 9.96 1.02 7.2 2.88 5.34A5.4 5.4 0 0 1 12 6.24a5.4 5.4 0 0 1 9.12-.9c1.86 1.86 2.55 4.62 1.08 6.96C19.5 16.65 12 21 12 21Z" fill="currentColor" stroke="currentColor" stroke-width="1.4"/></svg>'
        : '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 21s-7.5-4.35-10.2-8.7C.33 9.96 1.02 7.2 2.88 5.34A5.4 5.4 0 0 1 12 6.24a5.4 5.4 0 0 1 9.12-.9c1.86 1.86 2.55 4.62 1.08 6.96C19.5 16.65 12 21 12 21Z" fill="none" stroke="currentColor" stroke-width="1.8"/></svg>';
    } else {
      fav.textContent = favOn ? "♥" : "♡";
    }
  }
  // sync footer favorite too
  const footerFav = document.querySelector('.player .player-favorite');
  if (footerFav) {
    footerFav.textContent = track?.favorite ? "♥" : "♡";
    footerFav.classList.toggle("is-on", Boolean(track?.favorite));
    footerFav.setAttribute("aria-label", track?.favorite ? t("player.removeFavorites") : t("player.addFavorites"));
  }
  // sync play state
  const playing = !player.paused;
  const playSvg = playing
    ? '<svg class="nps-play-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="7" y="5.5" width="3" height="13" rx="1" fill="currentColor"/><rect x="14" y="5.5" width="3" height="13" rx="1" fill="currentColor"/></svg>'
    : '<svg class="nps-play-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8 5.5v13l11-6.5L8 5.5z" fill="currentColor"/></svg>';
  nowPlayingScreen.querySelectorAll('[data-action="toggle-play"]').forEach(btn => {
    if (btn.classList.contains('nps-play')) btn.innerHTML = playSvg;
    else btn.textContent = playing ? "Ⅱ" : "▶";
    btn.setAttribute("aria-label", playing ? t("player.pause") : t("player.play"));
  });
  nowPlayingScreen.querySelectorAll('[data-action="shuffle"]').forEach(btn => btn.classList.toggle("is-on", Boolean(player.shuffle)));
  nowPlayingScreen.querySelectorAll('[data-action="repeat"]').forEach(btn => {
    btn.classList.toggle("is-on", player.repeat !== "off");
    btn.setAttribute("aria-label", t(player.repeat === "off" ? "player.repeatOff" : player.repeat === "all" ? "player.repeatAll" : "player.repeatOne"));
  });
  syncNowPlayingProgress();
  syncNpsVolumeIcon();
  syncYouTubeSlot();
  if (artChanged) {
    applyNpsTheme(NPS_FALLBACK_THEME);
    applyNpsBackground("");
    if (track) {
      resolveTrackCoverUrl(track).then(async (url) => {
        const current = currentTrack();
        if ((current?.id || null) !== trackId) return;
        applyNpsArtwork(current, url);
        applyNpsBackground(url);
        if (url) {
          const palette = await extractPaletteFromImageUrl(url);
          const current2 = currentTrack();
          if ((current2?.id || null) !== trackId) return;
          if (palette) applyNpsTheme(palette);
        }
      }).catch(() => {});
    }
  }
}

function syncNpsVolumeIcon() {
  const btn = document.querySelector('#nps-volume-btn');
  if (!btn) return;
  const muted = Number(player.volume ?? 0) <= 0.001;
  btn.classList.toggle('is-muted', muted);
  btn.setAttribute('aria-label', muted ? 'Activar sonido' : 'Silenciar');
}

function syncNowPlayingProgress() {
  if (!nowPlayingScreen) return;
  const duration = player.duration || 0;
  const current = player.currentTime || 0;
  const seek = document.querySelector("#nps-seek");
  const ct = document.querySelector("#nps-current-time");
  const dur = document.querySelector("#nps-duration");
  if (ct) ct.textContent = formatTime(current);
  if (dur) dur.textContent = formatTime(duration);
  const ratio = duration ? Math.max(0, Math.min(1, current / duration)) : 0;
  if (seek && document.activeElement !== seek) seek.value = duration ? String(Math.round(ratio * 1000)) : "0";
  if (seek) {
    const pct = (ratio * 100).toFixed(2);
    seek.style.background = `linear-gradient(90deg, var(--nps-accent, #4f8fe6) 0%, color-mix(in srgb, var(--nps-accent, #4f8fe6) 72%, #fff) ${pct}%, rgba(255,255,255,.18) ${pct}%)`;
  }
}

function syncYouTubeSlot() {
  const slot = document.querySelector("#nps-youtube-slot");
  const host = document.querySelector("#nps-youtube-host");
  const floatingHost = document.querySelector("#youtube-player-host");
  const modal = document.querySelector("#youtube-player-modal");
  const track = currentTrack();
  const isYT = Boolean(track && (track.origin === "youtube" || track.youtubeId || track.format === "youtube"));
  if (!slot || !host || !floatingHost) return;
  if (isNowPlayingOpen() && isYT) {
    slot.hidden = false;
    if (floatingHost.parentElement !== host) host.appendChild(floatingHost);
    if (modal) modal.hidden = true; // avoid duplicate visual; host moved inside screen
  } else {
    slot.hidden = true;
    // move host back to modal container if needed
    const dialog = modal?.querySelector('.youtube-modal-dialog');
    if (dialog && floatingHost.parentElement !== dialog) {
      // keep note paragraph at end; insert host before note
      const note = dialog.querySelector('p');
      if (note) dialog.insertBefore(floatingHost, note);
      else dialog.appendChild(floatingHost);
    }
    // modal visibility is controlled by youtube playback logic (show on play)
    if (modal && isYT && youtubeEmbedPlayer) modal.hidden = false;
    if (modal && !isYT) modal.hidden = true;
  }
}

function openNowPlayingScreen() {
  if (!nowPlayingScreen) return;
  nowPlayingScreen.hidden = false;
  document.body.style.overflow = "hidden";
  syncNowPlayingScreen();
  renderNpsDrawer();
}

function closeNowPlayingScreen() {
  if (!nowPlayingScreen) return;
  nowPlayingScreen.hidden = true;
  document.body.style.overflow = "";
  closeNpsDrawer();
  syncYouTubeSlot();
}

function openNpsDrawer(mode) {
  npsDrawerMode = mode;
  if (!npsDrawer) return;
  npsDrawer.hidden = false;
  renderNpsDrawer();
}

function closeNpsDrawer() {
  npsDrawerMode = null;
  if (npsDrawer) npsDrawer.hidden = true;
}

function renderNpsDrawer() {
  if (!npsDrawer || npsDrawer.hidden || !npsDrawerMode) return;
  if (npsDrawerMode === "queue") {
    npsDrawerTitle.textContent = t("context.yourQueue");
    const items = player.queue.map((id, index) => ({ track: getSong(id), index })).filter(item => item.track);
    npsDrawerContent.innerHTML = items.length ? items.map(({ track, index }) => `<div class="queue-item ${track.id === player.currentTrack?.id ? 'is-current' : ''}">
      <div class="cover">${escapeHtml((track.title || '♫').slice(0, 1).toUpperCase())}</div>
      <button class="queue-track-button" data-action="play-queue-index" data-index="${index}" aria-label="${escapeHtml(t("queue.playAria", { title: track.title }))}"><strong>${escapeHtml(track.title)}</strong><span>${escapeHtml(track.artist || '')}</span></button>
      <span class="queue-item-tools"><button class="icon-button" data-action="move-queue" data-direction="-1" data-index="${index}" aria-label="${t("queue.moveUp")}">↑</button><button class="icon-button" data-action="move-queue" data-direction="1" data-index="${index}" aria-label="${t("queue.moveDown")}">↓</button><button class="icon-button" data-action="remove-queue" data-index="${index}" aria-label="${t("queue.remove")}">×</button></span>
    </div>`).join("") : `<div class="nps-empty">${t("queue.empty")}</div>`;
  } else if (npsDrawerMode === "lyrics") {
    npsDrawerTitle.textContent = "Letras";
    renderNpsLyrics();
  }
}

async function renderNpsLyrics() {
  const track = currentTrack();
  if (!npsDrawerContent) return;
  if (!track) { npsDrawerContent.innerHTML = `<div class="nps-empty">Reproduce una canción para ver letras.</div>`; return; }
  npsDrawerContent.innerHTML = `<div class="nps-empty">Buscando letras…</div>`;
  try {
    const result = await library.api.searchLyrics([track.title, track.artist].filter(Boolean).join(" ").trim(), { limit: 5 });
    const items = Array.isArray(result.items) ? result.items : [];
    if (!items.length) { npsDrawerContent.innerHTML = `<div class="nps-empty">No se encontraron letras para esta canción.</div>`; return; }
    const first = items[0];
    const detail = await library.api.getLyrics(first.id);
    const plain = String(detail.plainLyrics || "").trim();
    const synced = String(detail.syncedLyrics || "").trim();
    const text = plain || synced.replace(/\[[^\]]+\]/g, '').trim();
    npsDrawerContent.innerHTML = text
      ? `<div class="lyrics-body"><p class="lyrics-plain">${escapeHtml(text).replace(/\n/g,'<br>')}</p></div>`
      : `<div class="nps-empty">La letra está disponible pero vacía.</div>`;
  } catch (error) {
    npsDrawerContent.innerHTML = `<div class="nps-empty">${escapeHtml(error?.message || 'No se pudo cargar la letra.')}</div>`;
  }
}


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
      // Solo PLAYING/BUFFERING cuentan como "reproduciendo" real.
      // UNSTARTED/CUED/PAUSED/ENDED no se consideran reproduciendo para evitar
      // estado falso cuando el autoplay se bloquea o el vídeo aún no arranca.
      if (state === YT.PlayerState.PLAYING || state === YT.PlayerState.BUFFERING) return false;
      if (state === YT.PlayerState.PAUSED || state === YT.PlayerState.ENDED || state === YT.PlayerState.CUED) return true;
      return true;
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
      try { instance.playVideo?.(); } catch { /* ignore */ }
    },
    pause() {
      intent = "pause";
      try { instance.pauseVideo?.(); } catch { /* ignore */ }
    },
    seekTo(seconds) {
      try { instance.seekTo?.(Math.max(0, Number(seconds) || 0), true); } catch { /* ignore */ }
    },
    /** La API de YouTube usa 0-100; la barra usa 0-1. */
    setVolume(value) {
      try { instance.setVolume?.(Math.round(Math.max(0, Math.min(1, Number(value) || 0)) * 100)); } catch { /* ignore */ }
    },
    /** Ajusta la intención cuando YouTube cambia de estado por su cuenta. */
    syncState(state) {
      if (state === YT.PlayerState.PLAYING || state === YT.PlayerState.BUFFERING) intent = "play";
      else if (state === YT.PlayerState.PAUSED || state === YT.PlayerState.ENDED || state === YT.PlayerState.CUED) intent = "pause";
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

let youtubePrepareToken = 0;

function waitForYouTubeState(playerInstance, token, timeoutMs = 6000) {
  return new Promise(resolve => {
    let settled = false;
    const finish = () => {
      if (settled) return;
      settled = true;
      clearTimeout(timer);
      try { playerInstance?.removeEventListener?.("onStateChange", handler); } catch { /* sin oyente */ }
      resolve();
    };
    const timer = setTimeout(finish, timeoutMs);
    const handler = event => {
      if (token !== youtubePrepareToken) { finish(); return; }
      const state = event?.data;
      if ([YT.PlayerState.PLAYING, YT.PlayerState.PAUSED, YT.PlayerState.BUFFERING, YT.PlayerState.CUED].includes(state)) {
        finish();
      }
    };
    try { playerInstance?.addEventListener?.("onStateChange", handler); } catch { /* sin API de eventos */ }
    try {
      const current = playerInstance?.getPlayerState?.();
      if ([YT.PlayerState.PLAYING, YT.PlayerState.PAUSED, YT.PlayerState.BUFFERING, YT.PlayerState.CUED].includes(current)) {
        finish();
      }
    } catch { /* ignore */ }
  });
}

/**
 * Carga el reproductor de YouTube para el vídeo indicado (o lo reutiliza si ya
 * está cargado) y devuelve el adaptador que usa la barra de reproducción.
 * @param {{youtubeId: string}} track
 */
async function prepareYouTubeEmbed(track) {
  const videoId = youtubeVideoIdFrom(track?.youtubeId || track?.id);
  if (!videoId) throw new Error(t("error.videoIdInvalid"));

  const token = ++youtubePrepareToken;
  await ensureYouTubeIframeAPI();
  if (token !== youtubePrepareToken) {
    if (youtubeEmbedPlayer && youtubeLoadedVideoId) return createYouTubeAdapter(youtubeEmbedPlayer, youtubeLoadedVideoId);
    throw new Error(t("error.videoIdInvalid"));
  }
  showYouTubePanel(true);

  if (youtubeEmbedPlayer && youtubeLoadedVideoId === videoId) {
    // Reutilizar iframe sin forzar playVideo() aquí: el llamador decide
    // (playExternal/toggle) para evitar arranques prematuros o duplicados.
    return createYouTubeAdapter(youtubeEmbedPlayer, videoId);
  }

  if (youtubeEmbedPlayer && typeof youtubeEmbedPlayer.loadVideoById === "function") {
    youtubeLoadedVideoId = videoId;
    try {
      youtubeEmbedPlayer.loadVideoById({ videoId, startSeconds: 0 });
    } catch {
      youtubeEmbedPlayer.loadVideoById(videoId);
    }
    // Esperar un estado real (playing/buffering/paused/cued) para no marcar
    // reproducción antes de que YouTube procese el cambio de vídeo.
    await waitForYouTubeState(youtubeEmbedPlayer, token);
    if (token !== youtubePrepareToken) {
      if (youtubeEmbedPlayer && youtubeLoadedVideoId) return createYouTubeAdapter(youtubeEmbedPlayer, youtubeLoadedVideoId);
      throw new Error(t("error.videoIdInvalid"));
    }
    return createYouTubeAdapter(youtubeEmbedPlayer, videoId);
  }

  const host = document.querySelector("#youtube-player-host");
  host.innerHTML = '<div id="youtube-player-frame"></div>';
  const instance = await new Promise((resolve, reject) => {
    let settled = false;
    const fail = () => {
      if (settled) return;
      settled = true;
      reject(new Error(t("error.embedBlocked")));
    };
    const playerInstance = new YT.Player("youtube-player-frame", {
      width: "100%",
      height: "100%",
      videoId,
      playerVars: { autoplay: 1, playsinline: 1, rel: 0, origin: window.location.origin },
      events: {
        onReady: () => {
          if (settled) return;
          settled = true;
          resolve(playerInstance);
        },
        onError: fail
      }
    });
  });
  if (token !== youtubePrepareToken) {
    try { instance.destroy?.(); } catch { /* petición vieja */ }
    if (youtubeEmbedPlayer && youtubeLoadedVideoId) return createYouTubeAdapter(youtubeEmbedPlayer, youtubeLoadedVideoId);
    throw new Error(t("error.videoIdInvalid"));
  }
  youtubeEmbedPlayer = instance;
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
  if (!videoId) throw new Error(t("error.videoIdInvalid"));

  // No se guarda automáticamente al reproducir: buscar/reproducir no debe
  // contaminar Biblioteca/Álbumes/Subidas. La persistencia ocurre solo en
  // acciones explícitas (favorito/playlist) vía resolveLibraryTrack().
  const saved = registerYouTubeTrack(buildYouTubeTrack(videoId, {
    title: track.title,
    artist: track.artist,
    duration: track.duration || 0,
    favorite: Boolean(track.favorite)
  }));

  const playlist = sourceTracks.map(item => {
    const itemVideoId = youtubeVideoIdFrom(item?.youtubeId || item?.id);
    return itemVideoId === videoId ? saved : item;
  });
  return player.playExternal(saved, playlist);
}

/** Punto de entrada de los resultados de YouTube (`data-play-youtube`). */
async function playYouTubeVideo(videoId) {
  const id = youtubeVideoIdFrom(videoId);
  if (!id) { notify(t("notify.invalidYoutubeUrl"), { force: true }); return; }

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
  const started = await playYouTubeTrack(track, queue);
  if (started === false) return;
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
  // Si el host fue movido a la pantalla de reproducción, devolverlo al modal.
  const dialog = modal?.querySelector('.youtube-modal-dialog');
  if (host && dialog && host.parentElement !== dialog) {
    const note = dialog.querySelector('p');
    if (note) dialog.insertBefore(host, note); else dialog.appendChild(host);
  }
  if (host) host.innerHTML = '<div id="youtube-player-frame"></div>';
  syncNowPlayingScreen();
}

function renderPlaylists() {
  if (selectedPlaylistId) {
    const playlist = playlists.find(item => item.id === selectedPlaylistId);
    if (!playlist) selectedPlaylistId = "";
    else {
      const tracks = playlist.songIds.map(getSong).filter(Boolean);
      return `<div class="playlist-row"><div><span class="eyebrow">PLAYLIST</span><h2>${escapeHtml(playlist.name)}</h2></div>
        <div class="track-actions"><button class="button button-secondary" data-action="rename-playlist" data-playlist-id="${escapeHtml(playlist.id)}">${t("playlist.rename")}</button>
        <button class="button button-secondary" data-action="open-playlist-songs" data-playlist-id="${escapeHtml(playlist.id)}">＋ ${t("playlist.addTo")}</button>
        <button class="button button-secondary" data-action="delete-playlist" data-playlist-id="${escapeHtml(playlist.id)}">${t("playlist.delete")}</button>
        <button class="button button-primary" data-action="play-playlist" data-playlist-id="${escapeHtml(playlist.id)}">▶ ${t("player.play")}</button></div></div>
        ${tracks.length ? `<div class="track-list">${tracks.map(track => TrackCard(track, { favorite: Boolean(track.favorite), currentId: player.currentTrack?.id || "", playlistId: playlist.id })).join("")}</div>` :
          emptyState(t("playlist.emptyTitle"), t("playlist.emptyText"))}`;
    }
  }
  return `<div class="toolbar"><button class="button button-primary" data-action="create-playlist">＋ ${t("playlists.create")}</button></div>
    ${playlists.length ? renderPlaylistCards(playlists) : emptyState(t("playlists.firstTitle"), t("playlists.firstText"), `<button class="button button-primary" data-action="create-playlist">＋ ${t("playlists.create")}</button>`)}`;
}

function renderAlbums() {
  const albums = new Map();
  for (const song of librarySongs()) {
    const name = song.album || t("common.noAlbum");
    if (!albums.has(name)) albums.set(name, []);
    albums.get(name).push(song);
  }
  if (selectedAlbum && albums.has(selectedAlbum)) {
    const tracks = albums.get(selectedAlbum);
    return `<div class="playlist-row"><div><span class="eyebrow">${t("albums.albumEyebrow")} · ${tracks.length} ${t("common.songs").toUpperCase()}</span><h2>${escapeHtml(selectedAlbum)}</h2></div>
      <button class="button button-primary" data-action="play-album" data-album="${escapeHtml(selectedAlbum)}">▶ ${t("albums.playAlbum")}</button></div>${songList(tracks)}`;
  }
  if (!albums.size) return emptyState(t("albums.emptyTitle"), t("albums.emptyText"));
  return `<div class="album-grid">${[...albums.entries()].map(([name, tracks]) => albumTile(name, tracks)).join("")}</div>`;
}

function renderSettings() {
  const collection = librarySongs();
  const size = collection.reduce((total, song) => total + (Number(song.size) || 0), 0);
  const sizeLabel = size > 1024 * 1024 ? `${(size / 1024 / 1024).toFixed(1)} MB` : size ? `${Math.round(size / 1024)} KB` : "0 B";
  const auth = {
    authenticated: library.isAccount(),
    user: library.getUser(),
    localCount: localSongCount
  };
  return SettingsPanel(settingsCategory, themeService.preferences, { count: collection.length, size: sizeLabel }, auth);
}

function renderPage(route = router.route) {
  const [kickerKey, titleKey, subtitleKey] = pageInfo[route] || pageInfo["/"];
  const kicker = t(kickerKey);
  const title = t(titleKey);
  const description = t(subtitleKey);
  document.title = `${title} · Sakai-Sound`;
  document.querySelectorAll("[data-route]").forEach(link => link.classList.toggle("is-active", link.dataset.route === route));
  let content = "";
  if (route === "/") content = renderHome();
  else if (["/library", "/favorites", "/history", "/explore", "/uploads"].includes(route)) content = renderLibrary(route);
  else if (route === "/playlists") content = renderPlaylists();
  else if (route === "/albums") content = renderAlbums();
  else if (route === "/settings") content = renderSettings();
  else if (route === "/discover") {
    const collection = librarySongs();
    content = collection.length ? `<section class="hero"><div class="hero-copy"><span class="eyebrow">${t("discover.heroEyebrow")}</span><h2>${t("discover.heroTitle")}</h2><p>${t("discover.heroText")}</p><a class="button button-primary" href="#/library">${t("discover.exploreLibrary")}</a></div></section>${songList(sortedSongs(collection).slice(0, 6))}` :
      emptyState(t("discover.emptyTitle"), t("discover.emptyText"), `<button class="button button-primary" data-action="import">${t("common.importMusic")}</button>`);
  }
  page.innerHTML = `<div class="page-kicker">${kicker}</div><h1 class="page-title">${title}</h1><p class="page-description">${description}</p>${content}`;
  if (route === "/settings") applyCurrentPlaybackPreferences();
  const exploreInput = document.querySelector("#explore-filter");
  if (exploreInput) exploreInput.focus({ preventScroll: true });
  syncNowPlayingScreen();
}

/**
 * Aplica el idioma guardado (`ui.language`) a todo el cascarón y refresca los
 * textos dinámicos que no llevan `data-i18n` (botón de play/pausa, repetir,
 * título por defecto del reproductor), sin tocar la canción en curso.
 */
function applyLanguagePreference() {
  setLanguage(themeService.get("ui.language", "es"));
  applyI18n();
  updateShell();

  const playButton = document.querySelector(".play-button");
  if (playButton) {
    playButton.setAttribute("aria-label", player.paused ? t("player.play") : t("player.pause"));
  }
  const repeatButton = document.querySelector('[data-action="repeat"]');
  if (repeatButton) {
    repeatButton.setAttribute("aria-label", t(player.repeat === "off" ? "player.repeatOff" : player.repeat === "all" ? "player.repeatAll" : "player.repeatOne"));
  }
  if (!player.currentTrack) {
    const title = document.querySelector("#player-title");
    const artist = document.querySelector("#player-artist");
    if (title) title.textContent = t("player.chooseSong");
    if (artist) artist.textContent = t("player.yourLocalLibrary");
  }
  renderQueue();
}

const PLAYBACK_STORAGE_KEY = "sakai-sound:playback-state";
let lastPlaybackStateSave = 0;

function clearSavedPlaybackState() {
  try {
    localStorage.removeItem(PLAYBACK_STORAGE_KEY);
  } catch {
    // Sin localStorage disponible: no hay nada que limpiar.
  }
}

/**
 * Guarda en localStorage la secuencia de reproducción (pista, cola, posición
 * y modo) para que al recargar la página la barra recupere la canción en el
 * mismo punto. Los guardados por tiempo se limitan a uno cada 2 s.
 */
function savePlaybackState(force = false) {
  const now = Date.now();
  if (!force && now - lastPlaybackStateSave < 2000) return;
  lastPlaybackStateSave = now;

  try {
    if (!player.currentTrack || !getSong(player.currentTrack.id)) {
      clearSavedPlaybackState();
      return;
    }
    localStorage.setItem(PLAYBACK_STORAGE_KEY, JSON.stringify({
      trackId: player.currentTrack.id,
      queue: [...player.queue],
      position: Number(player.currentTime) || 0,
      paused: Boolean(player.paused),
      shuffle: Boolean(player.shuffle),
      repeat: player.repeat,
      autoAdvance: Boolean(player.autoAdvance),
      queueBehavior: player.queueBehavior,
      savedAt: now
    }));
  } catch {
    // localStorage no disponible (modo privado/cuota): se sigue sin persistir.
  }
}

/**
 * Restaura la secuencia guardada (si la pista sigue en la biblioteca). No
 * crea historial: la reproducción continúa donde quedó, en pausa salvo que
 * el navegador permita reanudarla automáticamente.
 */
async function restorePlaybackState() {
  let saved = null;
  try {
    saved = JSON.parse(localStorage.getItem(PLAYBACK_STORAGE_KEY) || "null");
  } catch {
    saved = null;
  }
  if (!saved?.trackId) return;

  const track = getSong(saved.trackId);
  if (!track) {
    clearSavedPlaybackState();
    return;
  }

  const queueTracks = (Array.isArray(saved.queue) ? saved.queue : []).map(getSong).filter(Boolean);
  if (!queueTracks.some(item => item.id === track.id)) queueTracks.unshift(track);

  if (["off", "all", "one"].includes(saved.repeat)) player.repeat = saved.repeat;
  if (["keep", "clear"].includes(saved.queueBehavior)) player.queueBehavior = saved.queueBehavior;
  if (typeof saved.autoAdvance === "boolean") player.autoAdvance = saved.autoAdvance;
  if (typeof saved.shuffle === "boolean") player.shuffle = saved.shuffle;

  const shuffleButton = document.querySelector('[data-action="shuffle"]');
  if (shuffleButton) shuffleButton.classList.toggle("is-on", player.shuffle);
  const repeatButton = document.querySelector('[data-action="repeat"]');
  if (repeatButton) {
    repeatButton.classList.toggle("is-on", player.repeat !== "off");
    repeatButton.setAttribute("aria-label", t(player.repeat === "off" ? "player.repeatOff" : player.repeat === "all" ? "player.repeatAll" : "player.repeatOne"));
  }

  try {
    await player.restore(track, {
      queueTracks,
      position: Number(saved.position) || 0,
      playing: saved.paused === false
    });
  } catch (error) {
    console.warn("[Sakai-Sound] No se pudo restaurar la reproducción guardada.", error);
  }
}

function applyCurrentPlaybackPreferences() {
  player.autoAdvance = themeService.get("playback.autoAdvance", true);
  player.shuffle = themeService.get("playback.shuffleDefault", false);
  player.queueBehavior = themeService.get("playback.queueBehavior", "keep");
  player.setVolume(themeService.get("playback.volume", 0.8));
  const shuffleButton = document.querySelector('[data-action="shuffle"]');
  if (shuffleButton) shuffleButton.classList.toggle("is-on", player.shuffle);
  const volumeValue = String(themeService.get("playback.volume", 0.8));
  const volumeInput = document.querySelector("#volume");
  if (volumeInput) volumeInput.value = volumeValue;
  const npsVolume = document.querySelector("#nps-volume");
  if (npsVolume) npsVolume.value = volumeValue;
}

async function refreshData() {
  const names = [t("refresh.warningLibrary"), t("refresh.warningPlaylists"), t("refresh.warningHistory")];
  const results = await Promise.allSettled([
    // "all" mantiene el pool de resolución (favoritos/historial/playlists),
    // pero las vistas Biblioteca/Álbumes/Subidas se filtran por origen.
    library.getSongs("all"), library.getPlaylists(), library.getHistory()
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
    warnings.push(t("refresh.warningLocalStorage"));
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
    avatar.title = library.isAccount() && user ? t("shell.sessionOf", { username: user.username }) : t("shell.guestMode");
    avatar.setAttribute("aria-label", avatar.title);
  }

  if (note) {
    note.innerHTML = `<span class="status-dot"></span> ${library.isAccount() ? t("shell.syncedWithAccount") : t("shell.savedOnDevice")}`;
  }
}

function getTrackFromCard(target) {
  const card = target.closest("[data-track-id]");
  return card ? getSong(card.dataset.trackId) : null;
}

function parseFilename(fileName) {
  const base = fileName.replace(/\.[^.]+$/, "");
  const parts = base.split(/\s+-\s+/, 2);
  return parts.length === 2 ? { artist: parts[0].trim(), title: parts[1].trim() } : { artist: t("common.unknownArtist"), title: base };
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
    notify(t("notify.selectAudio"));
    return;
  }
  let imported = 0;
  const errors = [];

  for (const file of selected) {
    try {
      const details = parseFilename(file.name);
      const duration = await readDuration(file);
      await library.saveSong({
        id: makeId(), title: details.title, artist: details.artist, album: t("common.noAlbum"),
        duration, size: file.size, type: file.type, audio: file, fileName: file.name,
        favorite: false, addedAt: Date.now()
      });
      imported += 1;
    } catch (error) {
      errors.push(`${file.name}: ${error instanceof Error ? error.message : t("error.unknownImport")}`);
    }
  }

  await refreshData();
  renderPage();

  const account = library.isAccount();
  let message = imported === 0
    ? t("import.noFiles")
    : imported === 1
      ? t(account ? "import.oneAccount" : "import.oneLocal")
      : t(account ? "import.manyAccount" : "import.manyLocal", { count: imported });

  if (errors.length) {
    message += ` ${errors.length === 1 ? t("import.oneFailed") : t("import.manyFailed", { count: errors.length })}. ${t("import.firstError", { error: errors[0] })}`;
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
  const title = window.prompt(t("dialog.editTitle"), track.title);
  if (title === null) return;
  const artist = window.prompt(t("dialog.artist"), track.artist);
  if (artist === null) return;
  const album = window.prompt(t("dialog.album"), track.album);
  if (album === null) return;
  await library.saveSong({ ...track, title: title.trim() || t("common.noTitle"), artist: artist.trim() || t("common.unknownArtist"), album: album.trim() || t("common.noAlbum") });
  await refreshData();
  renderPage();
  notify(t("notify.infoUpdated"));
}

async function deleteTrack(track) {
  // Una pista `yt:` aún no está en la base de datos: no hay nada que borrar.
  if (library.isAccount() && String(track.id).startsWith("yt:")) {
    notify(t("notify.videoNotSaved"));
    return;
  }
  const where = library.isAccount() ? t("dialog.fromAccount") : t("dialog.fromLocalLibrary");
  if (!window.confirm(t("dialog.deleteConfirm", { title: track.title, where }))) return;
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
  notify(t("notify.songDeleted"));
}

async function createPlaylist(track = null) {
  const name = window.prompt(t("dialog.newPlaylistName"));
  if (name === null || !name.trim()) return;
  const target = track ? await resolveLibraryTrack(track) : null;
  const playlist = { id: makeId(), name: name.trim(), songIds: target ? [String(target.id)] : [], createdAt: Date.now() };
  const saved = await library.savePlaylist(playlist);
  await refreshData();
  selectedPlaylistId = saved.id;
  router.navigate("/playlists");
  if (track) document.querySelector("#context-panel").classList.remove("is-open");
  notify(track ? t("notify.playlistCreatedWithSong") : t("notify.playlistCreated"));
}

async function renamePlaylist(playlist) {
  const name = window.prompt(t("dialog.renamePlaylist"), playlist.name);
  if (name === null || !name.trim()) return;
  await library.savePlaylist({ ...playlist, name: name.trim() });
  await refreshData();
  renderPage("/playlists");
  notify(t("notify.playlistRenamed"));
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
        <div><strong>${escapeHtml(playlist.name)}</strong><span>${count} ${count === 1 ? t("common.song") : t("common.songs")}</span></div>
        <button class="icon-button ${alreadyAdded ? "is-on" : ""}" data-action="add-track-to-playlist" data-picker="playlists"
          data-playlist-id="${escapeHtml(playlist.id)}" data-track-id="${escapeHtml(track.id)}"
          aria-label="${escapeHtml(alreadyAdded ? t("chooser.alreadyAria", { name: playlist.name }) : t("chooser.addToAria", { name: playlist.name }))}" ${alreadyAdded ? "disabled" : ""}>
          ${alreadyAdded ? "✓" : "＋"}
        </button>
      </div>`;
    }).join("")
    : emptyState(t("chooser.emptyTitle"), t("chooser.emptyText"),
      `<button class="button button-primary" data-action="create-playlist-with-track" data-track-id="${escapeHtml(track.id)}">＋ ${t("playlists.create")}</button>`);

  setContextPanel("playlist-chooser", t("chooser.eyebrow"), t("playlist.addTo"), content);
}

function openPlaylistSongPicker(playlist) {
  const existingIds = new Set((playlist.songIds || []).map(String));
  const availableSongs = songs.filter(track => !existingIds.has(String(track.id)));
  let content = "";

  if (!songs.length) {
    content = emptyState(t("empty.libraryTitle"), t("picker.emptyText"));
  } else if (!availableSongs.length) {
    content = emptyState(t("picker.noMoreTitle"), t("picker.noMoreText"));
  } else {
    content = availableSongs.map(track => `<div class="queue-item" data-track-id="${escapeHtml(track.id)}">
      <div class="cover" aria-hidden="true">${escapeHtml((track.title || "♫").slice(0, 1).toUpperCase())}</div>
      <div><strong>${escapeHtml(track.title || t("common.noTitle"))}</strong><span>${escapeHtml(track.artist || t("common.unknownArtist"))}</span></div>
      <button class="icon-button" data-action="add-track-to-playlist" data-picker="songs"
        data-playlist-id="${escapeHtml(playlist.id)}" data-track-id="${escapeHtml(track.id)}"
        aria-label="${escapeHtml(t("picker.addAria", { title: track.title || t("common.song"), playlist: playlist.name }))}">＋</button>
    </div>`).join("");
  }

  setContextPanel("playlist-songs", t("picker.eyebrow"), t("picker.title"), content);
}

async function addTrackFromPicker(track, playlistId, picker) {
  const playlist = playlists.find(item => String(item.id) === String(playlistId));
  if (!playlist || !track) {
    notify(t("notify.songOrPlaylistNotFound"));
    return;
  }
  // Un vídeo de YouTube necesita su id definitivo antes de entrar a una playlist.
  const target = await resolveLibraryTrack(track);
  if ((playlist.songIds || []).some(id => String(id) === String(target.id))) {
    notify(t("notify.alreadyInPlaylist"));
    return;
  }

  await library.addTrackToPlaylist(playlist, target.id);
  await refreshData();
  renderPage();

  const updatedPlaylist = playlists.find(item => String(item.id) === String(playlistId));
  if (picker === "songs" && updatedPlaylist) openPlaylistSongPicker(updatedPlaylist);
  else openPlaylistChooser(getSong(target.id) || target);
  notify(t("notify.songAddedToPlaylist"));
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
    const started = await playYouTubeTrack(track, list);
    if (started === false) return;
    await startHistorySafe(player.currentTrack || track, listened);
    renderPage();
    renderQueue();
    return;
  }
  // Una pista local cierra el panel de YouTube si estaba abierto.
  if (youtubeEmbedPlayer) closeYouTubePlayer();
  if (!track?.audio && !track?.streamUrl) throw new Error(t("error.audioNotFound"));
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
    notify(error?.message || t("notify.saveVideoError"), { force: true });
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
  if (contextPanelMode === "queue") {
    document.querySelector("#context-panel-eyebrow").textContent = t("context.eyebrow");
    document.querySelector("#context-panel-title").textContent = t("context.yourQueue");
    document.querySelector("#context-panel").setAttribute("aria-label", t("context.panelAria"));
    const content = document.querySelector("#context-content");
    const items = player.queue.map((id, index) => ({ track: getSong(id), index })).filter(item => item.track);
    if (!items.length) {
      content.innerHTML = `<div class="queue-empty">${t("queue.empty")}</div>`;
    } else {
      content.innerHTML = items.map(({ track, index }) => `<div class="queue-item">
        <div class="cover">${escapeHtml(track.title.slice(0, 1).toUpperCase())}</div>
        <button class="queue-track-button" data-action="play-queue-index" data-index="${index}" aria-label="${escapeHtml(t("queue.playAria", { title: track.title }))}"><strong>${escapeHtml(track.title)}</strong><span>${escapeHtml(track.artist)}</span></button>
        <span class="queue-item-tools"><button class="icon-button" data-action="move-queue" data-direction="-1" data-index="${index}" aria-label="${t("queue.moveUp")}">↑</button><button class="icon-button" data-action="move-queue" data-direction="1" data-index="${index}" aria-label="${t("queue.moveDown")}">↓</button>
        <button class="icon-button" data-action="remove-queue" data-index="${index}" aria-label="${t("queue.remove")}">×</button>
        </span>
      </div>`).join("");
    }
  }
  renderNpsDrawer();
}

function showError(error) {
  console.error(error);
  notify(error instanceof Error ? error.message : t("notify.unexpectedError"), { duration: 7000, force: true });
}

async function handleAction(action, target) {
  const track = getTrackFromCard(target) || getSong(target.dataset.trackId);
  if (action === "import") fileInput.click();
  else if (action === "reset-appearance") {
    await themeService.resetAppearance();
    renderPage("/settings");
    notify(t("notify.themeRestored"));
  } else if (action === "clear-history") {
    await library.clear("history");
    await refreshData();
    renderPage("/settings");
    notify(t("notify.historyDeleted"));
  } else if (action === "clear-library") {
    const scope = library.isAccount() ? t("dialog.fromAccount") : t("dialog.fromThisBrowser");
    if (!window.confirm(t("dialog.clearLibraryConfirm", { scope }))) return;
    player.cleanup();
    clearSavedPlaybackState();
    await library.clear("songs");
    await library.clear("playlists");
    await refreshData();
    renderPage("/settings");
    notify(t("notify.libraryDeleted"));
  } else if (action === "clear-local-data") {
    if (!window.confirm(t("dialog.clearLocalConfirm"))) return;
    player.cleanup();
    clearSavedPlaybackState();
    await Promise.all(["songs", "playlists", "history", "settings"].map(store => library.clearLocal(store)));
    await refreshData();
    await themeService.load();
    applyLanguagePreference();
    renderPage("/settings");
    notify(t("notify.localDataDeleted"));
  } else if (action === "logout") {
    player.cleanup();
    await library.logout();
    await themeService.load();
    applyLanguagePreference();
    applyCurrentPlaybackPreferences();
    await refreshData();
    renderPage("/settings");
    notify(t("notify.loggedOutGuest"));
  } else if (action === "migrate-local") {
    const local = await library.getLocalSongs();
    if (!local.length) {
      notify(t("account.noLocalPending"));
      return;
    }
    if (!window.confirm(t("dialog.migrateConfirm", { count: local.length, thing: local.length === 1 ? t("dialog.localSong") : t("dialog.localSongs") }))) return;
    notify(t("notify.migratingLocal"), { duration: 60000 });
    const result = await library.migrateLocal((current, total) => {
      notify(t("notify.migratingProgress", { current, total }), { duration: 60000 });
    });
    await refreshData();
    renderPage("/settings");
    const summary = t("migrate.summary", { migrated: result.migrated.length, skipped: result.skipped.length, failed: result.failed.length });
    let detail = "";

    if (result.failed.length) {
      const failures = result.failed.map(item => ({
        archivo: item.song.fileName || item.song.title || String(item.song.id),
        error: item.error
      }));
      console.error("[Sakai-Sound] Canciones que no se pudieron migrar:", failures);
      detail = t("migrate.firstErrorDetail", { file: failures[0].archivo, error: failures[0].error });
    }

    notify(t("notify.migrationDone", { summary, detail }), { duration: result.failed.length ? 12000 : 5000, force: true });
    if (result.migrated.length && window.confirm(t("dialog.migrationAskDelete", { count: result.migrated.length }))) {
      await library.deleteLocalSongs(result.migrated.map(item => item.localId));
      await refreshData();
      renderPage("/settings");
      notify(t("notify.localCopiesDeleted"));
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
    notify(t("notify.addedToQueue"));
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
    if (playlist && window.confirm(t("dialog.deletePlaylistConfirm", { name: playlist.name }))) {
      await library.deletePlaylist(playlist.id);
      if (selectedPlaylistId === playlist.id) selectedPlaylistId = "";
      await refreshData();
      renderPage("/playlists");
      notify(t("notify.playlistDeleted"));
    }
  } else if (action === "play-playlist") {
    const playlist = playlists.find(item => item.id === target.dataset.playlistId);
    const tracks = playlist ? playlist.songIds.map(getSong).filter(Boolean) : [];
    if (tracks.length) await playTracks(tracks[0], tracks);
    else notify(t("notify.playlistNoSongs"));
  } else if (action === "remove-playlist-track" && track) {
    const playlist = playlists.find(item => item.id === target.dataset.playlistId);
    if (playlist) {
      await library.savePlaylist({ ...playlist, songIds: playlist.songIds.filter(id => id !== track.id) });
      await refreshData();
      renderPage("/playlists");
      notify(t("notify.songRemovedFromPlaylist"));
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
    else notify(t("notify.playSongForPlaylist"));
  } else if (action === "add-track-to-playlist" && track) {
    await addTrackFromPicker(track, target.dataset.playlistId, target.dataset.picker);
  }
  else if (action === "open-album") {
    selectedAlbum = target.dataset.album;
    renderPage("/albums");
  } else if (action === "play-album") {
    const tracks = librarySongs().filter(song => song.album === target.dataset.album);
    if (tracks.length) await playTracks(tracks[0], tracks);
  } else if (action === "toggle-play") player.toggle();
  else if (action === "next") await player.step(1);
  else if (action === "previous") await player.step(-1);
  else if (action === "shuffle") {
    player.shuffle = !player.shuffle;
    target.classList.toggle("is-on", player.shuffle);
    notify(player.shuffle ? t("notify.shuffleOn") : t("notify.shuffleOff"));
  } else if (action === "repeat") {
    player.repeat = player.repeat === "off" ? "all" : player.repeat === "all" ? "one" : "off";
    target.classList.toggle("is-on", player.repeat !== "off");
    target.setAttribute("aria-label", t(player.repeat === "off" ? "player.repeatOff" : player.repeat === "all" ? "player.repeatAll" : "player.repeatOne"));
    notify(t(player.repeat === "off" ? "notify.repeatOff" : player.repeat === "all" ? "notify.repeatAll" : "notify.repeatOne"));
  } else if (action === "toggle-current-favorite" && player.currentTrack) await toggleFavorite(getSong(player.currentTrack.id));
  else if (action === "open-queue") {
    if (isNowPlayingOpen()) {
      openNpsDrawer("queue");
    } else {
      contextPanelMode = "queue";
      renderQueue();
      document.querySelector("#context-panel").classList.add("is-open");
    }
  } else if (action === "close-panel") {
    contextPanelMode = "queue";
    document.querySelector("#context-panel").classList.remove("is-open");
  }
  else if (action === "open-lyrics") {
    if (isNowPlayingOpen()) {
      openNpsDrawer("lyrics");
    } else {
      await openLyricsShortcut();
    }
  } else if (action === "close-now-playing") {
    closeNowPlayingScreen();
  } else if (action === "close-nps-drawer") {
    closeNpsDrawer();
  } else if (action === "toggle-mute") {
    const currentVol = Number(player.volume ?? 1);
    if (currentVol > 0) {
      window.__npsLastVolume = currentVol;
      player.setVolume(0);
    } else {
      player.setVolume(Number(window.__npsLastVolume) > 0 ? Number(window.__npsLastVolume) : 0.8);
    }
    const vol = String(player.volume ?? 0);
    const volumeInput = document.querySelector("#volume");
    if (volumeInput) volumeInput.value = vol;
    const npsVolume = document.querySelector("#nps-volume");
    if (npsVolume) npsVolume.value = vol;
    syncNpsVolumeIcon();
  } else if (action === "open-now-playing-menu") {
    if (npsDrawerMode === "queue") closeNpsDrawer(); else openNpsDrawer("queue");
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
  const nowPlayingTrigger = event.target.closest(".player .now-playing .player-art, .player .now-playing .now-copy");
  if (nowPlayingTrigger && !event.target.closest('[data-action]')) {
    openNowPlayingScreen();
    return;
  }
  const youtubeButton = event.target.closest("[data-play-youtube]");
  if (youtubeButton) { playYouTubeVideo(youtubeButton.dataset.playYoutube); return; }
  const lyricsButton = event.target.closest("[data-show-lyrics]");
  if (lyricsButton) { showLrclibLyrics(lyricsButton.dataset.showLyrics); return; }
  if (event.target.closest("[data-close-lyrics]")) { selectedLyrics = null; renderPage("/explore"); return; }
  if (event.target.closest("[data-close-youtube]")) { closeYouTubePlayer(); return; }
  const accountButton = event.target.closest('[data-action="open-account"]');
  if (accountButton) {
    settingsCategory = "account";
    router.navigate("/settings");
    return;
  }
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

function runGlobalSearch(rawValue) {
  searchTerm = String(rawValue ?? "").trim();
  if (searchTerm.length < 2) {
    notify(t("notify.searchMinChars"));
    return;
  }
  const globalInput = document.querySelector("#global-search");
  if (globalInput && globalInput.value !== searchTerm) globalInput.value = searchTerm;
  router.navigate("/explore");
  searchYouTube(searchTerm);
}

document.querySelector("#search-form").addEventListener("submit", event => {
  event.preventDefault();
  runGlobalSearch(document.querySelector("#global-search").value);
});

document.addEventListener("submit", event => {
  if (event.target.id !== "explore-search-form") return;
  event.preventDefault();
  runGlobalSearch(document.querySelector("#explore-filter")?.value ?? "");
});

async function applySessionChange(message) {
  const warnings = [];

  try {
    await themeService.load();
  } catch (error) {
    warnings.push(t("refresh.warningPreferences"));
    console.warn("[Sakai-Sound] La sesión está activa, pero no se pudieron cargar las preferencias.", error);
  }

  applyLanguagePreference();
  applyCurrentPlaybackPreferences();
  warnings.push(...await refreshData());
  renderPage(router.route);

  notify(warnings.length
    ? `${message} ${t("session.warningsSuffix", { list: [...new Set(warnings)].join(", ") })}`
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
        ? t("session.welcomeCreated", { username: user.username })
        : t("session.welcomeBack", { username: user.username })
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
    // Barra secundaria = segunda representación de la búsqueda principal:
    // filtra la biblioteca al escribir y busca completa al enviar (submit).
    searchTerm = event.target.value.trim();
    const query = searchTerm.toLocaleLowerCase();
    const result = librarySongs().filter(song => `${song.title} ${song.artist} ${song.album}`.toLocaleLowerCase().includes(query));
    document.querySelector("#library-results").innerHTML = result.length ? songList(result) : emptyState(t("empty.localNoMatchTitle"), t("empty.localNoMatchText"));
  }
  if (event.target.id === "library-filter") {
    const query = event.target.value.toLocaleLowerCase();
    const result = sortedSongs(librarySongs()).filter(song => `${song.title} ${song.artist} ${song.album}`.toLocaleLowerCase().includes(query));
    document.querySelector("#library-results").innerHTML = result.length ? songList(result, { showDelete: true }) : emptyState(t("empty.noResultsTitle"), t("empty.noResultsText"));
  }
  if (event.target.id === "volume" || event.target.id === "nps-volume") {
    player.setVolume(event.target.value);
    const otherId = event.target.id === "volume" ? "nps-volume" : "volume";
    const other = document.getElementById(otherId);
    if (other && other.value !== event.target.value) other.value = event.target.value;
    syncNpsVolumeIcon();
  }
  if (event.target.id === "seek" || event.target.id === "nps-seek") {
    const ratio = Math.max(0, Math.min(1, Number(event.target.value) / 1000));
    player.seek(ratio);
    if (event.target.id === "nps-seek") {
      const pct = (ratio * 100).toFixed(2);
      event.target.style.background = `linear-gradient(90deg, var(--nps-accent, #4f8fe6) 0%, color-mix(in srgb, var(--nps-accent, #4f8fe6) 72%, #fff) ${pct}%, rgba(255,255,255,.18) ${pct}%)`;
    }
  }
});

document.addEventListener("change", event => {
  if (event.target === fileInput) {
    importFiles(event.target.files).catch(showError);
    fileInput.value = "";
  }
  if (event.target.id === "library-sort") {
    const list = [...librarySongs()];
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
      if (key === "ui.language") {
        applyLanguagePreference();
        renderPage();
        renderQueue();
        notify(t("notify.languageChanged"));
      } else if (key === "theme" || key === "density") renderPage("/settings");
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
  closeNowPlayingScreen();
  renderPage(event.detail);
  document.querySelector("#main-content").scrollTop = 0;
});

// El gestor de reproducción monta el iframe de YouTube bajo demanda: al
// reproducir un vídeo, al cambiar de pista y al reanudar tras cerrar el panel.
player.attachExternal = async track => {
  const requestedId = youtubeVideoIdFrom(track?.youtubeId || track?.id);
  const adapter = await prepareYouTubeEmbed(track);
  // Si durante la carga el usuario cambió de pista, no pisar el externo nuevo.
  const currentId = youtubeVideoIdFrom(player.currentTrack?.youtubeId || player.currentTrack?.id);
  if (requestedId && currentId && requestedId !== currentId) return adapter;
  player.setExternal(adapter);
  return adapter;
};

player.addEventListener("track", event => {
  const track = event.detail;
  document.querySelector("#player-title").textContent = track.title;
  document.querySelector("#player-artist").textContent = track.artist;
  document.querySelector("#player-art").textContent = (track.title || "♫").slice(0, 1).toUpperCase();
  document.querySelector(".play-button").textContent = "Ⅱ";
  document.querySelector(".play-button").setAttribute("aria-label", t("player.pause"));
  syncNowPlayingScreen();
});
player.addEventListener("state", () => {
  const playing = !player.paused;
  document.querySelector(".play-button").textContent = playing ? "Ⅱ" : "▶";
  document.querySelector(".play-button").setAttribute("aria-label", playing ? t("player.pause") : t("player.play"));
  syncNowPlayingScreen();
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
  syncNowPlayingProgress();
});
// YouTube solo reporta la duración cuando el iframe la conoce.
// Se actualiza en memoria; NO se persiste automáticamente (evita contaminar
// Biblioteca/Álbumes/Subidas). La persistencia ocurre solo en acciones explícitas.
const youtubeDurationKnown = new Set();
player.addEventListener("time", () => {
  const track = player.currentTrack;
  if (!track?.youtubeId || youtubeDurationKnown.has(track.youtubeId)) return;
  const duration = Math.round(player.duration || 0);
  if (duration <= 0) return;
  youtubeDurationKnown.add(track.youtubeId);
  if (Number(track.duration) > 0) return;
  track.duration = duration;
});

player.addEventListener("queue", () => {
  renderQueue();
  renderNpsDrawer();
  savePlaybackState(true);
});
// Persistencia de la secuencia para sobrevivir a recargas de página.
player.addEventListener("track", () => savePlaybackState(true));
player.addEventListener("state", () => savePlaybackState(true));
player.addEventListener("time", () => savePlaybackState());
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

window.addEventListener("beforeunload", () => {
  savePlaybackState(true);
  player.cleanup();
});
document.addEventListener("visibilitychange", () => {
  if (document.visibilityState === "hidden") savePlaybackState(true);
});

async function init() {
  await library.open();
  await refreshData();
  await themeService.load();
  applyLanguagePreference();
  applyCurrentPlaybackPreferences();
  await restorePlaybackState();
  renderPage();
  renderQueue();
}

init().catch(showError);
