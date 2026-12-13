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
    this.audio.volume = 0.8;
    this.audio.addEventListener("timeupdate", () => this.emit("time"));
    this.audio.addEventListener("durationchange", () => this.emit("time"));
    this.audio.addEventListener("play", () => this.emit("state"));
    this.audio.addEventListener("pause", () => this.emit("state"));
    this.audio.addEventListener("ended", () => this.onEnded());
    this.audio.addEventListener("error", () => this.emit("error", new Error("El navegador no pudo reproducir este archivo de audio.")));
  }

  emit(type, detail) {
    this.dispatchEvent(new CustomEvent(type, { detail }));
  }

  sourceFor(track) {
    if (track?.audio instanceof Blob) {
      return { url: URL.createObjectURL(track.audio), revoke: true };
    }

    if (track?.streamUrl) {
      return { url: track.streamUrl, revoke: false };
    }

    throw new Error("No se encontró el archivo de audio de esta canción.");
  }

  async play(track, sourceTracks = [track]) {
    const source = this.sourceFor(track);
    if (this.objectUrl) URL.revokeObjectURL(this.objectUrl);
    this.objectUrl = source.revoke ? source.url : null;
    this.queue = sourceTracks.map(item => item.id);
    this.currentIndex = this.queue.indexOf(track.id);
    if (this.currentIndex < 0) {
      this.queue.unshift(track.id);
      this.currentIndex = 0;
    }
    this.currentTrack = track;
    this.audio.src = source.url;
    this.audio.currentTime = 0;
    this.emit("track", track);
    await this.audio.play();
    this.emit("state");
  }

  async playQueued(id, songs) {
    const track = songs.find(song => song.id === id);
    if (!track) throw new Error("La canción ya no está disponible en la biblioteca.");
    if (!this.queue.includes(id)) this.queue.push(id);
    const queuedTracks = this.queue.map(songId => songs.find(song => song.id === songId)).filter(Boolean);
    await this.play(track, queuedTracks);
  }

  async step(direction) {
    if (!this.queue.length) return;
    if (direction < 0 && this.audio.currentTime > 3) {
      this.audio.currentTime = 0;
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
        this.audio.pause();
        this.audio.currentTime = 0;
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

  async onEnded() {
    this.emit("ended", {
      track: this.currentTrack,
      seconds: Number.isFinite(this.audio.duration) ? this.audio.duration : 0
    });

    if (this.repeat === "one") {
      this.audio.currentTime = 0;
      try { await this.audio.play(); } catch (error) { this.emit("error", error); }
      return;
    }
    if (!this.autoAdvance) {
      this.audio.pause();
      this.audio.currentTime = 0;
      this.emit("state");
      return;
    }
    if (this.queueBehavior === "clear" && this.currentIndex >= this.queue.length - 1) {
      this.queue = [];
      this.currentIndex = -1;
      this.currentTrack = null;
      this.audio.removeAttribute("src");
      this.emit("queue");
      this.emit("state");
      return;
    }
    await this.step(1);
  }

  toggle() {
    if (!this.currentTrack) return;
    if (this.audio.paused) {
      this.audio.play().catch(error => this.emit("error", error));
    } else {
      this.audio.pause();
    }
  }

  seek(fraction) {
    if (Number.isFinite(this.audio.duration)) this.audio.currentTime = fraction * this.audio.duration;
  }

  setVolume(value) {
    this.audio.volume = Math.max(0, Math.min(1, Number(value)));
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
    this.audio.pause();
    if (this.objectUrl) URL.revokeObjectURL(this.objectUrl);
  }
}
