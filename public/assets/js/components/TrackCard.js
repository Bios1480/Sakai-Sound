import { t } from "../i18n.js?v=1";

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
  const title = escapeHtml(track.title || t("common.noTitle"));
  const artist = escapeHtml(track.artist || t("common.unknownArtist"));
  const album = escapeHtml(track.origin === "youtube" || track.youtubeId ? "YouTube" : (track.album || t("common.noAlbum")));
  const initials = escapeHtml((track.title || "♫").trim().slice(0, 1).toUpperCase());
  const bars = barsFor(track.id).map((height, index) =>
    `<i class="${index / 44 <= progress ? "played" : ""}" style="--bar:${height}%" data-seek="${index / 43}"></i>`
  ).join("");
  return `<article class="track-card${currentId === track.id ? " is-playing" : ""}" data-track-id="${escapeHtml(track.id)}">
    <div class="cover" aria-hidden="true">${initials}</div>
    <div class="track-info">
      <span class="track-title">${title}</span>
      <span class="track-subtitle">${artist} <span aria-hidden="true">·</span> ${album}</span>
      <div class="waveform" role="slider" tabindex="0" aria-label="${escapeHtml(t("track.seekAria", { title: track.title || t("common.noTitle") }))}" aria-valuemin="0" aria-valuemax="100">${bars}</div>
    </div>
    <div class="track-actions">
      <span class="track-duration">${formatTime(track.duration)}</span>
      <button class="icon-button action-secondary ${favorite ? "is-on" : ""}" data-action="favorite" aria-label="${favorite ? t("track.removeFavorite") : t("player.addFavorites")}">${favorite ? "♥" : "♡"}</button>
      <button class="icon-button action-secondary" data-action="queue-track" aria-label="${t("track.addToQueue")}">＋</button>
      <button class="icon-button action-secondary" data-action="add-to-playlist" aria-label="${t("track.addToPlaylistCard")}">☷</button>
      <button class="icon-button action-secondary" data-action="edit-track" aria-label="${t("track.edit")}">⋯</button>
      ${playlistId ? `<button class="icon-button action-secondary" data-action="move-playlist-track" data-direction="-1" data-playlist-id="${escapeHtml(playlistId)}" aria-label="${t("track.moveUpPlaylist")}">↑</button><button class="icon-button action-secondary" data-action="move-playlist-track" data-direction="1" data-playlist-id="${escapeHtml(playlistId)}" aria-label="${t("track.moveDownPlaylist")}">↓</button><button class="icon-button action-secondary" data-action="remove-playlist-track" data-playlist-id="${escapeHtml(playlistId)}" aria-label="${t("track.removeFromPlaylist")}">−</button>` : ""}
      ${showDelete ? `<button class="icon-button action-secondary" data-action="delete-track" aria-label="${t("track.deleteFromLibrary")}">×</button>` : ""}
      <button class="round-play" data-action="play-track" aria-label="${escapeHtml(currentId === track.id ? t("track.replay") : t("player.play"))} ${title}">${currentId === track.id ? "▶" : "▶"}</button>
    </div>
  </article>`;
}
