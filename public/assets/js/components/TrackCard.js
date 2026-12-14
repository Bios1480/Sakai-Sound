export function escapeHtml(value = "") {
  return String(value).replace(/[&<>"']/g, character => ({
    "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"
  })[character]);
}

export function formatTime(seconds) {
  if (!Number.isFinite(seconds) || seconds < 0) return "0:00";
  const minutes = Math.floor(seconds / 60);
  return `${minutes}:${String(Math.floor(seconds % 60)).padStart(2, "0")}`;
}

function barsFor(id) {
  let seed = 0;
  for (const character of id) seed = (seed * 31 + character.charCodeAt(0)) >>> 0;
  return Array.from({ length: 44 }, () => {
    seed = (seed * 1664525 + 1013904223) >>> 0;
    return 20 + (seed % 81);
  });
}

export function TrackCard(track, { favorite = false, currentId = "", progress = 0, showDelete = false, playlistId = "" } = {}) {
  const title = escapeHtml(track.title || "Sin título");
  const artist = escapeHtml(track.artist || "Artista desconocido");
  const album = escapeHtml(track.origin === "youtube" || track.youtubeId ? "YouTube" : (track.album || "Sin álbum"));
  const initials = escapeHtml((track.title || "♫").trim().slice(0, 1).toUpperCase());
  const bars = barsFor(track.id).map((height, index) =>
    `<i class="${index / 44 <= progress ? "played" : ""}" style="--bar:${height}%" data-seek="${index / 43}"></i>`
  ).join("");
  return `<article class="track-card${currentId === track.id ? " is-playing" : ""}" data-track-id="${escapeHtml(track.id)}">
    <div class="cover" aria-hidden="true">${initials}</div>
    <div class="track-info">
      <span class="track-title">${title}</span>
      <span class="track-subtitle">${artist} <span aria-hidden="true">·</span> ${album}</span>
      <div class="waveform" role="slider" tabindex="0" aria-label="Buscar en ${title}" aria-valuemin="0" aria-valuemax="100">${bars}</div>
    </div>
    <div class="track-actions">
      <span class="track-duration">${formatTime(track.duration)}</span>
      <button class="icon-button action-secondary ${favorite ? "is-on" : ""}" data-action="favorite" aria-label="${favorite ? "Quitar de favoritos" : "Añadir a favoritos"}">${favorite ? "♥" : "♡"}</button>
      <button class="icon-button action-secondary" data-action="queue-track" aria-label="Añadir a la cola">＋</button>
      <button class="icon-button action-secondary" data-action="add-to-playlist" aria-label="Añadir a una playlist">☷</button>
      <button class="icon-button action-secondary" data-action="edit-track" aria-label="Editar canción">⋯</button>
      ${playlistId ? `<button class="icon-button action-secondary" data-action="move-playlist-track" data-direction="-1" data-playlist-id="${escapeHtml(playlistId)}" aria-label="Subir canción en playlist">↑</button><button class="icon-button action-secondary" data-action="move-playlist-track" data-direction="1" data-playlist-id="${escapeHtml(playlistId)}" aria-label="Bajar canción en playlist">↓</button><button class="icon-button action-secondary" data-action="remove-playlist-track" data-playlist-id="${escapeHtml(playlistId)}" aria-label="Quitar de esta playlist">−</button>` : ""}
      ${showDelete ? `<button class="icon-button action-secondary" data-action="delete-track" aria-label="Eliminar de la biblioteca">×</button>` : ""}
      <button class="round-play" data-action="play-track" aria-label="${currentId === track.id ? "Reproducir de nuevo" : "Reproducir"} ${title}">${currentId === track.id ? "▶" : "▶"}</button>
    </div>
  </article>`;
}
