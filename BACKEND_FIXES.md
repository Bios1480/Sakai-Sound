# Sakai-Sound: correcciones de backend

Esta entrega conserva el diseño y los componentes visuales. Los cambios de JavaScript se limitan al cliente API y a la sincronización de sesión/datos que conecta la aplicación con PHP.

## Correcciones incluidas

- La subida ya no interpreta cualquier `SQLSTATE 23000` como una canción duplicada. El 409 por checksum solo se devuelve cuando MySQL/MariaDB identifica específicamente el índice `uq_archivos_usuario_checksum`.
- La colisión del nombre interno aleatorio se reintenta y no se presenta como checksum duplicado.
- Los errores SQL inesperados se registran en el log del servidor con un `errorId`, endpoint, archivo/línea, SQLSTATE y código del driver PDO. El navegador recibe el identificador, nunca la consulta SQL ni credenciales.
- El login exitoso ya no se presenta como fallido cuando una consulta posterior de biblioteca, playlists o historial falla. La sesión permanece activa y la interfaz informa qué sección no pudo sincronizar.
- El cargador de variables de entorno reconoce variables de proceso, `$_ENV` y `$_SERVER` antes de recurrir al archivo `.env`.
- Se incluye un diagnóstico de solo lectura que utiliza exactamente la conexión PDO de la API y ejecuta las consultas de lectura reales.

## Despliegue

1. Haz una copia de seguridad de la carpeta del proyecto.
2. Actualiza los archivos del ZIP, pero **conserva el `.env` real que ya está en tu servidor**. No lo reemplaces por `.env.example`.
3. Comprueba que `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` y `DB_PASSWORD` coinciden con los datos de conexión proporcionados por tu hosting. En las comprobaciones de esta conversación, MariaDB informó `@@port = 3307`, mientras que el `.env` del ZIP contenía `DB_PORT=3306`. Si PHP se conecta directamente a esa misma instancia, actualiza el `.env` real a `DB_PORT=3307`. Si el hosting usa un proxy, socket o puerto externo diferente, sigue el dato de conexión que proporciona el hosting y confirma el resultado con `diagnose.php`.
4. Limpia la caché del navegador o fuerza una recarga con `Ctrl + F5`. La versión del módulo JS se incrementó para evitar que el navegador reutilice el código anterior.
5. No ejecutes `database/scripts/setup.php` como intento de migración: `CREATE TABLE IF NOT EXISTS` no actualiza columnas de tablas existentes y este arreglo no requiere borrar ni recrear datos.

## Diagnóstico de la conexión real de PHP

Desde una terminal ubicada en la raíz del proyecto, ejecuta:

```bash
php database/scripts/diagnose.php
```

El informe compara la base configurada con la base realmente conectada, muestra el puerto configurado y el puerto del servidor, comprueba columnas/vistas/índices y ejecuta `library.list`, `playlists.list`, `favorites.list`, `history.list` y `settings.get` con un identificador neutro. No modifica registros ni imprime contraseñas.

Si la API vuelve a responder 500, copia el `errorId` de la respuesta JSON y busca ese mismo identificador en el log de errores PHP del hosting. El registro ya contiene la causa interna concreta.

## Validaciones de esta entrega

- Sintaxis PHP revisada con `php -l`.
- Sintaxis JavaScript revisada como módulos ES.
- Prueba aislada del clasificador SQL: checksum duplicado, otro índice único y violación de clave foránea.
- La integración real contra MariaDB/MySQL debe ejecutarse en el hosting con `database/scripts/diagnose.php` y las pruebas del proyecto. El entorno de preparación de este ZIP no dispone del driver `pdo_mysql`, así que no sería honesto afirmar que se volvió a ejecutar una prueba HTTP/DB real aquí.

## Corrección adicional: registro y sesión

- El registro de sesión en la tabla `sesiones` ahora es auxiliar: si esa tabla tiene un esquema desactualizado o no está disponible, la sesión PHP/cookie puede seguir iniciándose. El fallo auxiliar queda registrado en el log del servidor y no provoca un falso HTTP 500 en registro/login.
- El cierre de sesión tampoco queda bloqueado por un error al eliminar ese registro auxiliar.
- Se añadió `app/Helpers/Utf8.php`: las validaciones de longitud y minúsculas ya no requieren que el hosting tenga instalada la extensión opcional `mbstring`. Cuando está disponible se utiliza; cuando no, se emplea un fallback UTF-8/ASCII seguro para los identificadores admitidos.
- `ApiClient.js` incluye ahora el estado HTTP y el `errorId` en el mensaje de error, para facilitar el diagnóstico desde DevTools.
- `database/scripts/diagnose.php` informa también de la versión PHP y de la disponibilidad de `pdo_mysql` y `mbstring`.

Tras actualizar, prueba primero crear una cuenta con un usuario/correo que no se haya registrado antes. Si la petición devuelve 500, copia el texto completo del error que ahora incluirá `referencia ...`; ese identificador se corresponde con el log PHP del hosting. Si el intento anterior alcanzó a insertar el usuario antes del fallo, utiliza ese usuario para iniciar sesión en lugar de volver a registrarlo.

## Corrección: inicio de sesión y migración local → cuenta

- **Causa del login roto:** `app/Config/Env.php` tenía una línea en blanco antes de `<?php`; con `declare(strict_types=1)` es un error fatal y todos los endpoints devolvían 500.
- **Audio:** `AudioValidator` decide el formato por el contenido (finfo). Se aceptan AAC, Opus y archivos con extensión ausente o incorrecta; el MIME se guarda en forma canónica.
- **Metadatos:** artista, álbum, género y título se recortan al tamaño de su columna en lugar de fallar.
- **`max_allowed_packet`:** el límite de subida lo tiene en cuenta y el error indica cómo subirlo (p. ej. 64M).
- **Cliente:** token CSRF garantizado con reintento automático; la migración acepta audio como Blob, ArrayBuffer o data URL, conserva favoritos y muestra el motivo de cada fallo.
- **Errores:** si MySQL no responde, la API devuelve 503 con mensaje claro; `me`/`logout` no necesitan base de datos; el límite de intentos de login falla en abierto.
- Se quitaron los `error_log` de depuración y el puerto por defecto es 3306. Módulos JS en `?v=10`.
