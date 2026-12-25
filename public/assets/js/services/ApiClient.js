/**
 * Cliente HTTP de la API PHP/MySQL.
 *
 * - Siempre usa cookies de sesión del mismo origen (HttpOnly).
 * - Envía el token CSRF en las operaciones que modifican datos.
 * - Convierte los errores de la API en errores legibles para la interfaz.
 */
const API_BASE = new URL("api/", document.baseURI).toString();

export class ApiClient {
  constructor() {
    this.base = API_BASE;
    this.csrfToken = "";
  }

  /**
   * Garantiza que exista un token CSRF antes de una operación que modifica datos.
   * Si el primer `me.php` falló (p. ej. MySQL aún no respondía), se vuelve a pedir.
   */
  async ensureCsrf(timeoutMs = 15000) {
    if (this.csrfToken) return;
    try {
      await this.request("auth/me.php", { retryCsrf: false, timeoutMs });
    } catch (error) {
      if (error?.code === "request_timeout") throw error;
      // El error real se informará al ejecutar la operación solicitada.
    }
  }

  async request(path, { method = "GET", body = null, csrf = false, retryCsrf = true, timeoutMs = 0 } = {}) {
    if (csrf) await this.ensureCsrf(timeoutMs);

    const headers = { Accept: "application/json" };

    if (csrf && this.csrfToken) {
      headers["X-CSRF-Token"] = this.csrfToken;
    }

    let payload = body;

    if (body !== null && !(body instanceof FormData)) {
      headers["Content-Type"] = "application/json";
      payload = JSON.stringify(body);
    }

    let response;
    const controller = new AbortController();
    const timeout = timeoutMs > 0 ? setTimeout(() => controller.abort(), timeoutMs) : null;

    try {
      response = await fetch(this.base + path, {
        method,
        headers,
        body: payload,
        credentials: "same-origin",
        cache: "no-store",
        signal: controller.signal
      });
    } catch (networkError) {
      if (timeout !== null) clearTimeout(timeout);
      const timedOut = controller.signal.aborted;
      const error = new Error(timedOut
        ? "El servidor de autenticación no respondió a tiempo. Comprueba que MySQL esté iniciado y responda en el puerto configurado."
        : "No se pudo contactar con el servidor. Comprueba tu conexión y que Apache/PHP estén activos.");
      error.status = 0;
      if (timedOut) error.code = "request_timeout";
      error.endpoint = path;
      error.cause = networkError;
      throw error;
    }
    if (timeout !== null) clearTimeout(timeout);

    const contentType = response.headers.get("content-type") || "";
    let data = null;

    try {
      const raw = await response.text();
      if (raw && contentType.includes("application/json")) data = JSON.parse(raw);
    } catch {
      data = null;
    }

    const csrfToken = (data && data.csrfToken) || (data && data.data && data.data.csrfToken);
    if (csrfToken) {
      this.csrfToken = csrfToken;
    }

    if (!response.ok || !data || data.success === false) {
      // El token CSRF vive en la sesión PHP: si caducó o la sesión se renovó,
      // se pide uno nuevo y se repite la operación una sola vez.
      if (csrf && retryCsrf && response.status === 403 && data && data.code === "csrf_invalid") {
        this.csrfToken = "";
        await this.ensureCsrf();
        if (this.csrfToken) return this.request(path, { method, body, csrf, retryCsrf: false, timeoutMs });
      }

      const message = (data && data.message) || "No se pudo completar la solicitud con el servidor.";
      const requestId = (data && data.errorId) || response.headers.get("x-request-id") || null;
      const suffix = requestId ? ` (HTTP ${response.status}, referencia ${requestId})` : ` (HTTP ${response.status})`;
      const error = new Error(`${message}${suffix}`);
      error.status = response.status;
      error.payload = data;
      error.requestId = requestId;
      error.endpoint = path;
      throw error;
    }

    return data;
  }

  async searchYouTube(query, { limit = 15, pageToken = "" } = {}) {
    const params = new URLSearchParams({ q: query, limit: String(limit) });
    if (pageToken) params.set("pageToken", pageToken);
    return (await this.request(`youtube/search.php?${params.toString()}`)).data;
  }

  async searchLyrics(query, { limit = 8 } = {}) {
    const params = new URLSearchParams({ q: query, limit: String(limit) });
    return (await this.request(`lrclib/search.php?${params.toString()}`)).data;
  }

  async getLyrics(trackId) {
    const params = new URLSearchParams({ track_id: String(trackId) });
    return (await this.request(`lrclib/lyrics.php?${params.toString()}`)).data;
  }

  async me() {
    return (await this.request("auth/me.php")).data;
  }

  async login(login, password) {
    return (await this.request("auth/login.php", {
      method: "POST",
      csrf: true,
      timeoutMs: 10000,
      body: { login, password }
    })).data;
  }

  async register(username, email, password) {
    return (await this.request("auth/register.php", {
      method: "POST",
      csrf: true,
      timeoutMs: 10000,
      body: { username, email, password }
    })).data;
  }

  async logout() {
    return this.request("auth/logout.php", { method: "POST", csrf: true });
  }

  async updateProfile(profile) {
    return (await this.request("auth/update.php", {
      method: "POST",
      csrf: true,
      body: profile
    })).data;
  }

  async listTracks(scope = "library") {
    const params = new URLSearchParams();
    if (scope) params.set("scope", scope);
    const qs = params.toString();
    return (await this.request(`library/list.php${qs ? `?${qs}` : ""}`)).data;
  }

  async uploadTrack(formData) {
    return (await this.request("library/upload.php", {
      method: "POST",
      csrf: true,
      body: formData
    })).data;
  }

  async startUpload(fileName, totalSize, totalChunks) {
    return (await this.request("library/upload-init.php", {
      method: "POST",
      csrf: true,
      body: { fileName, totalSize, totalChunks }
    })).data;
  }

  async uploadChunk(uploadId, index, chunk) {
    const form = new FormData();
    form.append("uploadId", uploadId);
    form.append("index", String(index));
    form.append("chunk", chunk, `chunk-${index}`);
    return (await this.request("library/upload-chunk.php", {
      method: "POST",
      csrf: true,
      body: form
    })).data;
  }

  async completeUpload(uploadId, meta) {
    return (await this.request("library/upload-complete.php", {
      method: "POST",
      csrf: true,
      body: { uploadId, ...meta }
    })).data;
  }

  async updateTrack(track) {
    return (await this.request("library/update.php", {
      method: "POST",
      csrf: true,
      body: track
    })).data;
  }

  /** Guarda un video de YouTube en la biblioteca y devuelve la canción creada. */
  async saveYouTubeTrack(track) {
    return (await this.request("youtube/save.php", {
      method: "POST",
      csrf: true,
      body: track
    })).data;
  }

  async deleteTrack(id) {
    return this.request("library/delete.php", {
      method: "POST",
      csrf: true,
      body: { id: String(id) }
    });
  }

  async listPlaylists() {
    return (await this.request("playlists/list.php")).data;
  }

  async addTrackToPlaylist(playlistId, musicId) {
    return this.request("playlists/add-track.php", {
      method: "POST",
      csrf: true,
      body: { playlistId: String(playlistId), musicId: String(musicId) }
    });
  }

  async createPlaylist(playlist) {
    return (await this.request("playlists/create.php", {
      method: "POST",
      csrf: true,
      body: playlist
    })).data;
  }

  async syncPlaylist(playlist) {
    return (await this.request("playlists/update.php", {
      method: "POST",
      csrf: true,
      body: playlist
    })).data;
  }

  async deletePlaylist(id) {
    return this.request("playlists/delete.php", {
      method: "POST",
      csrf: true,
      body: { id: String(id) }
    });
  }

  async listFavorites() {
    return (await this.request("favorites/list.php")).data;
  }

  async toggleFavorite(musicId) {
    return (await this.request("favorites/toggle.php", {
      method: "POST",
      csrf: true,
      body: { musicId: String(musicId) }
    })).data;
  }

  async listHistory(limit = 200) {
    return (await this.request(`history/list.php?limit=${encodeURIComponent(limit)}`)).data;
  }

  async startHistory(musicId, seconds = 0) {
    return (await this.request("history/register.php", {
      method: "POST",
      csrf: true,
      body: { musicId: String(musicId), seconds: Math.max(0, Math.round(seconds)) }
    })).data;
  }

  async finishHistory(historyId, seconds = 0) {
    return this.request("history/finish.php", {
      method: "POST",
      csrf: true,
      body: { historyId: String(historyId), seconds: Math.max(0, Math.round(seconds)) }
    });
  }

  async clearHistory() {
    return this.request("history/clear.php", { method: "POST", csrf: true });
  }

  async getSettings() {
    return (await this.request("settings/get.php")).data;
  }

  async saveSettings(settings) {
    return (await this.request("settings/save.php", {
      method: "POST",
      csrf: true,
      body: { settings }
    })).data;
  }
}
