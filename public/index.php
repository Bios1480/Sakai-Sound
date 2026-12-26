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
  <link rel="stylesheet" href="assets/css/app.css?v=27">
  <script type="module" src="assets/js/app.js?v=38"></script>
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
          <button class="icon-button" data-action="previous" aria-label="Anterior" data-i18n-aria="player.previous"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M6 5v14M19 6l-9 6 9 6z" fill="currentColor"/></svg></button>
          <button class="play-button" data-action="toggle-play" aria-label="Reproducir">▶</button>
          <button class="icon-button" data-action="next" aria-label="Siguiente" data-i18n-aria="player.next"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M18 5v14M5 6l9 6-9 6z" fill="currentColor"/></svg></button>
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
          <button class="icon-button nps-header-btn" data-action="close-now-playing" aria-label="Volver" title="Volver">
            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </button>
          <div class="nps-header-copy">
            <span class="eyebrow" id="nps-context">REPRODUCIENDO DESDE</span>
            <strong id="nps-source">Tu biblioteca</strong>
          </div>
          <button class="icon-button nps-header-btn" data-action="open-now-playing-menu" aria-label="Opciones" title="Opciones">
            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="5" cy="12" r="1.7" fill="currentColor"/><circle cx="12" cy="12" r="1.7" fill="currentColor"/><circle cx="19" cy="12" r="1.7" fill="currentColor"/></svg>
          </button>
        </header>

        <div class="nps-body">
          <div class="nps-stage">
            <div class="nps-art-wrap">
              <div class="nps-art" id="nps-art">
                <div class="nps-art-fallback" aria-hidden="true">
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
                </div>
              </div>
            </div>
          </div>

          <div class="nps-main">
            <div class="nps-meta">
              <div class="nps-meta-copy">
                <strong id="nps-title">Elige una canción</strong>
                <span id="nps-artist">Tu biblioteca local</span>
                <span id="nps-album" class="nps-album"></span>
              </div>
              <button class="icon-button nps-favorite nps-icon-btn" data-action="toggle-current-favorite" aria-label="Añadir a favoritos" title="Favorito">
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 21s-7.5-4.35-10.2-8.7C.33 9.96 1.02 7.2 2.88 5.34A5.4 5.4 0 0 1 12 6.24a5.4 5.4 0 0 1 9.12-.9c1.86 1.86 2.55 4.62 1.08 6.96C19.5 16.65 12 21 12 21Z" fill="none" stroke="currentColor" stroke-width="1.8"/></svg>
              </button>
            </div>

            <div class="nps-progress">
              <input id="nps-seek" type="range" min="0" max="1000" value="0" aria-label="Posición de reproducción">
              <div class="nps-times">
                <time id="nps-current-time">0:00</time>
                <time id="nps-duration">0:00</time>
              </div>
            </div>

            <div class="nps-controls">
              <button class="icon-button nps-transport-btn nps-icon-btn optional-control" data-action="shuffle" aria-label="Aleatorio" title="Aleatorio">
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M16 3h5v5M4 20l16-16M4 4l7 7M13 13l3 3M16 21h5v-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
              </button>
              <button class="icon-button nps-transport-btn nps-icon-btn" data-action="previous" aria-label="Anterior" title="Anterior">
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 5v14M19 6l-9 6 9 6z" fill="currentColor"/></svg>
              </button>
              <button class="play-button nps-play" data-action="toggle-play" aria-label="Reproducir">
                <svg class="nps-play-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8 5.5v13l11-6.5L8 5.5z" fill="currentColor"/></svg>
              </button>
              <button class="icon-button nps-transport-btn nps-icon-btn" data-action="next" aria-label="Siguiente" title="Siguiente">
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M18 5v14M5 6l9 6-9 6z" fill="currentColor"/></svg>
              </button>
              <button class="icon-button nps-transport-btn nps-icon-btn optional-control" data-action="repeat" aria-label="Repetir" title="Repetir">
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M17 2l4 4-4 4M3 11V9a4 4 0 0 1 4-4h14M7 22l-4-4 4-4M21 13v2a4 4 0 0 1-4 4H3" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
              </button>
            </div>

            <div class="nps-secondary">
              <div class="nps-secondary-group">
                <button class="icon-button nps-icon-btn" data-action="add-current-to-playlist" aria-label="Agregar a playlist" title="Agregar a playlist">
                  <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 5v14M5 12h14" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                </button>
                <button class="icon-button nps-icon-btn lyrics-shortcut" data-action="open-lyrics" aria-label="Letras" title="Letras">
                  <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M7 7h6M7 11h4M6 3h9l3 3v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </button>
                <button class="icon-button nps-icon-btn" data-action="open-queue" aria-label="Abrir cola" title="Cola">
                  <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                </button>
              </div>
              <div class="nps-volume-wrap">
                <button class="icon-button nps-icon-btn nps-volume-btn" id="nps-volume-btn" data-action="toggle-mute" aria-label="Silenciar" title="Volumen">
                  <svg class="nps-vol-icon nps-vol-on" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4 9v6h3l4 4V5L7 9H4Z" fill="currentColor"/><path d="M15 9a4 4 0 0 1 0 6M18.5 6.5a7 7 0 0 1 0 11" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
                  <svg class="nps-vol-icon nps-vol-muted" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4 9v6h3l4 4V5L7 9H4Z" fill="currentColor"/><path d="M16 9l5 5M21 9l-5 5" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
                </button>
                <input id="nps-volume" type="range" min="0" max="1" step="0.01" value="0.8" aria-label="Volumen">
              </div>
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
            <button class="icon-button nps-icon-btn" data-action="close-nps-drawer" aria-label="Cerrar">
              <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
            </button>
          </div>
          <div id="nps-drawer-content" class="nps-drawer-content"></div>
        </div>
      </div>
    </section>
    <input id="audio-files" type="file" accept="audio/*,.flac" multiple hidden>
  </div>
</body>
</html>
