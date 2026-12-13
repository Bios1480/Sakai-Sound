# Sakai-Sound

> **Despliegue Vercel:** usa el contenedor FrankenPHP definido en `Dockerfile.vercel` y la configuración de esta guía. Render también está soportado mediante `Dockerfile` y `render.yaml`. Las letras utilizan LRCLIB y no requieren API Key.



Reproductor musical web con dos modos de uso:

- **Invitado:** la biblioteca, playlists, favoritos, historial y preferencias se
  guardan en IndexedDB del navegador. No requiere MySQL.
- **Cuenta:** la misma interfaz carga esos datos desde MySQL y reproduce el audio
  en streaming desde la base de datos.

No usa Node.js, npm, React, Vue ni Angular. Es PHP 8 + MySQL 8 + JavaScript ES6
en módulos, con el reproductor y el diseño existentes.

## Requisitos

- PHP 8.0 o posterior con `pdo_mysql`, `fileinfo`, `json` y `session`.
- MySQL 8.0 o MariaDB 10.4+ para el modo cuenta (opcional para invitado).
- Navegador moderno con IndexedDB, `fetch`, `HTMLAudioElement` y reproducción embebida de YouTube.
- Claves opcionales de YouTube Data API y Musixmatch para descubrimiento y letras.

## Inicio rápido

1. Copia `.env.example` como `.env` en esta carpeta y ajusta las credenciales.
2. Comprueba la base de datos:

```powershell
C:\xampp\php\php.exe database\scripts\status.php
```

3. Sirve `public/` con PHP o Apache:

```powershell
C:\xampp\php\php.exe -S localhost:8000 -t public
```

Abre <http://localhost:8000>. También funciona como
`http://localhost/.../Sakai-Sound-Desde-Cero/public/` con Apache/XAMPP.

Si el inicio de sesión o el registro no termina, comprueba la conexión con
`C:\xampp\php\php.exe database\scripts\status.php` y revisa
`C:\xampp\mysql\data\mysql_error.log`. La autenticación requiere que MySQL
responda al handshake, no solo que el puerto esté abierto; la interfaz informa
de un timeout si el endpoint no responde.

## Despliegue en Vercel (contenedor) + TiDB Cloud

La aplicación sigue siendo PHP + MySQL; no se reescribió a Node.js. Se publica
como un único contenedor FrankenPHP:

- `Dockerfile.vercel`: imagen `dunglas/frankenphp:1-php8.3`, instala `pdo_mysql`
  y `ca-certificates`, y sirve `public/` como document root.
- `Caddyfile`: ejecuta PHP y sirve los estáticos; `app/`, `database/` y `.env`
  quedan fuera del document root.
- `vercel.json`: fuerza el preset `container`.
- `.vercelignore` / `.dockerignore`: excluyen `.git`, `.env`, backups y logs.

### 1. Base de datos TiDB Cloud Starter

1. Crea un cluster **TiDB Cloud Starter** (MySQL compatible, TLS obligatorio y
   sin tarjeta). Si el cluster está en `sa-east-1` (São Paulo), `vercel.json`
   apunta a `gru1` para minimizar la latencia.
2. En **Connect** copia host, puerto `4000`, usuario y base. El usuario suele
   incluir un prefijo, por ejemplo `xxxxxxxx.root`.
3. La base puede llamarse `sakai_sound`; el script de migración la crea si falta.
4. Copia localmente los datos existentes **sin modificar la base de origen**:

```bash
# Exporta las credenciales en la sesión de tu terminal (no las escribas en el repo)
export SOURCE_DB_HOST=127.0.0.1 SOURCE_DB_PORT=3306 SOURCE_DB_NAME=sakai_sound
export SOURCE_DB_USER=... SOURCE_DB_PASSWORD=...
export TARGET_DB_HOST=... TARGET_DB_PORT=4000 TARGET_DB_NAME=sakai_sound
export TARGET_DB_USER=... TARGET_DB_PASSWORD=...

# Simulación: solo lee y cuenta, no escribe en el destino
php database/scripts/migrate_to_target.php

# Aplicar sobre una base destino vacía (crea esquema, copia datos y BLOBs)
php database/scripts/migrate_to_target.php --apply
```

El script no borra tablas ni bases: aborta si el destino ya contiene datos. Al
final compara conteos, tamaños y checksums de `archivos_musica`.

TiDB limita cada fila a 6 MiB por defecto. Las canciones se guardan en un
`LONGBLOB`, así que la conexión eleva el límite de sesión con
`DB_TXN_ENTRY_SIZE_LIMIT=125829120` (120 MiB). En MySQL/MariaDB esa variable no
existe y el ajuste se ignora.

### 2. Proyecto en Vercel

1. Importa `Bios1480/Sakai-Sound` en Vercel o ejecuta `vercel` desde la raíz. No
   subas el `.env` real.
2. Inicializa la base de datos antes del primer despliegue. Si migras una base
  existente, el paso anterior aplica el esquema. Para una base vacía, importa
  `database/schema.sql` desde la consola SQL del proveedor. El contenedor no
  incluye `database/` ni ejecuta migraciones durante el arranque. El usuario
  MySQL debe poder leer y escribir las tablas; también necesita permiso para
  crear las tablas auxiliares `php_sesiones` y `upload_chunks` si aún no existen.
3. Define las variables en **Settings → Environment Variables** para
   **Production** y **Preview** (si usas la integración oficial de TiDB Cloud en
   Vercel, las variables `TIDB_HOST`, `TIDB_PORT`, `TIDB_DATABASE`, `TIDB_USER`,
   `TIDB_PASSWORD` y `DATABASE_URL` también se reconocen automáticamente):

| Variable | Valor |
| --- | --- |
| `DB_HOST` | `gateway01.sa-east-1.prod.aws.tidbcloud.com` |
| `DB_PORT` | `4000` |
| `DB_NAME` | `sakai-sound-db` (o la base creada en TiDB) |
| `DB_USER` | `248hFLc1DeBrWpg.root` |
| `DB_PASSWORD` | Contraseña de TiDB Cloud |
| `DB_TXN_ENTRY_SIZE_LIMIT` | `125829120` (automático en `*.tidbcloud.com`; `0` para desactivar) |
| `DB_SSL_VERIFY` | `1` (TLS activo automáticamente para `*.tidbcloud.com`) |
| `SESSION_DRIVER` | `database` (activo por defecto en el contenedor de Vercel) |
| `YOUTUBE_API_KEY` | Clave de YouTube Data API v3 |
| `YOUTUBE_REGION` | `BR` |
| `YOUTUBE_LANGUAGE` | `es` |
| `MUSIXMATCH_API_KEY` | Opcional, solo si se usan letras |

4. Despliega primero **Preview** y revisa los logs. `https://<dominio>/api/health.php`
  debe devolver HTTP 200 con `"database":"ok"`; un fallo de conexión devuelve
  HTTP 503. Prueba registro, login,
   subida de una canción, reproducción con `Range`, playlists y cierre de sesión.
5. Si Preview está sano, promueve a **Production**.

### Subidas por fragmentos

Vercel limita el cuerpo de cada petición HTTP a 4.5 MB. Por eso:

- Los archivos pequeños siguen usando `api/library/upload.php`.
- Los que superan el límite de una petición se envían con
  `upload-init.php` → `upload-chunk.php` (fragmentos de 3 MB) →
  `upload-complete.php`.
- Los fragmentos se guardan temporalmente en `upload_sessions` /
  `upload_chunks` y se reconstruyen en `/tmp` antes de validar y guardar el
  `LONGBLOB`. Las tablas se limpian al completar o a las 24 horas.

### Sesiones en un entorno sin estado

Con `SESSION_DRIVER=database`, PHP guarda la sesión en la tabla `php_sesiones`
en lugar del sistema de archivos efímero de Vercel. Así el login y el token
CSRF sobreviven a reinicios y a varias réplicas. En local, sin esa variable, se
siguen usando archivos de sesión como antes.

## Despliegue en EthioDeploy (PHP-FPM/nginx)

Sakai-Sound se despliega sin cambiar su arquitectura. EthioDeploy detecta PHP
plano y ejecuta nginx + PHP-FPM con `public/` como document root cuando existe
`public/index.php`. La aplicación **no depende de `.htaccess`** para enrutar:
la navegación usa rutas hash del navegador y la API se consume mediante archivos
`.php` directos (`api/auth/login.php`, `api/library/stream.php`, etc.). Por eso
también funciona en nginx, donde los `.htaccess` no se leen.

1. Conecta el repositorio `Bios1480/Sakai-Sound` y añade un addon **MySQL 8**.
   El addon inyecta `DATABASE_URL` en el contenedor (formato
   `mysql://usuario:contrasena@host:3306/base_de_datos`). No crees ni subas un
   `.env` al repositorio.
2. En **Settings → Environment variables** define las variables que no aporta el
   addon (tabla siguiente). Puedes marcar las claves como *runtime only* para que
   no entren en la imagen de build.
3. Importa `database/schema.sql` desde la pestaña **Database** si la base del
   addon está vacía. El esquema no fija el nombre de la base de datos, así que se
   aplica sobre la base del addon; en local `database/scripts/setup.php` sigue
   creando `sakai_sound` si falta. La aplicación no recrea ni elimina tablas.
4. Despliega y confirma que el document root sea `public/` (EthioDeploy lo detecta
   automáticamente; si el panel permite elegirlo, selecciónalo).
5. Cada cambio de variables de entorno requiere un nuevo despliegue para que el
   contenedor reciba los valores.

| Variable | Necesaria | Origen / uso |
| --- | --- | --- |
| `DATABASE_URL` | Sí, para el modo cuenta | La inyecta el addon MySQL de EthioDeploy. `Env` la interpreta y completa `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` y `DB_PASSWORD`; las credenciales percent-encoded se decodifican. |
| `YOUTUBE_API_KEY` | Para buscar en YouTube | Se configura en el panel; se lee solo en PHP. |
| `YOUTUBE_REGION` | Opcional | Región de YouTube; por defecto `BR`. |
| `YOUTUBE_LANGUAGE` | Opcional | Idioma de relevancia; por defecto `es`. |
| `MUSIXMATCH_API_KEY` | Opcional | Letras de Musixmatch; no es necesaria para el resto de la app. |

Las variables del servidor siempre tienen prioridad sobre el `.env` local. Si
existe `DATABASE_URL` y no se declaran `DB_*` en el panel, la conexión se arma a
partir de esa URL; si se declaran `DB_*` explícitas, esas ganan. El `.env` de
XAMPP no se modifica ni se versiona (`.gitignore` lo excluye).

## Modos de uso

| Acción | Invitado | Cuenta |
| --- | --- | --- |
| Importar audio | Se guarda en IndexedDB | Se sube a `archivos_musica.contenido` |
| Reproducir | Blob local | Streaming PHP con `Range` desde MySQL |
| Biblioteca, playlists, favoritos, historial | IndexedDB | MySQL |
| Preferencias | IndexedDB | MySQL (JSON) y aplicación inmediata |
| Migración local | — | Voluntaria y confirmada, sin duplicados |

La migración a cuenta solo se ejecuta cuando el usuario la pide, informa cuántas
canciones se migraron, omitieron o fallaron, y no borra las copias locales hasta
una segunda confirmación.

## Estructura

- `public/index.php`: entrada de la aplicación y estructura accesible.
- `public/assets/js/app.js`: coordinación de vistas, formularios y acciones.
- `public/assets/js/services/LibraryService.js`: capa híbrida IndexedDB/API.
- `public/assets/js/services/ApiClient.js`: sesión, CSRF y métodos de la API.
- `public/assets/js/playback/PlaybackManager.js`: reproductor único para Blob y
  URLs remotas.
- `public/api/`: endpoints HTTP (30 archivos, todos JSON salvo el streaming).
- `app/`: lógica privada (controladores, servicios, repositorios, middleware).
- `database/`: esquema canónico, scripts CLI y pruebas.

## Funcionalidades

- Navegación SPA: Inicio, Descubrir, Explorar, Biblioteca, Favoritos, Playlists,
  Mis subidas, Álbumes, Historial y Configuración.
- Importación y subida con validación real de MIME, tamaño y checksum SHA-256.
- Reproducción con progreso, volumen, anterior/siguiente, aleatorio, repetición,
  cola y continuidad durante la navegación.
- Playlists editables con reordenación; favoritos sin duplicados; historial por
  evento de reproducción.
- Temas Dark Editorial, Minimal, Glassmorphism, Retro, Cyberpunk, Neon,
  Monocromático y Personalizado, con preferencias persistentes.
- Registro, inicio y cierre de sesión con contraseñas hasheadas, sesiones PHP
  seguras, CSRF y límite de intentos.

## API

La tabla completa de endpoints está en [`database/README.md`](database/README.md).
Resumen: `api/auth/*`, `api/library/*` (incluye `stream.php` y la subida
fragmentada `upload-init.php`, `upload-chunk.php`, `upload-complete.php`),
`api/playlists/*`, `api/favorites/*`, `api/history/*`, `api/settings/*` y
`api/health.php`, `api/youtube/*` y `api/musixmatch/*`. Las escrituras requieren `X-CSRF-Token`; los recursos ajenos
responden 404.

## Pruebas

```powershell
C:\xampp\php\php.exe database\tests\run_all.php
C:\xampp\php\php.exe -S 127.0.0.1:8099 -t public
C:\xampp\php\php.exe database\tests\http_api_test.php http://127.0.0.1:8099
```

- Base de datos y LONGBLOB: 172 comprobaciones.
- Integración HTTP (auth, CSRF, subida, checksum, Range, playlists, favoritos,
  historial, preferencias, aislamiento entre usuarios, rate limit): 81.
- Las interacciones puramente visuales (arrastrar, atajos, diseño) se verifican
  manualmente en el navegador.

## Límites conocidos

- La subida admite hasta 64 MiB por canción (menor entre el tope propio,
  `upload_max_filesize`, `post_max_size` y `max_allowed_packet`). En Vercel los
  archivos grandes se envían por fragmentos de 3 MB; en MySQL local se puede
  subir en una sola petición si el límite lo permite. MySQL debe tener
  `max_allowed_packet` suficiente para el archivo completo.
- En TiDB Cloud, la conexión eleva `tidb_txn_entry_size_limit` para que una fila
  `LONGBLOB` pueda superar el límite por defecto de 6 MiB.
- La lectura del audio se hace por bloques desde MySQL; está pensada para uso
  local o demo, no para alta concurrencia.
- FLAC depende de los códecs del navegador.
- La forma de onda es una visualización compacta, no un análisis PCM.
- YouTube Music no dispone de una API pública oficial para búsqueda/reproducción de catálogo. Sakai-Sound usa YouTube Data API + IFrame Player oficial, sin descargar ni extraer audio.

## Privacidad

En modo invitado, los archivos de audio nunca salen del navegador. En modo
cuenta, solo se suben los archivos que el usuario decide subir o migrar. El
`.env` vive fuera de `public/` y `health.php` no revela configuración ni
credenciales.


## Integración 1: YouTube Data API v3

La búsqueda global consulta YouTube desde `GET /api/youtube/search.php?q=...`. La clave se lee únicamente en PHP desde `.env`; no se envía al navegador.

1. En Google Cloud Console, crea o selecciona un proyecto.
2. Habilita **YouTube Data API v3** y crea una API key.
3. Restringe la clave a YouTube Data API v3. Como la llamada sale desde PHP, usa restricción por IP del servidor cuando tu entorno lo permita, no restricción HTTP referrer.
4. Añade la clave al `.env` de la raíz:

   ```dotenv
   YOUTUBE_API_KEY=tu_clave_de_google
   YOUTUBE_REGION=BR
   YOUTUBE_LANGUAGE=es
   ```

5. Reinicia Apache si tu entorno conserva variables/configuración entre peticiones y prueba el buscador superior con el nombre de una canción o artista.

La integración devuelve hasta 15 videos que permiten inserción y muestra título, canal y miniatura con enlace al video original. La reproducción integrada dentro del reproductor Sakai-Sound será la siguiente fase mediante YouTube IFrame Player API; esta primera integración no descarga ni extrae audio de YouTube.

**Cuota:** Google documenta una cuota predeterminada de 100 llamadas diarias para `search.list`; cada búsqueda y cada página adicional consume una llamada de ese grupo. Evita búsquedas automáticas por cada tecla. Sakai-Sound consulta solamente al enviar el formulario. Consulta la cuota actual del proyecto en Google Cloud Console.


## Integración 2: YouTube IFrame Player API

Los resultados de YouTube incluyen **Reproducir aquí**. El reproductor oficial se carga bajo demanda y permite reproducción embebida cuando el video admite inserción. Algunos videos pueden bloquearla por decisión del titular; en ese caso se ofrece abrir el video en YouTube. Sakai-Sound no extrae ni descarga el audio del video. La API se carga desde `https://www.youtube.com/iframe_api` y no requiere una segunda clave.

## Integración 3: Musixmatch Lyrics API

El buscador consulta Musixmatch en paralelo con YouTube. La interfaz muestra canciones coincidentes y permite solicitar sus letras. La clave permanece en PHP y se configura en el `.env` de la raíz:

```dotenv
MUSIXMATCH_API_KEY=tu_clave_de_musixmatch
```

Obtén una clave en [Musixmatch Developer](https://developer.musixmatch.com/). El acceso, cuota, disponibilidad de letras y condiciones de visualización dependen del plan y de los términos vigentes de Musixmatch. La interfaz muestra la atribución/copyright que devuelve el proveedor; revisa y cumple sus [términos de API](https://musixmatch.com/apiterms/) antes de publicar Sakai-Sound.

## Variables externas

```dotenv
# En Vercel configura estas mismas variables en el panel del proyecto.
# En local puedes seguir usando DB_* dentro de .env.
# DB_HOST=gateway01.sa-east-1.prod.aws.tidbcloud.com
# DB_PORT=4000
# DB_NAME=sakai_sound
# DB_USER=248hFLc1DeBrWpg.root
# DB_PASSWORD=...
# DB_TXN_ENTRY_SIZE_LIMIT=125829120
# SESSION_DRIVER=database

# Alternativa: una URL de conexión completa (por ejemplo, un addon MySQL).
# DATABASE_URL=mysql://usuario:contrasena@host:3306/base_de_datos
YOUTUBE_API_KEY=
YOUTUBE_REGION=BR
YOUTUBE_LANGUAGE=es
MUSIXMATCH_API_KEY=
```

Las claves se leen en PHP. No las escribas en `public/` ni en módulos JavaScript. La IFrame Player API no requiere clave propia. El `.env` no se sube al repositorio; en Vercel configura estos valores en **Environment Variables**.
