# SAKAI-SOUND | Informe de la fase 3: conexión frontend ↔ PHP/MySQL

Fecha de ejecución: 2026-12-09
Entorno: Windows, XAMPP, PHP 8.0.30, MySQL Community Server 8.0.46 en `127.0.0.1:3306`.
Proyecto: `C:\xampp\htdocs\Sakai-Sound-Fase-1-Actualizada\Sakai-Sound-Desde-Cero`.

## Objetivo

Conectar la aplicación existente con la base `sakai_sound` sin rehacer la
interfaz, los CSS, los temas ni el reproductor: usuarios reales, biblioteca
remota, subida de audio a `LONGBLOB`, streaming, playlists, favoritos, historial,
preferencias y migración voluntaria de invitado a cuenta.

## Estado de la base de datos

- Base `sakai_sound` (MySQL 8.0.46, InnoDB, `utf8mb4_unicode_ci`) reutilizada tal
  cual: 14 tablas, 4 vistas y 17 claves foráneas.
- No se recreó, eliminó ni alteró ninguna tabla durante esta fase.
- El esquema canónico es `database/schema.sql`; el script `database/scripts/setup.php`
  sigue siendo idempotente.
- Al terminar las pruebas, todas las tablas de trabajo quedaron con 0 registros
  (se eliminaron las cuentas y archivos de prueba).

## Modos de uso

### Invitado

- `LibraryService` usa IndexedDB (`sakai-sound-local`, versión 2).
- Biblioteca, playlists, historial y preferencias funcionan sin MySQL.
- La importación guarda el `File` completo en IndexedDB y reproduce con Blob.
- Si la API no responde, `refreshSession()` cae a modo invitado y la aplicación
  sigue operativa.

### Cuenta

- `refreshSession()` consulta `api/auth/me.php`; con sesión válida carga los datos
  desde MySQL y las operaciones pasan por `ApiClient`.
- Biblioteca y playlists se leen de `library/list.php` y `playlists/list.php`.
- Favoritos se derivan del `JOIN` de la biblioteca (`favorite`) y se alternan con
  `library/update.php` o `favorites/toggle.php`.
- Preferencias: se leen de `settings/get.php`, se aplican al instante y se
  sincronizan con `settings/save.php` (debounce de 450 ms).
- El audio se reproduce desde `api/library/stream.php` con el mismo
  `PlaybackManager`; no hay un segundo reproductor.

### Migración invitado → cuenta

- Solo se ejecuta desde Configuración → Cuenta → «Migrar música local».
- Pide confirmación, calcula SHA-256 de cada archivo, omite duplicados por
  checksum y continúa si un archivo falla (resultado parcial).
- Informa cuántas canciones se migraron, omitieron o fallaron.
- Las copias locales solo se borran tras una segunda confirmación posterior al
  éxito; nunca se eliminan antes.

## Conexión del frontend con la API

- `public/assets/js/services/ApiClient.js` centraliza `fetch` al mismo origen con
  `credentials: "same-origin"`, `cache: "no-store"` y cabecera `X-CSRF-Token`.
- El token CSRF se toma de `auth/me.php`, del registro, del login y del cierre de
  sesión; el cliente lo rota cuando la API responde uno nuevo.
- `LibraryService` decide entre IndexedDB y API según `mode` (`guest`/`account`).
- `PlaybackManager.sourceFor()` acepta `track.audio` (Blob/File) o
  `track.streamUrl`; el resto de controles no cambió.
- Las rutas `streamUrl` son relativas (`api/library/stream.php?id=...`) y se
  resuelven contra la URL del documento, tanto en `/public/` como en `index.php`.
- Tras login, registro, logout o migración se recargan datos, tema y preferencias
  de reproducción, y se actualiza el avatar y el estado de almacenamiento.

## Flujo de subida

1. El formulario envía `multipart/form-data` con archivo, título, artista, álbum,
   género y duración.
2. `AudioValidator` comprueba que exista, que no exceda `UploadLimits` y que su
   MIME real (`finfo`) y extensión estén permitidos: MP3, WAV, FLAC, OGG, M4A,
   AAC y MP4.
3. Para MP4 se recorre el contenedor ISO BMFF (`Mp4Parser`) y se exige una pista
   de sonido; un MP4 sin audio se rechaza con 422.
4. Se calcula SHA-256 y se rechaza un duplicado del mismo usuario con 409.
5. En una transacción se inserta el binario con `PDO::PARAM_LOB` en
   `archivos_musica`, luego `musicas` y los metadatos de artista/álbum; si algo
   falla, se revierte todo.
6. La respuesta incluye el track con `checksum`, `size` y `streamUrl`.
7. El límite de subida que muestra el cliente es el que informa el servidor
   (`limits.maxUploadBytes` / `maxUploadMegabytes`).

## Flujo de streaming

- `library/stream.php` exige sesión y propiedad (`id` + `usuario_id`); un recurso
  ajeno responde 404 y sin sesión 401.
- Se cierra la sesión PHP antes de enviar el cuerpo para no bloquear otras
  peticiones.
- Lee el `LONGBLOB` por bloques y responde 200 o 206 con `Accept-Ranges`,
  `Content-Range`, `Content-Length`, MIME real y `Content-Disposition: inline`.
- Soporta rangos abiertos (`bytes=0-99`), de sufijo (`bytes=-16`) y devuelve 416
  cuando el rango está fuera de tamaño.
- Nunca devuelve audio en JSON ni el archivo de otro usuario.

## Endpoints

La tabla completa, con sesión y CSRF requeridos, está en
[`database/README.md`](../database/README.md).

Resumen: `api/health.php`; `api/auth/{me,register,login,logout,update}.php`;
`api/library/{list,upload,update,delete,stream}.php`;
`api/playlists/{list,create,update,delete,add-track,remove-track,reorder}.php`;
`api/favorites/{list,toggle}.php`;
`api/history/{list,register,finish,clear}.php`;
`api/settings/{get,save}.php`.

Todas las respuestas usan `{success, data, message}` o
`{success:false, message}`, con códigos 200/201/400/401/403/404/405/409/415/416/422/429/500.
Los errores internos se registran en el log del servidor y nunca llegan al
navegador con SQL, rutas o credenciales.

## Archivos creados en esta fase

Backend privado:

```text
app/bootstrap.php
app/.htaccess
app/Config/Env.php
app/Config/Database.php
app/Http/Api.php
app/Http/ApiException.php
app/Helpers/Http.php
app/Helpers/Validator.php
app/Helpers/AudioValidator.php
app/Helpers/Mp4Parser.php
app/Helpers/UploadLimits.php
app/Middleware/Auth.php
app/Middleware/RateLimit.php
app/Repositories/UserRepository.php
app/Repositories/LibraryRepository.php
app/Repositories/ArchivoRepository.php
app/Repositories/PlaylistRepository.php
app/Repositories/FavoriteRepository.php
app/Repositories/HistoryRepository.php
app/Repositories/SettingsRepository.php
app/Services/AuthService.php
app/Services/LibraryService.php
app/Services/PlaylistService.php
app/Services/HistoryService.php
app/Services/SettingsService.php
app/Controllers/AuthController.php
app/Controllers/LibraryController.php
app/Controllers/PlaylistController.php
app/Controllers/FavoriteController.php
app/Controllers/HistoryController.php
app/Controllers/SettingsController.php
```

Endpoints públicos:

```text
public/api/_init.php
public/api/health.php
public/api/auth/me.php
public/api/auth/register.php
public/api/auth/login.php
public/api/auth/logout.php
public/api/auth/update.php
public/api/library/list.php
public/api/library/upload.php
public/api/library/update.php
public/api/library/delete.php
public/api/library/stream.php
public/api/playlists/list.php
public/api/playlists/create.php
public/api/playlists/update.php
public/api/playlists/delete.php
public/api/playlists/add-track.php
public/api/playlists/remove-track.php
public/api/playlists/reorder.php
public/api/favorites/list.php
public/api/favorites/toggle.php
public/api/history/list.php
public/api/history/register.php
public/api/history/finish.php
public/api/history/clear.php
public/api/settings/get.php
public/api/settings/save.php
```

Pruebas y documentación:

```text
database/tests/http_api_test.php
database/README.md
```

Infraestructura y organización:

```text
database/.htaccess
.htaccess (bloqueo adicional de /app y /database)
```

## Archivos modificados

```text
public/index.php                              versión de caché ?v=7
public/assets/js/app.js                       auth, sesión, historial, migración, recarga
public/assets/js/services/LibraryService.js   capa híbrida IndexedDB/API, v2 de IndexedDB
public/assets/js/services/ApiClient.js        cliente API (nuevo)
public/assets/js/playback/PlaybackManager.js  Blob o streamUrl, evento ended con segundos
public/assets/js/components/SettingsPanel.js  cuenta, formularios reales, migración
public/assets/js/services/ThemeService.js     preferencias vía LibraryService
README.md                                     modos, estructura, API, pruebas
```

También se movió el módulo PHP de la fase 2 de `public/assets/database/` a
`database/` (`php/`, `scripts/`, `tests/`, `schema.sql`) y se ajustó su
`bootstrap.php` para resolver la raíz del proyecto. Se eliminaron las copias
duplicadas de `schema.sql`, `sql/verify.sql` y `migrations/` que quedaban dentro
de `public/`.

No se modificaron CSS, temas, imágenes ni la estructura visual.

## Pruebas ejecutadas y resultados reales

Comandos:

```powershell
C:\xampp\php\php.exe -l <cada archivo PHP>
node --check <cada archivo JS>
C:\xampp\php\php.exe database\tests\run_all.php
C:\xampp\php\php.exe -S 127.0.0.1:8099 -t public
C:\xampp\php\php.exe database\tests\http_api_test.php http://127.0.0.1:8099
```

Resultados:

1. Lint PHP: **72 archivos, 0 errores**.
2. Sintaxis JavaScript (`node --check`): **0 errores** en todos los módulos.
3. Suite de base de datos: **172 pruebas correctas, 0 fallidas** (conexión, 14
   tablas, vistas, 17 FKs, índices, CHECKs, JSON y round-trip LONGBLOB).
4. Integración HTTP: **81 pruebas correctas, 0 fallidas**, ejecutadas dos veces
   sobre los endpoints reales (servidor PHP integrado y Apache/XAMPP) con MySQL
   real:
   - sesión inicial, token CSRF y rechazo 403 sin token;
   - registro 201, duplicados 409, login válido 200, contraseña incorrecta 401 y
     rate limit 429 tras 5 fallos;
   - persistencia de sesión y cookie entre peticiones;
   - rechazo 422 de archivo con extensión no permitida y de MP4 sin audio;
   - subida WAV 201, checksum SHA-256 y tamaño correctos, LONGBLOB idéntico byte a
     byte y duplicado 409;
   - biblioteca remota con límite de subida informado;
   - segunda subida, edición de metadatos remotos y borrado de la canción de
     prueba con vuelta a una sola canción;
   - streaming 206 con `Range`, sufijo, 416 fuera de rango, 200 completo con
     checksum intacto y `Content-Type` de audio;
   - playlists: crear, actualizar, sincronizar, añadir canción, quitarla,
     reordenar y borrar sin eliminar canciones;
   - favoritos: alternar sin duplicados y listado;
   - historial: evento individual, segundos, listado y borrado completo;
   - preferencias: guardar y volver a leer desde MySQL;
   - aislamiento: otro usuario recibe 404 al reproducir, borrar o modificar
     recursos ajenos;
   - logout 200, retorno a invitado, token nuevo y 401 en biblioteca remota.
5. Comprobaciones de exposición con Apache:
   - `.env` → **403**;
   - `app/bootstrap.php` → **403**;
   - `database/schema.sql` → **403**;
   - `public/api/_init.php` llamado directamente → **404**;
   - `public/api/health.php` → **200** con `{"status":"ok"}`;
   - `public/api/library/list.php` sin sesión → **401**.

## Defectos encontrados y corregidos durante la integración

- PDO con prepares nativos no admite repetir `:login`; `findByLogin()` usa dos
  marcadores (`:login_username`, `:login_email`). Detectado por la prueba HTTP.
- El fallo de CSRF usaba el código no estándar 419, que Apache convertía en 500;
  ahora responde 403 con el mismo mensaje claro.
- El cierre de sesión destruía la sesión y dejaba al cliente sin CSRF válido;
  ahora la respuesta entrega uno nuevo (y el cliente lo captura).
- Los `DELETE`/`UPDATE` remotos de preferencias y la limpieza local se
  confundían en modo cuenta; se separó `clearLocal()` y el guardado remoto.
- La importación abandonaba todo el lote ante el primer archivo fallido; ahora
  acumula errores y continúa.
- Las transacciones de IndexedDB podían quedar abiertas al esperar la petición;
  ahora se captura `oncomplete` antes de leer.
- «Vaciar biblioteca» no distinguía modo invitado de cuenta; ahora el texto y la
  confirmación indican si se borra del navegador o de la cuenta.

## Verificación manual pendiente (requiere navegador)

Estas comprobaciones no se pueden automatizar con las pruebas PHP actuales y deben
hacerse abriendo la aplicación:

1. Modo invitado sin MySQL: importar, reproducir, crear playlist, favorito,
   historial y cambiar de tema; recargar y comprobar persistencia.
2. Registro desde Configuración → Cuenta, recarga de la página y persistencia de
   la sesión.
3. Subida de un archivo real, recarga y reproducción en streaming (incluido
   arrastrar la barra de progreso).
4. Playlists en la interfaz: crear, renombrar, añadir/quitar, reordenar y borrar.
5. Favoritos e historial desde los botones de la interfaz.
6. Cambio de tema y preferencias en cuenta, recarga y aplicación inmediata.
7. Migración de música local con confirmación, resultado parcial y borrado local
   posterior solo tras la segunda confirmación.
8. Continuidad del reproductor al navegar entre secciones y al cambiar de
   canción desde la cola.

## Límites y pendientes

- Subida efectiva máxima de 10 MiB; requiere `upload_max_filesize` de 10M,
  `post_max_size` de 12M y `max_allowed_packet` de al menos 16M.
- El streaming lee el BLOB desde MySQL por bloques; adecuado para uso local, no
  para alta concurrencia.
- El cliente MariaDB de XAMPP no puede autenticarse contra MySQL 8
  (`caching_sha2_password`); las pruebas usan PHP/PDO con `mysqlnd`.
- No se implementaron YouTube Data API, YouTube IFrame API ni Musixmatch.
- La verificación visual y de gestos queda pendiente en navegador, tal como se
  indica arriba; no se declara como probada.
