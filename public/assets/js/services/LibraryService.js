import { ApiClient } from "./ApiClient.js?v=16";

const DATABASE = "sakai-sound-local";
const VERSION = 2;
const REMOTE_ID = /^\d+$/;

function makeId() {
  return window.crypto?.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

function requestResult(request) {
  return new Promise((resolve, reject) => {
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error || new Error("No se pudo acceder al almacenamiento local."));
  });
}

function transactionDone(transaction) {
  return new Promise((resolve, reject) => {
    transaction.oncomplete = resolve;
    transaction.onerror = () => reject(transaction.error || new Error("Falló una operación de almacenamiento."));
    transaction.onabort = () => reject(transaction.error || new Error("La operación de almacenamiento fue cancelada."));
  });
}

function extensionFor(type, fallback = "mp3") {
  const normalized = String(type || "").toLowerCase();
  if (normalized.includes("mpeg") || normalized.includes("mp3")) return "mp3";
  if (normalized.includes("wav")) return "wav";
  if (normalized.includes("flac")) return "flac";
  if (normalized.includes("ogg") || normalized.includes("vorbis") || normalized.includes("opus")) return "ogg";
  if (normalized.includes("mp4") || normalized.includes("m4a")) return "m4a";
  if (normalized.includes("aac")) return "aac";
  return fallback;
}

async function sha256Hex(blob) {
  if (!blob || !window.crypto?.subtle) return "";
  try {
    const buffer = await blob.arrayBuffer();
    const digest = await crypto.subtle.digest("SHA-256", buffer);
    return [...new Uint8Array(digest)].map(byte => byte.toString(16).padStart(2, "0")).join("");
  } catch {
    return "";
  }
}

/**
 * Recupera el audio de una canción local como Blob. Las versiones anteriores de
 * la biblioteca pudieron guardarlo como File/Blob, ArrayBuffer, vista tipada o
 * data URL; migrarlas no debe depender de cuál de esas formas se usó.
 */
async function audioBlobFrom(song) {
  const raw = song?.audio ?? song?.blob ?? song?.file ?? song?.data ?? null;
  const type = song?.type || "";

  if (raw instanceof Blob) return raw;
  if (raw instanceof ArrayBuffer) return new Blob([raw], { type });
  if (ArrayBuffer.isView(raw)) return new Blob([raw], { type });

  if (typeof raw === "string" && raw.startsWith("data:")) {
    const response = await fetch(raw);
    return response.blob();
  }

  return null;
}

export class LibraryService {
  constructor(api = new ApiClient()) {
    this.database = null;
    this.api = api;
    this.mode = "guest";
    this.user = null;
    this.remoteSettings = {};
    this.uploadLimits = null;
    this.lastHistoryId = null;
    this.settingsTimer = null;
  }

  store(storeName) {
    return storeName === "history" ? "historyEvents" : storeName;
  }

  async open() {
    if (!("indexedDB" in window)) throw new Error("Este navegador no dispone de IndexedDB para guardar la biblioteca.");

    this.database = await new Promise((resolve, reject) => {
      const request = indexedDB.open(DATABASE, VERSION);

      request.onupgradeneeded = () => {
        const db = request.result;
        const tx = request.transaction;

        if (!db.objectStoreNames.contains("songs")) db.createObjectStore("songs", { keyPath: "id" });
        if (!db.objectStoreNames.contains("playlists")) db.createObjectStore("playlists", { keyPath: "id" });
        if (!db.objectStoreNames.contains("settings")) db.createObjectStore("settings", { keyPath: "key" });

        // El historial antiguo tenía una fila por canción (keyPath songId).
        // La versión 2 guarda eventos independientes con su propia clave.
        const events = db.objectStoreNames.contains("historyEvents")
          ? tx.objectStore("historyEvents")
          : db.createObjectStore("historyEvents", { keyPath: "id" });

        if (db.objectStoreNames.contains("history")) {
          const legacy = tx.objectStore("history");
          const read = legacy.getAll();

          read.onsuccess = () => {
            for (const row of read.result || []) {
              events.put({
                id: makeId(),
                songId: row.songId,
                playedAt: row.playedAt || Date.now(),
                seconds: Number(row.seconds) || 0
              });
            }

            db.deleteObjectStore("history");
          };
        }
      };

      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error || new Error("No se pudo abrir la biblioteca local."));
      request.onblocked = () => reject(new Error("Cierra otras pestañas de Sakai-Sound para actualizar el almacenamiento."));
    });

    await this.refreshSession();

    return this;
  }

  isAccount() {
    return this.mode === "account";
  }

  getUser() {
    return this.user;
  }

  getMode() {
    return this.mode;
  }

  async refreshSession() {
    try {
      const session = await this.api.me();

      if (session?.authenticated && session.user) {
        await this.enterAccount(session.user);
      } else {
        this.enterGuest();
      }
    } catch {
      // La interfaz de invitado debe seguir funcionando aunque MySQL no esté disponible.
      this.enterGuest();
    }
  }

  enterGuest() {
    this.mode = "guest";
    this.user = null;
    this.remoteSettings = {};
    this.lastHistoryId = null;
  }

  async enterAccount(user) {
    this.mode = "account";
    this.user = user;
    this.lastHistoryId = null;

    try {
      const data = await this.api.getSettings();
      this.remoteSettings = data?.settings && typeof data.settings === "object" ? data.settings : {};
    } catch {
      this.remoteSettings = {};
    }
  }

  async login(login, password) {
    const data = await this.api.login(login, password);
    await this.enterAccount(data.user);
    return data.user;
  }

  async register(username, email, password) {
    const data = await this.api.register(username, email, password);
    await this.enterAccount(data.user);
    return data.user;
  }

  async logout() {
    try {
      await this.api.logout();
    } finally {
      this.enterGuest();
    }
  }

  // ---------------------------------------------------------------------
  // Almacenamiento local (invitado y respaldo de migración)
  // ---------------------------------------------------------------------
  async getAll(storeName) {
    if (storeName === "settings" && this.isAccount()) {
      return Object.entries(this.remoteSettings).map(([key, value]) => ({ key, value }));
    }

    const tx = this.database.transaction(this.store(storeName), "readonly");
    const done = transactionDone(tx);
    const result = await requestResult(tx.objectStore(this.store(storeName)).getAll());
    await done;
    return result;
  }

  async put(storeName, value) {
    const tx = this.database.transaction(this.store(storeName), "readwrite");
    tx.objectStore(this.store(storeName)).put(value);
    await transactionDone(tx);
  }

  async remove(storeName, key) {
    if (storeName === "settings" && this.isAccount()) {
      delete this.remoteSettings[key];
      this.scheduleSettingsSync();
      return;
    }

    const tx = this.database.transaction(this.store(storeName), "readwrite");
    tx.objectStore(this.store(storeName)).delete(key);
    await transactionDone(tx);
  }

  /**
   * Borra solo el almacenamiento de este navegador, sin tocar la cuenta.
   */
  async clearLocal(storeName) {
    const tx = this.database.transaction(this.store(storeName), "readwrite");
    tx.objectStore(this.store(storeName)).clear();
    await transactionDone(tx);
  }

  async clear(storeName) {
    if (this.isAccount()) {
      if (storeName === "songs") {
        const { tracks = [] } = await this.api.listTracks();
        for (const track of tracks) await this.api.deleteTrack(track.id);
        return;
      }

      if (storeName === "playlists") {
        const { playlists = [] } = await this.api.listPlaylists();
        for (const playlist of playlists) await this.api.deletePlaylist(playlist.id);
        return;
      }

      if (storeName === "history") {
        await this.api.clearHistory();
        this.lastHistoryId = null;
        return;
      }

      if (storeName === "settings") {
        this.remoteSettings = {};
        await this.api.saveSettings({});
        return;
      }
    }

    const tx = this.database.transaction(this.store(storeName), "readwrite");
    tx.objectStore(this.store(storeName)).clear();
    await transactionDone(tx);
  }

  // ---------------------------------------------------------------------
  // Biblioteca
  // ---------------------------------------------------------------------
  async getLocalSongs() {
    return this.getAll("songs");
  }

  async searchYouTube(query, options = {}) {
    return this.api.searchYouTube(query, options);
  }

  async getSongs(scope = "library") {
    if (!this.isAccount()) {
      const songs = await this.getAll("songs");
      if (scope === "uploads") return songs.filter(song => song?.origin === "upload");
      if (scope === "all") return songs;
      return songs.filter(song => song?.origin !== "youtube");
    }

    const data = await this.api.listTracks(scope);
    if (data?.limits) this.uploadLimits = data.limits;
    return data?.tracks || [];
  }

  async saveSong(song) {
    if (!this.isAccount()) {
      await this.put("songs", song);
      return song;
    }

    if (song.audio instanceof Blob) {
      return this.uploadSong(song);
    }

    if (!song.id) {
      throw new Error("No se puede guardar una canción remota sin identificador.");
    }

    const data = await this.api.updateTrack({
      id: String(song.id),
      title: song.title,
      artist: song.artist,
      album: song.album,
      favorite: Boolean(song.favorite)
    });

    return data.track;
  }

  /**
   * Guarda un video de YouTube como una canción más de la biblioteca para que
   * pueda usarse en playlists, favoritos e historial.
   *
   * - Con cuenta: lo crea en la base de datos y devuelve el id definitivo.
   * - Sin cuenta: lo guarda en el almacenamiento local con id `yt:<videoId>`.
   *
   * @param {{youtubeId: string, title?: string, artist?: string, duration?: number}} meta
   * @return {Promise<Record<string, any>>}
   */
  async saveYouTubeTrack(meta) {
    const youtubeId = String(meta.youtubeId || meta.youtubeVideoId || "");
    if (!youtubeId) throw new Error("El video de YouTube no tiene identificador.");
    const duration = Math.max(0, Math.round(Number(meta.duration) || 0));
    const title = String(meta.title || "").trim() || "Video de YouTube";
    const artist = String(meta.artist || "").trim() || "YouTube";

    if (this.isAccount()) {
      const data = await this.api.saveYouTubeTrack({ youtubeId, title, artist, duration });
      if (!data?.track) throw new Error("El servidor no devolvió el video guardado.");
      return data.track;
    }

    const localSongs = await this.getAll("songs");
    const existing = localSongs.find(song => song.youtubeId === youtubeId);
    if (existing) {
      if (!Number(existing.duration) && duration > 0) {
        existing.duration = duration;
        existing.updatedAt = Date.now();
        await this.put("songs", existing);
      }
      return existing;
    }

    const track = {
      id: `yt:${youtubeId}`,
      youtubeId,
      title,
      artist,
      album: "Sin álbum",
      duration,
      genre: null,
      format: "youtube",
      type: null,
      origin: "youtube",
      favorite: false,
      addedAt: Date.now(),
      updatedAt: Date.now(),
      remote: false,
      streamUrl: null,
      size: 0,
      checksum: null
    };
    await this.put("songs", track);
    return track;
  }

  async uploadSong(song) {
    const blob = song.audio;
    const maxBytes = Number(this.uploadLimits?.maxUploadBytes) || 0;

    if (maxBytes && blob.size > maxBytes) {
      throw new Error(`El archivo supera el límite de ${this.uploadLimits.maxUploadMegabytes} MB por canción.`);
    }

    const extension = extensionFor(song.type || blob.type, extensionFor(song.fileName?.split(".").pop()));
    let fileName = song.fileName || blob.name || String(song.title || "audio").replace(/[\\/:*?"<>|]+/g, "-");

    // El servidor decide el formato por el contenido, pero el nombre debe tener extensión.
    if (!/\.[A-Za-z0-9]{2,5}$/.test(fileName)) fileName = `${fileName}.${extension}`;

    const meta = {
      title: song.title || fileName.replace(/\.[^.]+$/, ""),
      artist: song.artist || "",
      album: song.album || "",
      genre: song.genre || "",
      duration: String(Math.max(0, Math.round(Number(song.duration) || 0)))
    };

    const requestBytes = Number(this.uploadLimits?.requestBytes) || maxBytes;

    // En Vercel cada petición está limitada a 4.5 MB: los archivos grandes se
    // envían en fragmentos de 3 MB y se reconstruyen en el servidor.
    if (requestBytes && blob.size > requestBytes) {
      return this.uploadSongInChunks(blob, fileName, meta);
    }

    const form = new FormData();

    form.append("audio", blob, fileName);
    form.append("title", meta.title);
    form.append("artist", meta.artist);
    form.append("album", meta.album);
    form.append("genre", meta.genre);
    form.append("duration", meta.duration);

    const data = await this.api.uploadTrack(form);
    return data.track;
  }

  async uploadSongInChunks(blob, fileName, meta) {
    const chunkBytes = Number(this.uploadLimits?.chunkBytes) || 0;

    if (!chunkBytes) {
      throw new Error("El servidor no indicó un tamaño de fragmento para subir archivos grandes.");
    }

    const totalChunks = Math.max(1, Math.ceil(blob.size / chunkBytes));
    const init = await this.api.startUpload(fileName, blob.size, totalChunks);
    const uploadId = init.uploadId;

    try {
      for (let index = 0; index < totalChunks; index++) {
        const start = index * chunkBytes;
        const end = Math.min(blob.size, start + chunkBytes);
        await this.api.uploadChunk(uploadId, index, blob.slice(start, end));
      }

      const data = await this.api.completeUpload(uploadId, meta);
      return data.track;
    } catch (error) {
      error.message = `${error.message} La subida por fragmentos quedó incompleta; vuelve a intentarlo.`;
      throw error;
    }
  }

  async deleteSong(id) {
    if (this.isAccount()) {
      await this.api.deleteTrack(id);
      return;
    }

    await this.remove("songs", id);
  }

  async deleteLocalSongs(ids) {
    for (const id of ids) await this.remove("songs", id);
  }

  // ---------------------------------------------------------------------
  // Playlists
  // ---------------------------------------------------------------------
  async getPlaylists() {
    if (!this.isAccount()) return this.getAll("playlists");
    const data = await this.api.listPlaylists();
    return data?.playlists || [];
  }

  async addTrackToPlaylist(playlist, songId) {
    if (this.isAccount()) {
      return this.api.addTrackToPlaylist(playlist.id, songId);
    }

    const songIds = (playlist.songIds || []).map(String);
    if (!songIds.includes(String(songId))) songIds.push(String(songId));
    return this.savePlaylist({ ...playlist, songIds });
  }

  async savePlaylist(playlist) {
    if (!this.isAccount()) {
      await this.put("playlists", playlist);
      return playlist;
    }

    const payload = {
      name: playlist.name,
      description: playlist.description || "",
      isPublic: Boolean(playlist.isPublic),
      songIds: (playlist.songIds || []).map(String)
    };

    if (!playlist.id || !REMOTE_ID.test(String(playlist.id))) {
      const created = await this.api.createPlaylist(payload);

      if (payload.songIds.length) {
        const synced = await this.api.syncPlaylist({ id: created.playlist.id, ...payload });
        return synced.playlist;
      }

      return created.playlist;
    }

    const updated = await this.api.syncPlaylist({ id: String(playlist.id), ...payload });
    return updated.playlist;
  }

  async deletePlaylist(id) {
    if (this.isAccount()) {
      await this.api.deletePlaylist(id);
      return;
    }

    await this.remove("playlists", id);
  }

  // ---------------------------------------------------------------------
  // Favoritos e historial
  // ---------------------------------------------------------------------
  async getFavorites() {
    if (!this.isAccount()) return [];
    const data = await this.api.listFavorites();
    return data?.ids || [];
  }

  async getHistory() {
    if (this.isAccount()) {
      const data = await this.api.listHistory(200);
      return data?.history || [];
    }

    const events = await this.getAll("history");
    return events.sort((a, b) => (b.playedAt || 0) - (a.playedAt || 0));
  }

  async saveHistory(songId, seconds = 0) {
    if (this.isAccount()) {
      const data = await this.api.startHistory(songId, seconds);
      this.lastHistoryId = data?.historyId || null;
      return this.lastHistoryId;
    }

    const record = {
      id: makeId(),
      songId,
      playedAt: Date.now(),
      seconds: Math.max(0, Math.round(Number(seconds) || 0))
    };

    await this.put("history", record);
    this.lastHistoryId = record.id;
    return record.id;
  }

  async finishHistory(seconds = 0) {
    const historyId = this.lastHistoryId;
    if (!historyId) return;

    this.lastHistoryId = null;

    if (this.isAccount()) {
      try {
        await this.api.finishHistory(historyId, seconds);
      } catch {
        // El cierre del evento no debe interrumpir la reproducción.
      }
      return;
    }

    const tx = this.database.transaction("historyEvents", "readwrite");
    const done = transactionDone(tx);
    const store = tx.objectStore("historyEvents");
    const record = await requestResult(store.get(historyId));

    if (record) {
      record.seconds = Math.max(Number(record.seconds) || 0, Math.round(Number(seconds) || 0));
      store.put(record);
    }

    await done;
  }

  // ---------------------------------------------------------------------
  // Preferencias
  // ---------------------------------------------------------------------
  async getSetting(key) {
    if (this.isAccount()) return this.remoteSettings[key];

    const tx = this.database.transaction("settings", "readonly");
    const done = transactionDone(tx);
    const setting = await requestResult(tx.objectStore("settings").get(key));
    await done;
    return setting ? setting.value : undefined;
  }

  async saveSetting(key, value) {
    if (this.isAccount()) {
      this.remoteSettings[key] = value;
      this.scheduleSettingsSync();
      return;
    }

    await this.put("settings", { key, value });
  }

  scheduleSettingsSync() {
    clearTimeout(this.settingsTimer);
    this.settingsTimer = setTimeout(() => {
      this.api.saveSettings(this.remoteSettings).catch(error => {
        console.warn("No se pudieron sincronizar las preferencias:", error.message);
      });
    }, 450);
  }

  // ---------------------------------------------------------------------
  // Migración voluntaria de música local a la cuenta
  // ---------------------------------------------------------------------
  async migrateLocal(onProgress = null) {
    if (!this.isAccount()) throw new Error("Inicia sesión para migrar tu música local.");

    const localSongs = await this.getLocalSongs();
    const result = { migrated: [], skipped: [], failed: [] };

    // La lista remota solo sirve para detectar duplicados antes de subir; si
    // falla no debe impedir la migración (el servidor también rechaza duplicados).
    let remoteTracks = [];
    try {
      remoteTracks = await this.getSongs();
    } catch (error) {
      console.warn("[Sakai-Sound] No se pudo leer la biblioteca de la cuenta antes de migrar.", error);
    }

    const checksums = new Set(remoteTracks.map(track => track.checksum).filter(Boolean));

    for (const [index, song] of localSongs.entries()) {
      if (typeof onProgress === "function") onProgress(index + 1, localSongs.length, song);

      try {
        const blob = await audioBlobFrom(song);

        if (!blob || !blob.size) {
          result.failed.push({ song, error: "El audio guardado en este navegador está vacío o dañado." });
          continue;
        }

        let checksum = song.checksum || "";
        if (!checksum) checksum = await sha256Hex(blob);

        if (checksum && checksums.has(checksum)) {
          result.skipped.push({ song, reason: "duplicado" });
          continue;
        }

        const track = await this.saveSong({ ...song, audio: blob });
        result.migrated.push({ localId: song.id, remoteId: track.id });

        if (track.checksum) checksums.add(track.checksum);
        else if (checksum) checksums.add(checksum);

        // La subida no lleva el estado de favorito: se aplica después.
        if (song.favorite) {
          try {
            await this.api.updateTrack({
              id: String(track.id),
              title: track.title,
              artist: track.artist,
              album: track.album,
              favorite: true
            });
          } catch (error) {
            console.warn("[Sakai-Sound] La canción se migró, pero no se pudo marcar como favorita.", error);
          }
        }
      } catch (error) {
        if (error.status === 409) {
          result.skipped.push({ song, reason: "duplicado" });
        } else {
          result.failed.push({ song, error: error.message || "Error desconocido" });
        }
      }
    }

    return result;
  }
}
