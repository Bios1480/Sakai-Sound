<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#070b14">
  <meta name="description" content="Sakai-Sound: tu música, organizada y reproducida desde este dispositivo.">
  <title>Sakai-Sound</title>
  <link rel="stylesheet" href="assets/css/tokens.css?v=8">
  <link rel="stylesheet" href="assets/css/app.css?v=26">
  <script type="module" src="assets/js/app.js?v=33"></script>
</head>
<body>
  <div class="app-shell" id="app">
    <header class="topbar">
      <a class="brand" href="#/" aria-label="Sakai-Sound, inicio" data-i18n-aria="shell.brandHome">
        <img src="assets/images/sakai-sound-logo.jpg" alt="" class="brand-logo">
        <span>SAKAI<span class="brand-muted">-SOUND</span></span>
      </a>
      <button class="icon-button mobile-menu" data-action="toggle-menu" aria-label="Abrir navegación" data-i18n-aria="shell.openNav" aria-expanded="false">☰</button>
      <form class="search" id="search-form" role="search">
        <span aria-hidden="true">⌕</span>
        <input id="global-search" type="search" placeholder="Buscar canciones, artistas, álbumes..." data-i18n-placeholder="shell.searchPlaceholder" aria-label="Buscar en tu música" data-i18n-aria="shell.searchAria">
        <kbd>⌘ K</kbd>
      </form>
      <div class="top-actions">
        <button class="button button-secondary topbar-import" data-action="import">＋ <span data-i18n="shell.importMusic">Importar música</span></button>
        <a class="avatar" href="#/settings" data-action="open-account" aria-label="Modo invitado" data-i18n-aria="shell.guestMode" title="Modo invitado" data-i18n-title="shell.guestMode">G</a>
      </div>
    </header>

    <aside class="sidebar" id="sidebar" aria-label="Navegación principal" data-i18n-aria="nav.mainAria">
      <nav>
        <a href="#/" data-route="/" class="nav-link"><span class="nav-icon" aria-hidden="true">⌂</span> <span data-i18n="nav.home">Inicio</span></a>
        <a href="#/explore" data-route="/explore" class="nav-link"><span class="nav-icon" aria-hidden="true">⌕</span> <span data-i18n="nav.explore">Explorar</span></a>
        <a href="#/history" data-route="/history" class="nav-link"><span class="nav-icon" aria-hidden="true">◷</span> <span data-i18n="nav.history">Historial</span></a>
      </nav>
      <div class="nav-label nav-label-spaced" data-i18n="nav.yourCollection">TU COLECCIÓN</div>
      <nav>
        <a href="#/library" data-route="/library" class="nav-link"><span class="nav-icon" aria-hidden="true">▤</span> <span data-i18n="nav.library">Biblioteca</span></a>
        <a href="#/playlists" data-route="/playlists" class="nav-link"><span class="nav-icon" aria-hidden="true">☷</span> <span data-i18n="nav.playlists">Playlists</span></a>
        <a href="#/albums" data-route="/albums" class="nav-link"><span class="nav-icon" aria-hidden="true">▣</span> <span data-i18n="nav.albums">Álbumes</span></a>
        <a href="#/uploads" data-route="/uploads" class="nav-link"><span class="nav-icon" aria-hidden="true">↑</span> <span data-i18n="nav.uploads">Mis subidas</span></a>
        <a href="#/favorites" data-route="/favorites" class="nav-link"><span class="nav-icon" aria-hidden="true">♡</span> <span data-i18n="nav.favorites">Favoritos</span></a>
      </nav>
      <div class="sidebar-bottom">
        <a href="#/settings" data-route="/settings" class="nav-link"><span class="nav-icon" aria-hidden="true">⚙</span> <span data-i18n="nav.settings">Configuración</span></a>
        <div class="storage-note"><span class="status-dot"></span> Guardado en este dispositivo</div>
      </div>
    </aside>

    <main id="main-content" class="main-content" tabindex="-1">
      <div id="page-content" class="page-content" aria-live="polite"></div>
    </main>

    <aside class="context-panel" id="context-panel" aria-label="Panel del reproductor" data-i18n-aria="context.panelAria">
      <div class="context-heading">
        <div><span class="eyebrow" id="context-panel-eyebrow">REPRODUCTOR</span><h2 id="context-panel-title">Tu cola</h2></div>
        <button class="icon-button" data-action="close-panel" aria-label="Cerrar panel" data-i18n-aria="context.closePanel">×</button>
      </div>
      <div id="context-content"></div>
    </aside>

    <footer class="player" aria-label="Reproductor de música" data-i18n-aria="player.musicPlayerAria">
      <div class="now-playing">
        <div class="player-art" id="player-art">♫</div>
        <div class="now-copy"><strong id="player-title">Elige una canción</strong><span id="player-artist">Tu biblioteca local</span></div>
        <button class="icon-button player-favorite" data-action="toggle-current-favorite" aria-label="Añadir a favoritos" data-i18n-aria="player.addFavorites">♡</button>
      </div>
      <div class="transport">
        <div class="transport-buttons">
          <button class="icon-button optional-control" data-action="shuffle" aria-label="Aleatorio" data-i18n-aria="player.shuffle" title="Aleatorio" data-i18n-title="player.shuffle">⤨</button>
          <button class="icon-button" data-action="previous" aria-label="Anterior" data-i18n-aria="player.previous">|◀</button>
          <button class="play-button" data-action="toggle-play" aria-label="Reproducir">▶</button>
          <button class="icon-button" data-action="next" aria-label="Siguiente" data-i18n-aria="player.next">▶|</button>
          <button class="icon-button optional-control" data-action="repeat" aria-label="Repetir: desactivado" title="Repetir" data-i18n-title="player.repeat">↻</button>
        </div>
        <div class="progress-row">
          <time id="current-time">0:00</time>
          <input id="seek" type="range" min="0" max="1000" value="0" aria-label="Posición de reproducción" data-i18n-aria="player.seekAria">
          <time id="duration">0:00</time>
        </div>
      </div>
      <div class="player-tools">
        <button class="icon-button" data-action="add-current-to-playlist" aria-label="Agregar a playlist" data-i18n-aria="player.addToPlaylist">＋</button>
        <button class="icon-button" data-action="open-queue" aria-label="Abrir cola" data-i18n-aria="player.openQueue">☷</button>
        <button class="icon-button lyrics-shortcut" data-action="open-lyrics" aria-label="Abrir letras" data-i18n-aria="player.lyricsAria" title="Letras" data-i18n-title="player.lyricsTitle">Aa</button>
        <input id="volume" type="range" min="0" max="1" step="0.01" value="0.8" aria-label="Volumen" data-i18n-aria="player.volumeAria">
      </div>
    </footer>
    <nav class="mobile-nav" aria-label="Navegación móvil" data-i18n-aria="nav.mobileAria">
      <a href="#/" data-route="/">⌂<span data-i18n="nav.home">Inicio</span></a>
      <a href="#/explore" data-route="/explore">⌕<span data-i18n="nav.explore">Explorar</span></a>
      <a href="#/library" data-route="/library">▤<span data-i18n="nav.library">Biblioteca</span></a>
    </nav>

    <section id="now-playing-screen" class="now-playing-screen" hidden aria-label="Reproducción en curso">
      <div class="nps-backdrop" data-action="close-now-playing"></div>
      <div class="nps-panel">
        <div class="nps-bg" aria-hidden="true">
          <div class="nps-bg-image" id="nps-bg-image"></div>
          <div class="nps-bg-scrim"></div>
        </div>

        <header class="nps-header">
          <button class="icon-button nps-header-btn" data-action="close-now-playing" aria-label="Volver" title="Volver">﹀</button>
          <div class="nps-header-copy">
            <span class="eyebrow" id="nps-context">REPRODUCIENDO DESDE</span>
            <strong id="nps-source">Tu biblioteca</strong>
          </div>
          <button class="icon-button nps-header-btn" data-action="open-now-playing-menu" aria-label="Opciones" title="Opciones">⋯</button>
        </header>

        <div class="nps-body">
          <div class="nps-stage">
            <div class="nps-art-wrap">
              <div class="nps-art" id="nps-art"><span class="nps-art-fallback" aria-hidden="true">♫</span></div>
            </div>
          </div>

          <div class="nps-main">
            <div class="nps-meta">
              <div class="nps-meta-copy">
                <strong id="nps-title">Elige una canción</strong>
                <span id="nps-artist">Tu biblioteca local</span>
                <span id="nps-album" class="nps-album"></span>
              </div>
              <button class="icon-button nps-favorite" data-action="toggle-current-favorite" aria-label="Añadir a favoritos">♡</button>
            </div>

            <div class="nps-progress">
              <input id="nps-seek" type="range" min="0" max="1000" value="0" aria-label="Posición de reproducción">
              <div class="nps-times">
                <time id="nps-current-time">0:00</time>
                <time id="nps-duration">0:00</time>
              </div>
            </div>

            <div class="nps-controls">
              <button class="icon-button nps-transport-btn optional-control" data-action="shuffle" aria-label="Aleatorio" title="Aleatorio">⤨</button>
              <button class="icon-button nps-transport-btn" data-action="previous" aria-label="Anterior" title="Anterior">|◀</button>
              <button class="play-button nps-play" data-action="toggle-play" aria-label="Reproducir">▶</button>
              <button class="icon-button nps-transport-btn" data-action="next" aria-label="Siguiente" title="Siguiente">▶|</button>
              <button class="icon-button nps-transport-btn optional-control" data-action="repeat" aria-label="Repetir" title="Repetir">↻</button>
            </div>

            <div class="nps-secondary">
              <div class="nps-secondary-group">
                <button class="icon-button" data-action="add-current-to-playlist" aria-label="Agregar a playlist" title="Agregar a playlist">＋</button>
                <button class="icon-button lyrics-shortcut" data-action="open-lyrics" aria-label="Letras" title="Letras">Aa</button>
                <button class="icon-button" data-action="open-queue" aria-label="Abrir cola" title="Cola">☷</button>
              </div>
              <label class="nps-volume" aria-label="Volumen">
                <span aria-hidden="true">🔈</span>
                <input id="nps-volume" type="range" min="0" max="1" step="0.01" value="0.8" aria-label="Volumen">
              </label>
            </div>

            <div id="nps-youtube-slot" class="nps-youtube-slot" hidden>
              <div class="nps-youtube-label"><span class="eyebrow">FUENTE</span><strong>Reproductor oficial de YouTube</strong></div>
              <div id="nps-youtube-host" class="nps-youtube-host"></div>
              <p class="nps-youtube-note">Este vídeo se reproduce con el reproductor embebido oficial de YouTube.</p>
            </div>
          </div>
        </div>

        <div id="nps-drawer" class="nps-drawer" hidden>
          <div class="nps-drawer-head">
            <strong id="nps-drawer-title">Cola</strong>
            <button class="icon-button" data-action="close-nps-drawer" aria-label="Cerrar">×</button>
          </div>
          <div id="nps-drawer-content" class="nps-drawer-content"></div>
        </div>
      </div>
    </section>
    <input id="audio-files" type="file" accept="audio/*,.flac" multiple hidden>
  </div>
</body>
</html>
