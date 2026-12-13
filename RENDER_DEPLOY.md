# Despliegue de Sakai-Sound en Render + TiDB Cloud

## Incluido en esta adaptación

- `Dockerfile`: PHP 8.3 con FrankenPHP, PDO MySQL, mbstring y OPcache.
- `render.yaml`: blueprint de Render con variables sensibles solicitadas manualmente.
- `Caddyfile`: sirve `public/` y escucha en el puerto `PORT` de Render.
- LRCLIB: búsqueda y consulta de letras sin API Key.

## Crear el servicio

1. Sube estos cambios a la rama `main` de `Bios1480/Sakai-Sound`.
2. En Render selecciona **New > Blueprint** y conecta el repositorio.
3. Render detectará `render.yaml`. Confirma la creación del Web Service `sakai-sound`.
4. Añade los valores de conexión de TiDB y `YOUTUBE_API_KEY` cuando Render los solicite.
5. Espera al deploy y comprueba `/api/health.php`.

## Variables necesarias

- `DB_HOST`: endpoint público de TiDB Cloud.
- `DB_PORT`: normalmente `4000` para TiDB Cloud Starter.
- `DB_NAME`: nombre de la base de datos importada.
- `DB_USER`: usuario mostrado por TiDB Connect.
- `DB_PASSWORD`: contraseña generada en TiDB.
- `SESSION_DRIVER=database`: las sesiones deben persistir en MySQL/TiDB, no en el disco efímero.
- `DB_SSL_VERIFY=1`: mantiene la verificación TLS.
- `DB_TXN_ENTRY_SIZE_LIMIT=125829120`: ajuste de sesión existente en el proyecto para las filas BLOB grandes de TiDB; verificar que el cluster/plan permite el tamaño de archivo que se pretende subir.
- `YOUTUBE_API_KEY`: clave privada de YouTube Data API v3.
- `YOUTUBE_REGION=BR` y `YOUTUBE_LANGUAGE=es`.

No configures `MUSIXMATCH_API_KEY`: LRCLIB no necesita clave para búsquedas/lectura. LRCLIB solicita un `User-Agent` identificable y el cliente incluido lo envía; respeta los límites de uso y reintenta más tarde ante HTTP 429.

## Migración de la base de datos

No ejecutes la migración hasta que TiDB esté creado y la base de destino esté vacía. Conserva un dump de respaldo de phpMyAdmin. El script `database/scripts/migrate_to_target.php` debe ejecutarse desde un entorno PHP CLI con acceso de red tanto a MySQL local como a TiDB, usando credenciales suministradas mediante variables de entorno. No publiques ni adjuntes `.env` real.

## Límites importantes del plan gratuito

Render Free duerme tras 15 minutos sin tráfico y su filesystem es efímero. No guardes subidas ni sesiones en archivos locales. El proyecto debe usar `SESSION_DRIVER=database`; los audios se guardan en MySQL/TiDB como BLOB. Render también puede suspender un servicio gratuito si genera un volumen inusualmente alto de tráfico saliente. Para un proyecto de presentación es útil, pero no es una garantía de disponibilidad de producción.

## Pruebas después del deploy

1. `https://TU-SERVICIO.onrender.com/api/health.php` debe devolver JSON con `status: ok`.
2. Prueba registro/inicio de sesión y recarga para confirmar sesiones persistentes.
3. Prueba búsqueda de YouTube.
4. Prueba búsqueda y apertura de letras en LRCLIB.
5. Prueba reproducción de un audio existente y subida pequeña.
6. Comprueba favoritos, playlists e historial.

`/api/health.php` comprueba que PHP responde, no que la base de datos esté conectada. Para verificar la DB, prueba el login o usa el script de diagnóstico desde CLI.
