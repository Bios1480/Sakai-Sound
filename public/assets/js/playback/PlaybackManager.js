export class PlaybackManager extends EventTarget {
  constructor() {
    super();
    this.audio = new Audio();
    this.audio.preload = "metadata";
    this.queue = [];
    this.currentIndex = -1;
    this.currentTrack = null;
    this.objectUrl = null;
    this.shuffle = false;
    this.repeat = "off";
    this.autoAdvance = true;
    this.queueBehavior = "keep";
    this.volume = 0.8;
    this.audio.volume = this.volume;

    // Reproductor externo (YouTube IFrame Player API). Cuando está activo, la
    // barra delega play/pausa, tiempo, búsqueda y volumen a este objeto en
    // lugar del <audio> local. Como la API de YouTube no emite `timeupdate`,
    // el estado se sincroniza con `externalTicker`.
    this.external = null;
    this.externalTicker = null;
    this.externalState = null;
    // Lo asigna la app para (re)crear el reproductor de YouTube bajo demanda.
    this.attachExternal = null;
    this.externalRequestToken = 0;

    this.audio.addEventListener("timeupdate", () => this.emit("time"));
    this.audio.addEventListener("durationchange", () => this.emit("time"));
    this.audio.addEventListener("play", () => this.emit("state"));
    this.audio.addEventListener("pause", () => this.emit("state"));
    this.audio.addEventListener("ended", () => this.handleEnded());
    this.audio.addEventListener("error", () => this.emit("error", new Error("El navegador no pudo reproducir este archivo de audio.")));
  }

  emit(type, detail) {
    this.dispatchEvent(new CustomEvent(type, { detail }));
  }

  // ---------------------------------------------------------------------
  // Estado delegado (la barra siempre lee estos getters, nunca el <audio>)
  // ---------------------------------------------------------------------
  get isExternal() {
    return Boolean(this.external);
  }

  get paused() {
    return this.external ? Boolean(this.external.paused) : this.audio.paused;
  }

  get currentTime() {
    if (this.external) return Number(this.external.currentTime) || 0;
    return this.audio.currentTime;
  }

  get duration() {
    if (this.external) return Number(this.external.duration) || 0;
    return this.audio.duration;
  }

  /**
   * Adjunta o retira el reproductor externo. Al adjuntarlo se pausa el audio
   * local y se aplica el volumen actual; al retirarlo se detiene la
   * sincronización de tiempo.
   * @param {{paused: boolean, currentTime: number, duration: number, state?: number, play?: Function, pause?: Function, seekTo?: Function, setVolume?: Function}|null} media
   */
  setExternal(media) {
    const next = media || null;
    const changed = this.external !== next;

    this.stopExternalTicker();
    this.external = next;

    if (changed) {
      this.externalState = null;
      if (next) {
        this.audio.pause();
        if (typeof next.setVolume === "function") next.setVolume(this.volume);
        this.startExternalTicker();
      }
      this.emit("state");
      return;
    }

    if (next) this.startExternalTicker();
  }

  startExternalTicker() {
    if (this.externalTicker || !this.external) return;
    this.externalTicker = window.setInterval(() => this.tickExternal(), 500);
  }

  stopExternalTicker() {
    if (!this.externalTicker) return;
    window.clearInterval(this.externalTicker);
    this.externalTicker = null;
  }

  /** Sincroniza tiempo/estado del reproductor externo con la interfaz. */
  tickExternal() {
    const media = this.external;
    if (!media) {
      this.stopExternalTicker();
      return;
    }

    this.emit("time");

    const state = Number(media.state);
    if (state === 0) {
      // Vídeo terminado. `externalState` evita gestiones repetidas mientras
      // la interfaz decide si hay una pista siguiente.
      if (this.externalState === 0) return;
      this.externalState = 0;
      if (typeof media.pause === "function") media.pause();
      this.stopExternalTicker();
      this.handleEnded();
      return;
    }

    if (state !== this.externalState) {
      this.externalState = state;
      this.emit("state");
    }
  }

  handleEnded() {
    this.onEnded().catch(error => this.emit("error", error));
  }

  sourceFor(track) {
    if (track?.youtubeId) {
      throw new Error("Este video se reproduce desde YouTube, no desde un archivo de audio.");
    }

    if (track?.audio instanceof Blob) {
      return { url: URL.createObjectURL(track.audio), revoke: true };
    }

    if (track?.streamUrl) {
      return { url: track.streamUrl, revoke: false };
    }

    throw new Error("No se encontró el archivo de audio de esta canción.");
  }

  syncQueue(track, sourceTracks) {
    this.queue = sourceTracks.map(item => item.id);
    const trackId = track?.id != null ? String(track.id) : null;
    this.currentIndex = trackId ? this.queue.findIndex(id => String(id) === trackId) : -1;
    if (this.currentIndex < 0 && trackId != null) {
      this.queue.unshift(track.id);
      this.currentIndex = 0;
    }
    this.currentTrack = track;
  }

  async play(track, sourceTracks = [track]) {
    if (track?.youtubeId) return this.playExternal(track, sourceTracks);

    this.setExternal(null);
    const source = this.sourceFor(track);
    if (this.objectUrl) URL.revokeObjectURL(this.objectUrl);
    this.objectUrl = source.revoke ? source.url : null;
    this.syncQueue(track, sourceTracks);
    this.audio.src = source.url;
    this.audio.currentTime = 0;
    this.emit("track", track);
    await this.audio.play();
    this.emit("state");
  }

  /**
   * Reproduce una pista en el reproductor externo. `sourceTracks` permite
   * reconstruir la cola; cuando no se pasa, se respeta la cola actual.
   * `options.startAt`/`options.autoplay` los usa la restauración tras recargar.
   */
  async playExternal(track, sourceTracks = null, options = {}) {
    const startAt = Number.isFinite(options.startAt) ? Math.max(0, options.startAt) : 0;
    const autoplay = options.autoplay !== false;
    const token = ++this.externalRequestToken;
    const trackId = track?.id || null;
    // (Re)monta el iframe: cambia de vídeo si hace falta y reutiliza el actual.
    if (typeof this.attachExternal === "function") {
      try {
        await this.attachExternal(track);
      } catch (error) {
        if (token !== this.externalRequestToken) return false; // petición vieja
        throw error;
      }
    }
    // Respuesta vieja (el usuario saltó a otra pista mientras cargaba): ignorar.
    if (token !== this.externalRequestToken) return false;
    if (!this.external) throw new Error("El reproductor de YouTube no está disponible.");

    if (sourceTracks) {
      this.syncQueue(track, sourceTracks);
    } else {
      this.currentTrack = track;
      const trackId = track?.id != null ? String(track.id) : null;
      const index = trackId ? this.queue.findIndex(id => String(id) === trackId) : -1;
      if (index >= 0) this.currentIndex = index;
    }

    this.emit("track", track);

    if (startAt > 0 && typeof this.external.seekTo === "function") {
      const applyStart = (attempt = 0) => {
        if (token !== this.externalRequestToken) return;
        const duration = Number(this.external?.duration) || 0;
        if (duration > 0) {
          this.external.seekTo(Math.min(startAt, duration));
          this.emit("time");
          return;
        }
        // Sin duración conocida aún: reintenta breve; si no, aplica el seek igual.
        if (attempt < 20) { setTimeout(() => applyStart(attempt + 1), 150); return; }
        try { this.external.seekTo(startAt); } catch { /* ignore */ }
      };
      applyStart();
    }

    if (autoplay) {
      try {
        if (typeof this.external.play === "function") this.external.play();
      } catch {
        // Autoplay bloqueado/rechazado: no marcar como reproduciendo en falso;
        // el estado real llegará por onStateChange/polling.
      }
    } else if (typeof this.external.pause === "function") {
      try { this.external.pause(); } catch { /* ignore */ }
    }
    this.startExternalTicker();
    this.emit("state");
    return true;
  }

  async playQueued(id, songs) {
    const track = songs.find(song => song.id === id);
    if (!track) throw new Error("La canción ya no está disponible en la biblioteca.");
    if (!this.queue.includes(id)) this.queue.push(id);
    const queuedTracks = this.queue.map(songId => songs.find(song => song.id === songId)).filter(Boolean);
    await this.play(track, queuedTracks);
  }

  seekToStart() {
    if (this.external) {
      if (typeof this.external.seekTo === "function") this.external.seekTo(0);
      return;
    }
    this.audio.currentTime = 0;
  }

  pausePlayback() {
    if (this.external) {
      if (typeof this.external.pause === "function") this.external.pause();
      return;
    }
    this.audio.pause();
  }

  async playback() {
    if (this.external) {
      if (typeof this.external.play === "function") this.external.play();
      this.emit("state");
      return;
    }
    try {
      await this.audio.play();
    } catch (error) {
      this.emit("error", error);
    }
  }

  async step(direction) {
    if (!this.queue.length) return;
    // Re-sincroniza el índice por si la cola cambió de ids (ej. yt:tmp -> id BD).
    const currentId = this.currentTrack?.id != null ? String(this.currentTrack.id) : null;
    if (currentId) {
      const idx = this.queue.findIndex(id => String(id) === currentId);
      if (idx >= 0) this.currentIndex = idx;
    }

    if (direction < 0 && this.currentTime > 3) {
      this.seekToStart();
      this.emit("state");
      return;
    }
    let next = this.currentIndex + direction;
    if (this.shuffle && direction > 0 && this.queue.length > 1) {
      next = Math.floor(Math.random() * this.queue.length);
      if (next === this.currentIndex) next = (next + 1) % this.queue.length;
    }
    if (next < 0) next = this.repeat === "all" ? this.queue.length - 1 : 0;
    if (next >= this.queue.length) {
      if (this.repeat !== "all") {
        this.pausePlayback();
        this.seekToStart();
        this.emit("state");
        return;
      }
      next = 0;
    }
    this.currentIndex = next;
    this.emit("request-track", this.queue[next]);
  }

  async loadNext(track) {
    if (!track) return;
    if (track.youtubeId) return this.playExternal(track, null);

    this.setExternal(null);
    const source = this.sourceFor(track);
    if (this.objectUrl) URL.revokeObjectURL(this.objectUrl);
    this.objectUrl = source.revoke ? source.url : null;
    this.currentTrack = track;
    this.audio.src = source.url;
    this.audio.currentTime = 0;
    this.emit("track", track);
    try {
      await this.audio.play();
    } catch (error) {
      this.emit("error", error);
    }
  }

  /**
   * Restaura una pista tras recargar la página: queda seleccionada en la
   * posición guardada, sin crear historial nuevo. Si estaba sonando se
   * intenta reanudar; si el navegador lo bloquea (sin gesto), queda en pausa
   * en ese punto, lista para seguir con el botón de reproducción.
   */
  async restore(track, { queueTracks = null, position = 0, playing = false } = {}) {
    if (!track) return;
    if (track.youtubeId) {
      return this.playExternal(track, queueTracks, { startAt: position, autoplay: playing });
    }

    this.setExternal(null);
    const source = this.sourceFor(track);
    if (this.objectUrl) URL.revokeObjectURL(this.objectUrl);
    this.objectUrl = source.revoke ? source.url : null;
    if (queueTracks) {
      this.syncQueue(track, queueTracks);
    } else {
      this.currentTrack = track;
      const trackId = track?.id != null ? String(track.id) : null;
      const index = trackId ? this.queue.findIndex(id => String(id) === trackId) : -1;
      if (index >= 0) this.currentIndex = index;
    }
    this.audio.src = source.url;

    const target = Number.isFinite(position) ? Math.max(0, position) : 0;
    if (target > 0) {
      const applyPosition = () => {
        const duration = Number.isFinite(this.audio.duration) ? this.audio.duration : target;
        try {
          this.audio.currentTime = Math.min(target, duration);
        } catch {
          // Aún sin metadatos: `timeupdate` lo corregirá al cargar.
        }
        this.emit("time");
      };
      if (this.audio.readyState >= 1) applyPosition();
      else this.audio.addEventListener("loadedmetadata", applyPosition, { once: true });
    }

    this.emit("track", track);
    this.emit("state");
    if (playing) {
      try {
        await this.audio.play();
      } catch {
        // Autoplay bloqueado por el navegador: se queda en pausa en `target`.
      }
      this.emit("state");
    }
  }

  async onEnded() {
    this.emit("ended", {
      track: this.currentTrack,
      seconds: Number.isFinite(this.duration) ? this.duration : 0
    });

    if (this.repeat === "one") {
      this.seekToStart();
      await this.playback();
      return;
    }
    if (!this.autoAdvance) {
      this.pausePlayback();
      this.seekToStart();
      this.emit("state");
      return;
    }
    if (this.queueBehavior === "clear" && this.currentIndex >= this.queue.length - 1) {
      this.queue = [];
      this.currentIndex = -1;
      this.currentTrack = null;
      if (this.external) {
        this.pausePlayback();
        this.seekToStart();
        this.setExternal(null);
      } else {
        this.audio.removeAttribute("src");
      }
      this.emit("queue");
      this.emit("state");
      return;
    }
    await this.step(1);
    // Si la siguiente pista es local, el propio flujo retira el externo.
    if (this.external) this.startExternalTicker();
  }

  toggle() {
    if (!this.currentTrack) return;

    if (this.external) {
      if (this.external.paused) {
        if (typeof this.external.play === "function") this.external.play();
      } else if (typeof this.external.pause === "function") {
        this.external.pause();
      }
      this.emit("state");
      return;
    }

    // El panel de YouTube se cerró: se vuelve a montar antes de reanudar.
    if (this.currentTrack.youtubeId && typeof this.attachExternal === "function") {
      this.playExternal(this.currentTrack).catch(error => this.emit("error", error));
      return;
    }

    if (this.audio.paused) {
      this.audio.play().catch(error => this.emit("error", error));
    } else {
      this.audio.pause();
    }
  }

  seek(fraction) {
    const value = Math.max(0, Math.min(1, Number(fraction) || 0));
    if (this.external) {
      const duration = Number(this.external.duration) || 0;
      if (duration > 0 && typeof this.external.seekTo === "function") {
        this.external.seekTo(value * duration);
      }
      return;
    }
    if (Number.isFinite(this.audio.duration)) this.audio.currentTime = value * this.audio.duration;
  }

  setVolume(value) {
    const parsed = Number(value);
    if (Number.isFinite(parsed)) this.volume = Math.max(0, Math.min(1, parsed));

    if (this.external) {
      if (typeof this.external.setVolume === "function") this.external.setVolume(this.volume);
      return;
    }
    this.audio.volume = this.volume;
  }

  addToQueue(track) {
    if (!this.queue.includes(track.id)) this.queue.push(track.id);
    this.emit("queue");
  }

  removeFromQueue(index) {
    if (index === this.currentIndex) return false;
    this.queue.splice(index, 1);
    if (index < this.currentIndex) this.currentIndex -= 1;
    this.emit("queue");
    return true;
  }

  moveQueue(index, direction) {
    const target = index + direction;
    if (index < 0 || target < 0 || target >= this.queue.length) return false;
    [this.queue[index], this.queue[target]] = [this.queue[target], this.queue[index]];
    if (this.currentIndex === index) this.currentIndex = target;
    else if (this.currentIndex === target) this.currentIndex = index;
    this.emit("queue");
    return true;
  }

  cleanup() {
    this.stopExternalTicker();
    this.audio.pause();
    if (this.objectUrl) URL.revokeObjectURL(this.objectUrl);
  }
}
