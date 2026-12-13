# Backend de Sakai-Sound (PHP 8 + MySQL 8 / MariaDB 10.4+)

Módulo privado de persistencia y API. Nada de esta carpeta se sirve por HTTP: el
`.htaccess` responde 403 y el único punto de entrada público es `public/api/`.

## Estructura

```text
app/                      Lógica privada (namespace Sakai\)
├── bootstrap.php         Autoload, .env, sesión segura
├── Config/               Env y conexión PDO única
├── Http/                 Despachador JSON y ApiException
├── Middleware/           Sesión/CSRF (Auth) y RateLimit
├── Helpers/              Validación, MIME real, MP4, límites de subida
├── Repositories/         SQL con sentencias preparadas
├── Services/             Reglas de negocio y transacciones
└── Controllers/          Entrada de cada endpoint

database/                 Esquema y utilidades CLI
├── schema.sql            Esquema canónico (17 tablas y 4 vistas)
├── php/                  Copia histórica de la capa de datos de la fase 2
├── scripts/setup.php     Crea la base/tablas (idempotente)
├── scripts/status.php    Resumen de tablas y vistas
├── scripts/migrate_to_target.php  Copia esquema/datos a TiDB o MySQL remoto
└── tests/                Pruebas de base de datos e integración HTTP

Dockerfile.vercel         Imagen FrankenPHP para Vercel (public/ como raíz)
Caddyfile                 Servidor HTTP del contenedor (PHP + estáticos)
docker/php.ini            Límites y opcache de producción
public/api/               Endpoints HTTP (única superficie pública)
```

El `.env` real vive en la raíz del proyecto, fuera de `public/`. En Vercel los
valores llegan por variables de entorno y el contenedor no incluye `.env`.

## Configuración

```env
DB_HOST=127.0.0.1
DB_PORT=3307
DB_NAME=sakai_sound
DB_USER=...
DB_PASSWORD=...
```

En el entorno examinado, MariaDB reportó `@@port=3307`; usa ese puerto solo si es el puerto de conexión real de PHP. `app/Config/Database.php` crea una única conexión PDO con excepciones, `utf8mb4`,
`SET time_zone = '+00:00'` y `ATTR_EMULATE_PREPARES = false`. Por eso los
marcadores nombrados no se repiten dentro de una misma sentencia.

El `.env` es opcional. En hosting (por ejemplo Vercel o EthioDeploy) las variables
llegan desde el panel y el addon MySQL puede inyectar `DATABASE_URL`; `Env` la
interpreta y completa `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` y
`DB_PASSWORD`. Las variables del servidor siempre tienen prioridad sobre el
`.env` local, que sigue funcionando igual en XAMPP.

Para TiDB Cloud Starter añade el TLS y el límite de fila:

```env
DB_HOST=gateway01.us-east-1.prod.aws.tidbcloud.com
DB_PORT=4000
DB_NAME=sakai_sound
DB_USER=xxxxxxxx.root
DB_PASSWORD=...
DB_TXN_ENTRY_SIZE_LIMIT=125829120
SESSION_DRIVER=database
```

`DB_SSL_CA` es opcional: para hosts `*.tidbcloud.com` se usa automáticamente el
bundle de certificados del sistema. `DB_SSL_VERIFY=0` desactiva la verificación
(solo para diagnóstico; no se recomienda).

## Base de datos

La base `sakai_sound` usa InnoDB y `utf8mb4_unicode_ci`. El esquema canónico
define 17 tablas y 4 vistas: las 14 tablas originales, `php_sesiones` (sesiones
PHP en Vercel), `upload_sessions` y `upload_chunks` (subida fragmentada). No se
recrea ni se elimina nada al aplicar el esquema.

`database/scripts/migrate_to_target.php` copia esquema y datos a un MySQL/TiDB
remoto sin modificar el origen. Primero ejecuta una simulación; con `--apply`
crea el esquema, exige que el destino esté vacío, copia filas y BLOBs y verifica
conteos, tamaños y checksums.

```powershell
# Crear lo que falte sin borrar datos
C:\xampp\php\php.exe database\scripts\setup.php

# Estado de tablas y vistas
C:\xampp\php\php.exe database\scripts\status.php

# Diagnóstico con la MISMA conexión PDO que usa la API (solo lectura)
C:\xampp\php\php.exe database\scripts\diagnose.php
```

## API HTTP

Todas las respuestas son JSON con el sobre
`{"success": true, "data": {...}, "message": "..."}` o
`{"success": false, "message": "..."}`. Las rutas son relativas a `public/`.

| Método | Endpoint | Sesión | CSRF | Descripción |
| --- | --- | --- | --- | --- |
| GET | `api/health.php` | No | No | Estado general, sin datos del servidor |
| GET | `api/auth/me.php` | No | No | Sesión actual y token CSRF |
| POST | `api/auth/register.php` | No | Sí | Crear cuenta e iniciar sesión |
| POST | `api/auth/login.php` | No | Sí | Iniciar sesión (usuario o correo) |
| POST | `api/auth/logout.php` | Sí | Sí | Cerrar sesión y renovar token |
| POST | `api/auth/update.php` | Sí | Sí | Cambiar usuario, correo o avatar |
| GET | `api/library/list.php` | Sí | No | Canciones, favoritos y límites de subida |
| POST | `api/library/upload.php` | Sí | Sí | Subir audio a `archivos_musica.contenido` |
| POST | `api/library/upload-init.php` | Sí | Sí | Iniciar subida fragmentada |
| POST | `api/library/upload-chunk.php` | Sí | Sí | Guardar un fragmento (multipart) |
| POST | `api/library/upload-complete.php` | Sí | Sí | Reconstruir y guardar el archivo |
| POST | `api/library/update.php` | Sí | Sí | Editar metadatos o favorito |
| POST | `api/library/delete.php` | Sí | Sí | Borrar canción propia |
| GET/HEAD | `api/library/stream.php?id=` | Sí | No | Audio con `Range` y reproducción progresiva |
| GET | `api/playlists/list.php` | Sí | No | Playlists del usuario |
| POST | `api/playlists/create.php` | Sí | Sí | Crear playlist |
| POST | `api/playlists/update.php` | Sí | Sí | Renombrar y sincronizar canciones |
| POST | `api/playlists/delete.php` | Sí | Sí | Borrar playlist (conserva canciones) |
| POST | `api/playlists/add-track.php` | Sí | Sí | Añadir canción |
| POST | `api/playlists/remove-track.php` | Sí | Sí | Quitar canción |
| POST | `api/playlists/reorder.php` | Sí | Sí | Reordenar canciones |
| GET | `api/favorites/list.php` | Sí | No | IDs favoritos |
| POST | `api/favorites/toggle.php` | Sí | Sí | Alternar favorito sin duplicados |
| GET | `api/history/list.php?limit=` | Sí | No | Eventos de reproducción |
| POST | `api/history/register.php` | Sí | Sí | Registrar inicio de reproducción |
| POST | `api/history/finish.php` | Sí | Sí | Cerrar evento con segundos |
| POST | `api/history/clear.php` | Sí | Sí | Borrar historial |
| GET | `api/settings/get.php` | Sí | No | Preferencias JSON |
| POST | `api/settings/save.php` | Sí | Sí | Guardar preferencias JSON |

Las rutas de escritura exigen `X-CSRF-Token`, obtenido de `auth/me.php` o de
cualquier respuesta de autenticación. Los recursos ajenos responden 404 y la
falta de sesión responde 401. Los errores internos incluyen un `errorId`; el
log privado registra ese ID, endpoint, clase, archivo/línea y SQLSTATE/código
del controlador PDO para permitir identificar el fallo sin exponer SQL al cliente.

## Flujo de subida y streaming

1. El navegador envía `multipart/form-data` con el archivo y sus metadatos.
   Si supera el límite de una petición (Vercel: 4.5 MB), usa la subida
   fragmentada.
2. En la subida fragmentada, `upload-init.php` valida nombre/tamaño y crea la
   sesión; `upload-chunk.php` guarda fragmentos de 3 MB en `upload_chunks`;
   `upload-complete.php` los reconstruye en `/tmp` y continúa con el flujo
   normal.
3. Se valida el MIME real con `finfo`, se revisa la firma de audio, el tamaño
   real y, en MP4, la existencia de una pista `soun`/`mp4a`.
4. Se calcula SHA-256; `UNIQUE (usuario_id, checksum)` evita duplicados (409).
5. Dentro de una transacción se inserta el binario con `PDO::PARAM_LOB` en
   `archivos_musica`, la fila de `musicas` y los metadatos de artista/álbum.
6. `stream.php` comprueba sesión y propiedad, cierra la sesión PHP para no
   bloquearla, lee el BLOB por bloques y responde 200 o 206 con `Range`,
   `Content-Range`, `Accept-Ranges`, MIME y `Content-Disposition: inline`.

## Seguridad

- Sentencias preparadas en todas las consultas; sin SQL interpolado.
- Sesión PHP con `HttpOnly`, `SameSite=Lax`, `use_strict_mode` y `Secure` cuando
  la petición es HTTPS. En Vercel, `SESSION_DRIVER=database` guarda la sesión en
  `php_sesiones` (con fallback seguro si MySQL no responde).
- Token CSRF por sesión con `hash_equals` y rotación al iniciar sesión.
- Límite de intentos de autenticación en `cache_api` (5 por 15 minutos).
- Validación de entrada y de tamaño antes de tocar la base de datos.
- Errores internos registrados en el log del servidor; el cliente solo recibe un
  mensaje genérico, nunca SQL, rutas ni credenciales.
- `health.php` no expone configuración ni datos de conexión.

## Diagnóstico de producción

`database/scripts/diagnose.php` usa `app/Config/Database.php`, exactamente igual que los endpoints. Comprueba base/puerto conectados, columnas esperadas, vistas, índices únicos y ejecuta las consultas reales de biblioteca, playlists, favoritos, historial y preferencias con el ID neutro `0`. Es de solo lectura y debe ejecutarse por CLI:

```bash
php database/scripts/diagnose.php
```

No publiques su salida completa si contiene nombres internos del proveedor; elimina primero los campos de usuario de conexión. No muestra contraseñas.

## Pruebas

```powershell
# Base de datos: conexión, esquema, restricciones y round-trip LONGBLOB
C:\xampp\php\php.exe database\tests\run_all.php

# Integración HTTP real (requiere un servidor)
C:\xampp\php\php.exe -S 127.0.0.1:8099 -t public
C:\xampp\php\php.exe database\tests\http_api_test.php http://127.0.0.1:8099
```

La suite de base de datos ejecuta 172 comprobaciones y la de integración HTTP 81.
Ambas terminan con 0 fallos y limpian las cuentas y archivos de prueba.

## Límites conocidos

- Subida máxima efectiva: 64 MiB (menor entre `upload_max_filesize`,
  `post_max_size`, `max_allowed_packet` y el tope propio). En Vercel los
  archivos grandes se dividen en fragmentos de 3 MB; MySQL/TiDB debe tener
  `max_allowed_packet` suficiente para el archivo completo.
- En TiDB Cloud, `DB_TXN_ENTRY_SIZE_LIMIT=125829120` eleva el límite de fila
  (6 MiB por defecto) para el `LONGBLOB` de audio.
- El streaming lee el BLOB por bloques desde MySQL; es suficiente para uso local
  o demo, no para alta concurrencia.
- No hay endpoints de YouTube Data API, IFrame API ni Musixmatch.
