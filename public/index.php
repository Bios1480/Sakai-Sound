<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#101114">
  <meta name="description" content="Sakai-Sound: tu música, organizada y reproducida desde este dispositivo.">
  <title>Sakai-Sound</title>
  <link rel="stylesheet" href="assets/css/tokens.css?v=5">
  <link rel="stylesheet" href="assets/css/app.css?v=11">
  <script type="module" src="assets/js/app.js?v=21"></script>
</head>
<body>
  <div class="app-shell" id="app">
    <header class="topbar">
      <a class="brand" href="#/" aria-label="Sakai-Sound, inicio">
        <img src="assets/images/sakai-sound-logo.jpg" alt="" class="brand-logo">
        <span>SAKAI<span class="brand-muted">-SOUND</span></span>
      </a>
      <button class="icon-button mobile-menu" data-action="toggle-menu" aria-label="Abrir navegación" aria-expanded="false">☰</button>
      <form class="search" id="search-form" role="search">
        <span aria-hidden="true">⌕</span>
        <input id="global-search" type="search" placeholder="Buscar canciones, artistas, álbumes..." aria-label="Buscar en tu música">
        <kbd>⌘ K</kbd>
      </form>
      <div class="top-actions">
        <button class="button button-secondary" data-action="import">＋ <span>Importar música</span></button>
        <span class="avatar" aria-label="Modo invitado" title="Modo invitado">G</span>
      </div>
    </header>

    <aside class="sidebar" id="sidebar" aria-label="Navegación principal">
      <div class="nav-label">ESCUCHA</div>
      <nav>
        <a href="#/" data-route="/" class="nav-link">⌂ <span>Inicio</span></a>
        <a href="#/discover" data-route="/discover" class="nav-link">◉ <span>Descubrir</span></a>
        <a href="#/explore" data-route="/explore" class="nav-link">⌕ <span>Explorar</span></a>
      </nav>
      <div class="nav-label nav-label-spaced">TU COLECCIÓN</div>
      <nav>
        <a href="#/library" data-route="/library" class="nav-link">▤ <span>Biblioteca</span></a>
        <a href="#/favorites" data-route="/favorites" class="nav-link">♡ <span>Favoritos</span></a>
        <a href="#/playlists" data-route="/playlists" class="nav-link">☷ <span>Playlists</span></a>
        <a href="#/uploads" data-route="/uploads" class="nav-link">↑ <span>Mis subidas</span></a>
        <a href="#/albums" data-route="/albums" class="nav-link">▣ <span>Álbumes</span></a>
        <a href="#/history" data-route="/history" class="nav-link">◷ <span>Historial</span></a>
      </nav>
      <div class="sidebar-bottom">
        <a href="#/settings" data-route="/settings" class="nav-link">⚙ <span>Configuración</span></a>
        <div class="storage-note"><span class="status-dot"></span> Guardado en este dispositivo</div>
      </div>
    </aside>

    <main id="main-content" class="main-content" tabindex="-1">
      <div id="page-content" class="page-content" aria-live="polite"></div>
    </main>

    <aside class="context-panel" id="context-panel" aria-label="Panel del reproductor">
      <div class="context-heading">
        <div><span class="eyebrow" id="context-panel-eyebrow">REPRODUCTOR</span><h2 id="context-panel-title">Tu cola</h2></div>
        <button class="icon-button" data-action="close-panel" aria-label="Cerrar panel">×</button>
      </div>
      <div id="context-content"></div>
    </aside>

    <footer class="player" aria-label="Reproductor de música">
      <div class="now-playing">
        <div class="player-art" id="player-art">♫</div>
        <div class="now-copy"><strong id="player-title">Elige una canción</strong><span id="player-artist">Tu biblioteca local</span></div>
        <button class="icon-button player-favorite" data-action="toggle-current-favorite" aria-label="Añadir a favoritos">♡</button>
        <button class="icon-button" data-action="add-current-to-playlist" aria-label="Agregar a playlist">＋</button>
        <button class="icon-button" data-action="open-queue" aria-label="Abrir cola">☷</button>
      </div>
      <div class="transport">
        <div class="transport-buttons">
          <button class="icon-button optional-control" data-action="shuffle" aria-label="Aleatorio" title="Aleatorio">⤨</button>
          <button class="icon-button" data-action="previous" aria-label="Anterior">|◀</button>
          <button class="play-button" data-action="toggle-play" aria-label="Reproducir">▶</button>
          <button class="icon-button" data-action="next" aria-label="Siguiente">▶|</button>
          <button class="icon-button optional-control" data-action="repeat" aria-label="Repetir: desactivado" title="Repetir">↻</button>
        </div>
        <div class="progress-row">
          <time id="current-time">0:00</time>
          <input id="seek" type="range" min="0" max="1000" value="0" aria-label="Posición de reproducción">
          <time id="duration">0:00</time>
        </div>
      </div>
      <div class="player-tools">
        <button class="icon-button lyrics-shortcut" data-action="open-lyrics" aria-label="Abrir letras" title="Letras">Aa</button>
        <input id="volume" type="range" min="0" max="1" step="0.01" value="0.8" aria-label="Volumen">
      </div>
    </footer>
    <nav class="mobile-nav" aria-label="Navegación móvil">
      <a href="#/" data-route="/">⌂<span>Inicio</span></a>
      <a href="#/library" data-route="/library">▤<span>Biblioteca</span></a>
      <a href="#/playlists" data-route="/playlists">☷<span>Playlists</span></a>
      <a href="#/settings" data-route="/settings">⚙<span>Ajustes</span></a>
    </nav>
    <input id="audio-files" type="file" accept="audio/*,.flac" multiple hidden>
  </div>
</body>
</html>
