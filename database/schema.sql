-- =====================================================================
-- SAKAI-SOUND | Esquema relacional de la base de datos
-- Motor: InnoDB | Charset: utf8mb4 | Collation: utf8mb4_unicode_ci
-- Compatible con MySQL 8.0+ y MariaDB 10.4+
-- Archivo canónico. Ejecutar completo desde una instalación limpia.
--
-- No incluye CREATE DATABASE ni USE: el esquema se aplica sobre la base de
-- datos ya seleccionada. En local, database/scripts/setup.php crea y
-- selecciona la base configurada antes de ejecutar este archivo; en un
-- hosting como EthioDeploy se importa en la base del addon MySQL.
-- =====================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

-- ---------------------------------------------------------------------
-- 4.1. usuarios
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `usuarios` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(50) NOT NULL,
  `email` VARCHAR(190) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `avatar` VARCHAR(255) NULL DEFAULT NULL,
  `account_status` ENUM('activo', 'inactivo', 'suspendido', 'pendiente') NOT NULL DEFAULT 'activo',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `last_login` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_usuarios_username` (`username`),
  UNIQUE KEY `uq_usuarios_email` (`email`),
  KEY `idx_usuarios_account_status` (`account_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Cuentas de usuario de Sakai-Sound';

-- ---------------------------------------------------------------------
-- 4.2. artistas
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `artistas` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nombre` VARCHAR(150) NOT NULL,
  `descripcion` TEXT NULL DEFAULT NULL,
  `imagen` VARCHAR(255) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_artistas_nombre` (`nombre`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Artistas musicales';

-- ---------------------------------------------------------------------
-- 4.3. albumes
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `albumes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `titulo` VARCHAR(200) NOT NULL,
  `artista_id` BIGINT UNSIGNED NOT NULL,
  `portada` VARCHAR(255) NULL DEFAULT NULL,
  `fecha_lanzamiento` DATE NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_albumes_artista` (`artista_id`),
  KEY `idx_albumes_titulo` (`titulo`),
  KEY `idx_albumes_fecha` (`fecha_lanzamiento`),
  CONSTRAINT `fk_albumes_artista`
    FOREIGN KEY (`artista_id`) REFERENCES `artistas` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Álbumes musicales y su artista';

-- ---------------------------------------------------------------------
-- 4.5. archivos_musica (el binario vive dentro de MySQL)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `archivos_musica` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `usuario_id` BIGINT UNSIGNED NOT NULL,
  `nombre_original` VARCHAR(255) NOT NULL,
  `nombre_interno` VARCHAR(255) NOT NULL,
  `mime_type` VARCHAR(100) NOT NULL,
  `formato` VARCHAR(20) NOT NULL,
  `tamano_bytes` BIGINT UNSIGNED NOT NULL,
  `contenido` LONGBLOB NOT NULL,
  `checksum` CHAR(64) NOT NULL COMMENT 'SHA-256 hexadecimal del contenido',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_archivos_nombre_interno` (`nombre_interno`),
  UNIQUE KEY `uq_archivos_usuario_checksum` (`usuario_id`, `checksum`),
  KEY `idx_archivos_usuario` (`usuario_id`),
  KEY `idx_archivos_checksum` (`checksum`),
  KEY `idx_archivos_created` (`created_at`),
  CONSTRAINT `chk_archivos_tamano` CHECK (`tamano_bytes` >= 0),
  CONSTRAINT `chk_archivos_checksum` CHECK (CHAR_LENGTH(`checksum`) = 64),
  CONSTRAINT `fk_archivos_usuario`
    FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Archivos de audio binarios almacenados en LONGBLOB';

-- ---------------------------------------------------------------------
-- 4.4. musicas
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `musicas` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `usuario_id` BIGINT UNSIGNED NULL DEFAULT NULL COMMENT 'Propietario cuando corresponde',
  `titulo` VARCHAR(200) NOT NULL,
  `artista_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `album_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `duracion` INT UNSIGNED NULL DEFAULT NULL COMMENT 'Duración en segundos',
  `genero` VARCHAR(80) NULL DEFAULT NULL,
  `fecha_lanzamiento` DATE NULL DEFAULT NULL,
  `portada` VARCHAR(255) NULL DEFAULT NULL,
  `formato` VARCHAR(20) NULL DEFAULT NULL,
  `mime_type` VARCHAR(100) NULL DEFAULT NULL,
  `origen` ENUM('upload', 'youtube', 'local') NOT NULL DEFAULT 'local',
  `archivo_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `youtube_video_id` VARCHAR(32) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_musicas_archivo` (`archivo_id`),
  KEY `idx_musicas_usuario` (`usuario_id`),
  KEY `idx_musicas_artista` (`artista_id`),
  KEY `idx_musicas_album` (`album_id`),
  KEY `idx_musicas_titulo` (`titulo`),
  KEY `idx_musicas_genero` (`genero`),
  KEY `idx_musicas_origen` (`origen`),
  KEY `idx_musicas_youtube` (`youtube_video_id`),
  KEY `idx_musicas_created` (`created_at`),
  CONSTRAINT `chk_musicas_youtube`
    CHECK (`origen` <> 'youtube' OR `youtube_video_id` IS NOT NULL),
  CONSTRAINT `fk_musicas_usuario`
    FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_musicas_artista`
    FOREIGN KEY (`artista_id`) REFERENCES `artistas` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_musicas_album`
    FOREIGN KEY (`album_id`) REFERENCES `albumes` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_musicas_archivo`
    FOREIGN KEY (`archivo_id`) REFERENCES `archivos_musica` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Metadatos de canciones (upload, youtube o local)';

-- ---------------------------------------------------------------------
-- 4.6. playlists
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `playlists` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `usuario_id` BIGINT UNSIGNED NOT NULL,
  `nombre` VARCHAR(150) NOT NULL,
  `descripcion` TEXT NULL DEFAULT NULL,
  `portada` VARCHAR(255) NULL DEFAULT NULL,
  `es_publica` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_playlists_usuario` (`usuario_id`),
  KEY `idx_playlists_publica` (`es_publica`),
  CONSTRAINT `fk_playlists_usuario`
    FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Playlists propiedad de un usuario';

-- ---------------------------------------------------------------------
-- 4.7. playlist_musicas
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `playlist_musicas` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `playlist_id` BIGINT UNSIGNED NOT NULL,
  `musica_id` BIGINT UNSIGNED NOT NULL,
  `posicion` INT UNSIGNED NOT NULL DEFAULT 0,
  `added_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_playlist_musica` (`playlist_id`, `musica_id`),
  KEY `idx_pm_playlist_posicion` (`playlist_id`, `posicion`),
  KEY `idx_pm_musica` (`musica_id`),
  CONSTRAINT `fk_pm_playlist`
    FOREIGN KEY (`playlist_id`) REFERENCES `playlists` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_pm_musica`
    FOREIGN KEY (`musica_id`) REFERENCES `musicas` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Relación ordenada entre playlists y canciones';

-- ---------------------------------------------------------------------
-- 4.8. favoritos
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `favoritos` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `usuario_id` BIGINT UNSIGNED NOT NULL,
  `musica_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_favoritos_usuario_musica` (`usuario_id`, `musica_id`),
  KEY `idx_favoritos_musica` (`musica_id`),
  KEY `idx_favoritos_created` (`created_at`),
  CONSTRAINT `fk_favoritos_usuario`
    FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_favoritos_musica`
    FOREIGN KEY (`musica_id`) REFERENCES `musicas` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Canciones favoritas por usuario (sin duplicados)';

-- ---------------------------------------------------------------------
-- 4.9. historial_reproduccion
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `historial_reproduccion` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `usuario_id` BIGINT UNSIGNED NOT NULL,
  `musica_id` BIGINT UNSIGNED NOT NULL,
  `reproduccion_iniciada` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reproduccion_finalizada` DATETIME NULL DEFAULT NULL,
  `segundos_reproducidos` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_hist_usuario_fecha` (`usuario_id`, `reproduccion_iniciada`),
  KEY `idx_hist_musica` (`musica_id`),
  KEY `idx_hist_usuario_musica` (`usuario_id`, `musica_id`),
  CONSTRAINT `fk_hist_usuario`
    FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_hist_musica`
    FOREIGN KEY (`musica_id`) REFERENCES `musicas` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Cada reproducción es un evento independiente (sin UNIQUE por canción)';

-- ---------------------------------------------------------------------
-- 4.10. configuraciones_usuario
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `configuraciones_usuario` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `usuario_id` BIGINT UNSIGNED NOT NULL,
  `configuraciones` JSON NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_config_usuario` (`usuario_id`),
  CONSTRAINT `chk_config_json` CHECK (JSON_VALID(`configuraciones`)),
  CONSTRAINT `fk_config_usuario`
    FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Preferencias extensibles del usuario en formato JSON';

-- ---------------------------------------------------------------------
-- 4.11. Tablas adicionales
-- ---------------------------------------------------------------------

-- Sesiones PHP persistentes (token opaco, sin credenciales en claro).
CREATE TABLE IF NOT EXISTS `sesiones` (
  `id` CHAR(128) NOT NULL,
  `usuario_id` BIGINT UNSIGNED NOT NULL,
  `ip_address` VARCHAR(45) NULL DEFAULT NULL,
  `user_agent` VARCHAR(255) NULL DEFAULT NULL,
  `datos` JSON NULL DEFAULT NULL,
  `last_activity` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sesiones_usuario` (`usuario_id`),
  KEY `idx_sesiones_activity` (`last_activity`),
  CONSTRAINT `fk_sesiones_usuario`
    FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Sesiones autenticadas de usuario';

-- Notificaciones internas del sistema.
CREATE TABLE IF NOT EXISTS `notificaciones` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `usuario_id` BIGINT UNSIGNED NOT NULL,
  `tipo` VARCHAR(50) NOT NULL DEFAULT 'sistema',
  `titulo` VARCHAR(150) NOT NULL,
  `mensaje` TEXT NULL DEFAULT NULL,
  `datos` JSON NULL DEFAULT NULL,
  `leida` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `read_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_notif_usuario_estado` (`usuario_id`, `leida`, `created_at`),
  CONSTRAINT `fk_notif_usuario`
    FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Notificaciones por usuario';

-- Caché de respuestas de APIs externas (YouTube, Musixmatch, etc.).
CREATE TABLE IF NOT EXISTS `cache_api` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `proveedor` VARCHAR(50) NOT NULL,
  `clave_cache` VARCHAR(191) NOT NULL,
  `respuesta` MEDIUMTEXT NOT NULL,
  `expira_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cache_proveedor_clave` (`proveedor`, `clave_cache`),
  KEY `idx_cache_expira` (`expira_at`),
  CONSTRAINT `chk_cache_clave` CHECK (CHAR_LENGTH(`clave_cache`) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Caché de integraciones externas futuras';

-- Letras por canción y fuente.
CREATE TABLE IF NOT EXISTS `letras` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `musica_id` BIGINT UNSIGNED NOT NULL,
  `fuente` VARCHAR(50) NOT NULL DEFAULT 'manual',
  `contenido` MEDIUMTEXT NOT NULL,
  `esta_sincronizada` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_letras_musica_fuente` (`musica_id`, `fuente`),
  KEY `idx_letras_musica` (`musica_id`),
  CONSTRAINT `fk_letras_musica`
    FOREIGN KEY (`musica_id`) REFERENCES `musicas` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Letras de canciones';

-- Sesiones PHP cuando SESSION_DRIVER=database (Vercel no conserva archivos).
-- `datos` contiene la sesión serializada de PHP; nunca credenciales en claro.
CREATE TABLE IF NOT EXISTS `php_sesiones` (
  `id` VARCHAR(128) NOT NULL,
  `datos` MEDIUMBLOB NOT NULL,
  `last_activity` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_php_sesiones_activity` (`last_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Sesiones PHP para entornos sin sistema de archivos persistente';

-- Subidas por fragmentos para el límite de 4.5 MB por petición de Vercel.
CREATE TABLE IF NOT EXISTS `upload_sessions` (
  `usuario_id` BIGINT UNSIGNED NOT NULL,
  `upload_id` CHAR(32) NOT NULL,
  `nombre_original` VARCHAR(255) NOT NULL,
  `tamano_total` BIGINT UNSIGNED NOT NULL,
  `total_chunks` INT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`usuario_id`, `upload_id`),
  KEY `idx_upload_sessions_created` (`created_at`),
  CONSTRAINT `fk_upload_sessions_usuario`
    FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Metadatos de subidas fragmentadas';

CREATE TABLE IF NOT EXISTS `upload_chunks` (
  `usuario_id` BIGINT UNSIGNED NOT NULL,
  `upload_id` CHAR(32) NOT NULL,
  `idx` INT UNSIGNED NOT NULL,
  `datos` LONGBLOB NOT NULL,
  PRIMARY KEY (`usuario_id`, `upload_id`, `idx`),
  CONSTRAINT `fk_upload_chunks_session`
    FOREIGN KEY (`usuario_id`, `upload_id`)
    REFERENCES `upload_sessions` (`usuario_id`, `upload_id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Fragmentos temporales de subidas grandes';

-- ---------------------------------------------------------------------
-- Vistas de lectura segura (excluyen siempre el binario LONGBLOB)
-- ---------------------------------------------------------------------
CREATE OR REPLACE VIEW `vw_archivos_musica_meta` AS
SELECT
  `id`,
  `usuario_id`,
  `nombre_original`,
  `nombre_interno`,
  `mime_type`,
  `formato`,
  `tamano_bytes`,
  `checksum`,
  `created_at`
FROM `archivos_musica`;

CREATE OR REPLACE VIEW `vw_musicas_biblioteca` AS
SELECT
  m.`id`,
  m.`usuario_id`,
  m.`titulo`,
  ar.`nombre` AS `artista`,
  al.`titulo` AS `album`,
  m.`duracion`,
  m.`genero`,
  m.`fecha_lanzamiento`,
  m.`portada`,
  m.`formato`,
  m.`mime_type`,
  m.`origen`,
  m.`archivo_id`,
  m.`youtube_video_id`,
  m.`created_at`,
  m.`updated_at`
FROM `musicas` m
LEFT JOIN `artistas` ar ON ar.`id` = m.`artista_id`
LEFT JOIN `albumes` al ON al.`id` = m.`album_id`;

CREATE OR REPLACE VIEW `vw_playlist_contenido` AS
SELECT
  pm.`id` AS `playlist_musica_id`,
  pm.`playlist_id`,
  p.`usuario_id` AS `playlist_usuario_id`,
  pm.`musica_id`,
  pm.`posicion`,
  pm.`added_at`,
  m.`titulo`,
  ar.`nombre` AS `artista`,
  al.`titulo` AS `album`,
  m.`duracion`,
  m.`genero`,
  m.`origen`
FROM `playlist_musicas` pm
INNER JOIN `playlists` p ON p.`id` = pm.`playlist_id`
INNER JOIN `musicas` m ON m.`id` = pm.`musica_id`
LEFT JOIN `artistas` ar ON ar.`id` = m.`artista_id`
LEFT JOIN `albumes` al ON al.`id` = m.`album_id`;

CREATE OR REPLACE VIEW `vw_historial_detalle` AS
SELECT
  h.`id`,
  h.`usuario_id`,
  h.`musica_id`,
  m.`titulo`,
  ar.`nombre` AS `artista`,
  h.`reproduccion_iniciada`,
  h.`reproduccion_finalizada`,
  h.`segundos_reproducidos`,
  h.`created_at`
FROM `historial_reproduccion` h
INNER JOIN `musicas` m ON m.`id` = h.`musica_id`
LEFT JOIN `artistas` ar ON ar.`id` = m.`artista_id`;

-- =====================================================================
-- Fin del esquema de Sakai-Sound.
-- Este archivo no elimina tablas ni datos existentes.
-- =====================================================================
