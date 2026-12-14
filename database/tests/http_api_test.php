<?php
declare(strict_types=1);

/**
 * Pruebas de integración HTTP contra la API real (PHP + MySQL).
 *
 * Uso:
 *   1) php -S 127.0.0.1:8099 -t public
 *   2) php database/tests/http_api_test.php http://127.0.0.1:8099
 *
 * Cubre: auth, CSRF, upload a LONGBLOB, checksum, streaming con Range,
 * propiedad de recursos, playlists, favoritos, historial y preferencias.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

use Sakai\Config\Database;
use Sakai\Helpers\Mp4Parser;

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8099', '/');
$passed = 0;
$failed = 0;
$failures = [];
$cookies = [];
$csrf = '';

function check(bool $condition, string $message): void
{
    global $passed, $failed, $failures;

    if ($condition) {
        $passed++;
        echo "  [OK] {$message}\n";
        return;
    }

    $failed++;
    $failures[] = $message;
    echo "  [FALLO] {$message}\n";
}

function cookieHeader(): string
{
    global $cookies;

    return implode('; ', array_map(
        static fn (string $name, string $value): string => $name . '=' . $value,
        array_keys($cookies),
        array_values($cookies)
    ));
}

/**
 * @param array{json?:mixed,multipart?:array<string,mixed>,csrf?:bool,headers?:list<string>} $options
 * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
 */
function request(string $method, string $path, array $options = []): array
{
    global $base, $cookies, $csrf;

    $headers = ['Accept: application/json'];
    $body = '';

    if (array_key_exists('json', $options)) {
        $headers[] = 'Content-Type: application/json';
        $body = json_encode($options['json'], JSON_UNESCAPED_UNICODE);
    }

    if (isset($options['multipart'])) {
        $boundary = '----SakaiTest' . bin2hex(random_bytes(8));
        $parts = [];

        foreach ($options['multipart'] as $name => $value) {
            if (is_array($value) && isset($value['file'])) {
                $parts[] = "--{$boundary}\r\n"
                    . "Content-Disposition: form-data; name=\"{$name}\"; filename=\"{$value['filename']}\"\r\n"
                    . "Content-Type: {$value['type']}\r\n\r\n"
                    . $value['file'] . "\r\n";
                continue;
            }

            $parts[] = "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"{$name}\"\r\n\r\n"
                . (string) $value . "\r\n";
        }

        $body = implode('', $parts) . "--{$boundary}--\r\n";
        $headers[] = 'Content-Type: multipart/form-data; boundary=' . $boundary;
    }

    if (!empty($options['csrf'])) {
        $headers[] = 'X-CSRF-Token: ' . $csrf;
    }

    $cookie = cookieHeader();
    if ($cookie !== '') {
        $headers[] = 'Cookie: ' . $cookie;
    }

    foreach ($options['headers'] ?? [] as $extra) {
        $headers[] = $extra;
    }

    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 60,
        ],
    ]);

    $raw = @file_get_contents($base . $path, false, $context);

    if ($raw === false) {
        throw new RuntimeException("No se pudo conectar con {$base}{$path}");
    }

    $responseHeaders = $http_response_header ?? [];
    $status = 0;
    $parsed = [];

    foreach ($responseHeaders as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match)) {
            $status = (int) $match[1];
            continue;
        }

        if (stripos($line, 'Set-Cookie:') === 0) {
            $cookieValue = trim(substr($line, strlen('Set-Cookie:')));
            $first = explode(';', $cookieValue)[0] ?? '';
            $pair = explode('=', $first, 2);

            if (count($pair) === 2) {
                if ($pair[1] === '') {
                    unset($cookies[$pair[0]]);
                } else {
                    $cookies[$pair[0]] = $pair[1];
                }
            }

            continue;
        }

        $colon = strpos($line, ':');
        if ($colon !== false) {
            $parsed[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
        }
    }

    $json = null;
    if (str_contains(strtolower($parsed['content-type'] ?? ''), 'application/json')) {
        $json = json_decode($raw, true);

        // Igual que el frontend: guarda el token CSRF que rota la API.
        $token = $json['csrfToken'] ?? ($json['data']['csrfToken'] ?? null);
        if (is_string($token) && $token !== '') {
            $GLOBALS['csrf'] = $token;
        }
    }

    return ['status' => $status, 'headers' => $parsed, 'body' => $raw, 'json' => $json];
}

function makeWav(int $samples = 8000): string
{
    $data = '';

    for ($index = 0; $index < $samples; $index++) {
        $value = (int) (sin($index / 10) * 12000);
        $data .= pack('v', $value < 0 ? $value + 65536 : $value);
    }

    $fmt = pack('vvVVvv', 1, 1, 8000, 16000, 2, 16);

    return 'RIFF' . pack('V', 4 + 8 + strlen($fmt) + 8 + strlen($data)) . 'WAVE'
        . 'fmt ' . pack('V', strlen($fmt)) . $fmt
        . 'data' . pack('V', strlen($data)) . $data;
}

function makeMp4WithoutAudio(): string
{
    $ftyp = pack('N', 24) . 'ftyp' . 'isom' . pack('N', 512) . 'isom';
    $hdlr = pack('N', 32) . 'hdlr' . pack('N', 0) . pack('N', 0) . 'vide' . pack('N', 0) . pack('N', 0) . pack('N', 0);
    $mdia = pack('N', 8 + strlen($hdlr)) . 'mdia' . $hdlr;
    $trak = pack('N', 8 + strlen($mdia)) . 'trak' . $mdia;
    $moov = pack('N', 8 + strlen($trak)) . 'moov' . $trak;

    return $ftyp . $moov;
}

$pdo = Database::connection();
$suffix = bin2hex(random_bytes(5));
$username = 'http_' . $suffix;
$email = $username . '@example.test';
$password = 'Sakai-Http-123!';
$wav = makeWav();
$wav2 = makeWav(4000);
$musicId = '';

echo "\n== Integración HTTP ==\n";

try {
    // -----------------------------------------------------------------
    echo "\n-- Sesión y CSRF --\n";
    $me = request('GET', '/api/auth/me.php');
    check($me['status'] === 200, 'GET auth/me.php responde 200.');
    check(($me['json']['data']['authenticated'] ?? null) === false, 'La sesión inicial es de invitado.');
    $csrf = (string) ($me['json']['data']['csrfToken'] ?? '');
    check(strlen($csrf) === 64, 'La API entrega un token CSRF de sesión.');

    $blocked = request('POST', '/api/auth/register.php', [
        'json' => ['username' => $username, 'email' => $email, 'password' => $password],
    ]);
    check($blocked['status'] === 403, 'Registro sin CSRF se rechaza con 403.');

    // -----------------------------------------------------------------
    echo "\n-- Registro y sesión persistente --\n";
    $register = request('POST', '/api/auth/register.php', [
        'csrf' => true,
        'json' => ['username' => $username, 'email' => $email, 'password' => $password],
    ]);
    check($register['status'] === 201, 'Registro válido responde 201.');
    check(($register['json']['data']['authenticated'] ?? null) === true, 'El registro inicia sesión.');
    check(($register['json']['data']['user']['username'] ?? '') === $username, 'El usuario registrado se devuelve.');
    $csrf = (string) ($register['json']['data']['csrfToken'] ?? $csrf);

    $me = request('GET', '/api/auth/me.php');
    check(($me['json']['data']['authenticated'] ?? null) === true, 'La sesión persiste entre solicitudes.');
    check(cookieHeader() !== '', 'La cookie de sesión se mantiene en el cliente.');

    $duplicate = request('POST', '/api/auth/register.php', [
        'csrf' => true,
        'json' => ['username' => $username, 'email' => $email, 'password' => $password],
    ]);
    check($duplicate['status'] === 409, 'No se permite registrar el mismo usuario dos veces.');

    // -----------------------------------------------------------------
    echo "\n-- Subida validada a LONGBLOB --\n";
    $wrong = request('POST', '/api/library/upload.php', [
        'csrf' => true,
        'multipart' => [
            'audio' => ['file' => 'no es audio', 'filename' => 'nota.txt', 'type' => 'text/plain'],
            'title' => 'Archivo inválido',
        ],
    ]);
    check($wrong['status'] === 422, 'La subida con extensión no permitida se rechaza (422).');

    $mp4NoAudio = request('POST', '/api/library/upload.php', [
        'csrf' => true,
        'multipart' => [
            'audio' => ['file' => makeMp4WithoutAudio(), 'filename' => 'sin-audio.mp4', 'type' => 'video/mp4'],
            'title' => 'MP4 sin audio',
        ],
    ]);
    check($mp4NoAudio['status'] === 422, 'Un MP4 sin pista de audio se rechaza (422).');

    $upload = request('POST', '/api/library/upload.php', [
        'csrf' => true,
        'multipart' => [
            'audio' => ['file' => $wav, 'filename' => 'Prueba - Tono.wav', 'type' => 'audio/wav'],
            'title' => 'Tono de prueba',
            'artist' => 'Artista HTTP',
            'album' => 'Álbum HTTP',
            'duration' => '1',
        ],
    ]);
    check($upload['status'] === 201, 'La subida WAV válida responde 201.');
    $track = $upload['json']['data']['track'] ?? [];
    $musicId = (string) ($track['id'] ?? '');
    check($musicId !== '', 'La respuesta incluye el id de la canción.');
    check(($track['checksum'] ?? '') === hash('sha256', $wav), 'El checksum SHA-256 coincide con el archivo.');
    check(($track['size'] ?? 0) === strlen($wav), 'El tamaño almacenado coincide con el archivo.');
    check(($track['streamUrl'] ?? '') !== '', 'La canción incluye una URL de streaming.');

    $row = $pdo->prepare('SELECT a.contenido, a.checksum FROM archivos_musica a INNER JOIN musicas m ON m.archivo_id = a.id WHERE m.id = :id');
    $row->execute([':id' => (int) $musicId]);
    $stored = $row->fetch();
    check($stored !== false && hash('sha256', (string) $stored['contenido']) === hash('sha256', $wav), 'El LONGBLOB guardado coincide byte a byte.');

    $duplicateUpload = request('POST', '/api/library/upload.php', [
        'csrf' => true,
        'multipart' => [
            'audio' => ['file' => $wav, 'filename' => 'Prueba - Tono.wav', 'type' => 'audio/wav'],
            'title' => 'Tono de prueba',
        ],
    ]);
    check($duplicateUpload['status'] === 409, 'El mismo checksum se rechaza como duplicado (409).');

    // -----------------------------------------------------------------
    echo "\n-- Listado y streaming con Range --\n";
    $list = request('GET', '/api/library/list.php');
    check($list['status'] === 200, 'GET library/list.php responde 200.');
    $tracks = $list['json']['data']['tracks'] ?? [];
    check(count($tracks) === 1, 'La biblioteca remota contiene una canción.');
    check(($list['json']['data']['limits']['maxUploadBytes'] ?? 0) > 0, 'La API informa el límite de subida.');

    $streamPath = '/api/library/stream.php?id=' . rawurlencode($musicId);
    $partial = request('GET', $streamPath, ['headers' => ['Range: bytes=0-99']]);
    check($partial['status'] === 206, 'El streaming con Range responde 206.');
    check(strlen($partial['body']) === 100, 'El fragmento Range tiene 100 bytes.');
    check(($partial['headers']['accept-ranges'] ?? '') === 'bytes', 'La respuesta anuncia Accept-Ranges.');
    check(str_contains($partial['headers']['content-range'] ?? '', 'bytes 0-99/'), 'Content-Range es correcto.');
    check(substr($partial['body'], 0, 4) === 'RIFF', 'El fragmento contiene el inicio real del WAV.');

    $suffixRange = request('GET', $streamPath, ['headers' => ['Range: bytes=-16']]);
    check($suffixRange['status'] === 206, 'El rango de sufijo responde 206.');
    check(strlen($suffixRange['body']) === 16, 'El rango de sufijo devuelve 16 bytes.');

    $badRange = request('GET', $streamPath, ['headers' => ['Range: bytes=999999999-']]);
    check($badRange['status'] === 416, 'Un rango fuera de tamaño responde 416.');

    $full = request('GET', $streamPath);
    check($full['status'] === 200, 'El streaming completo responde 200.');
    check(hash('sha256', $full['body']) === hash('sha256', $wav), 'El streaming completo conserva el checksum.');
    check(($full['headers']['content-type'] ?? '') !== '', 'El streaming devuelve un Content-Type de audio.');

    $anonymous = request('GET', $streamPath);
    // Reutiliza la sesión actual; el acceso anónimo se prueba aparte abajo.

    // -----------------------------------------------------------------
    echo "\n-- Playlists, favoritos e historial --\n";
    $create = request('POST', '/api/playlists/create.php', [
        'csrf' => true,
        'json' => ['name' => 'Playlist HTTP', 'description' => 'Prueba', 'songIds' => [(int) $musicId]],
    ]);
    check($create['status'] === 201, 'Crear playlist responde 201.');
    $playlist = $create['json']['data']['playlist'] ?? [];
    $playlistId = (string) ($playlist['id'] ?? '');
    check($playlistId !== '', 'La respuesta incluye el id de la playlist.');

    $sync = request('POST', '/api/playlists/update.php', [
        'csrf' => true,
        'json' => ['id' => $playlistId, 'name' => 'Playlist HTTP 2', 'songIds' => [(int) $musicId]],
    ]);
    check($sync['status'] === 200, 'Actualizar playlist responde 200.');
    check(($sync['json']['data']['playlist']['name'] ?? '') === 'Playlist HTTP 2', 'El nombre de la playlist se actualiza.');
    check(($sync['json']['data']['playlist']['songIds'] ?? []) === [$musicId], 'La playlist sincronizada contiene la canción indicada.');

    $reorder = request('POST', '/api/playlists/reorder.php', [
        'csrf' => true,
        'json' => ['id' => $playlistId, 'songIds' => [(int) $musicId]],
    ]);
    check($reorder['status'] === 200, 'Reordenar playlist responde 200.');

    echo "\n-- Añadir y quitar canciones de una playlist --\n";
    $upload2 = request('POST', '/api/library/upload.php', [
        'csrf' => true,
        'multipart' => [
            'audio' => ['file' => $wav2, 'filename' => 'Segunda - Cancion.wav', 'type' => 'audio/wav'],
            'title' => 'Segunda canción',
        ],
    ]);
    check($upload2['status'] === 201, 'Se sube una segunda canción distinta.');
    $secondId = (string) ($upload2['json']['data']['track']['id'] ?? '');
    check($secondId !== '' && $secondId !== $musicId, 'La segunda canción tiene un id propio.');

    $addTrack = request('POST', '/api/playlists/add-track.php', [
        'csrf' => true,
        'json' => ['playlistId' => (int) $playlistId, 'musicId' => (int) $secondId],
    ]);
    check($addTrack['status'] === 200, 'Añadir canción a la playlist responde 200.');
    $afterAdd = request('GET', '/api/playlists/list.php');
    $addedPlaylist = null;
    foreach ($afterAdd['json']['data']['playlists'] ?? [] as $item) {
        if ((string) ($item['id'] ?? '') === $playlistId) {
            $addedPlaylist = $item;
        }
    }
    check($addedPlaylist !== null && in_array($secondId, $addedPlaylist['songIds'] ?? [], true), 'La playlist contiene la canción añadida.');

    $removeTrack = request('POST', '/api/playlists/remove-track.php', [
        'csrf' => true,
        'json' => ['playlistId' => (int) $playlistId, 'musicId' => (int) $secondId],
    ]);
    check($removeTrack['status'] === 200, 'Quitar canción de la playlist responde 200.');
    $afterRemove = request('GET', '/api/playlists/list.php');
    $removedPlaylist = null;
    foreach ($afterRemove['json']['data']['playlists'] ?? [] as $item) {
        if ((string) ($item['id'] ?? '') === $playlistId) {
            $removedPlaylist = $item;
        }
    }
    check($removedPlaylist !== null && !in_array($secondId, $removedPlaylist['songIds'] ?? [], true), 'La canción ya no está en la playlist.');

    $metadata = request('POST', '/api/library/update.php', [
        'csrf' => true,
        'json' => ['id' => $secondId, 'title' => 'Segunda editada', 'artist' => 'Artista HTTP', 'album' => 'Álbum HTTP', 'favorite' => false],
    ]);
    check($metadata['status'] === 200, 'Editar metadatos remotos responde 200.');
    check(($metadata['json']['data']['track']['title'] ?? '') === 'Segunda editada', 'El título remoto se actualiza.');

    $deleteSecond = request('POST', '/api/library/delete.php', [
        'csrf' => true,
        'json' => ['id' => $secondId],
    ]);
    check($deleteSecond['status'] === 200, 'Eliminar la canción de prueba responde 200.');
    $listAfterDelete = request('GET', '/api/library/list.php');
    check(count($listAfterDelete['json']['data']['tracks'] ?? []) === 1, 'La biblioteca vuelve a tener una sola canción.');

    $fav = request('POST', '/api/favorites/toggle.php', [
        'csrf' => true,
        'json' => ['musicId' => (int) $musicId],
    ]);
    check($fav['status'] === 200 && ($fav['json']['data']['favorite'] ?? null) === true, 'Alternar favorito lo activa.');
    $favAgain = request('POST', '/api/favorites/toggle.php', [
        'csrf' => true,
        'json' => ['musicId' => (int) $musicId],
    ]);
    check(($favAgain['json']['data']['favorite'] ?? null) === false, 'Alternar de nuevo lo desactiva sin duplicados.');
    request('POST', '/api/favorites/toggle.php', ['csrf' => true, 'json' => ['musicId' => (int) $musicId]]);
    $favList = request('GET', '/api/favorites/list.php');
    check(in_array($musicId, $favList['json']['data']['ids'] ?? [], true), 'El favorito aparece en el listado.');

    $history = request('POST', '/api/history/register.php', [
        'csrf' => true,
        'json' => ['musicId' => (int) $musicId, 'seconds' => 0],
    ]);
    check($history['status'] === 201, 'Registrar reproducción responde 201.');
    $historyId = (string) ($history['json']['data']['historyId'] ?? '');
    $finish = request('POST', '/api/history/finish.php', [
        'csrf' => true,
        'json' => ['historyId' => (int) $historyId, 'seconds' => 1],
    ]);
    check($finish['status'] === 200, 'Finalizar reproducción responde 200.');
    $historyList = request('GET', '/api/history/list.php');
    $events = $historyList['json']['data']['history'] ?? [];
    check(count($events) === 1 && ($events[0]['songId'] ?? '') === $musicId, 'El historial guarda el evento de la canción.');
    check(($events[0]['seconds'] ?? 0) >= 1, 'El historial conserva los segundos reproducidos.');

    $clearHistory = request('POST', '/api/history/clear.php', ['csrf' => true]);
    check($clearHistory['status'] === 200, 'Borrar historial responde 200.');
    $emptyHistory = request('GET', '/api/history/list.php');
    check(count($emptyHistory['json']['data']['history'] ?? []) === 0, 'El historial queda vacío tras borrarlo.');

    // -----------------------------------------------------------------
    echo "\n-- Preferencias y persistencia --\n";
    $save = request('POST', '/api/settings/save.php', [
        'csrf' => true,
        'json' => ['settings' => ['theme' => 'neon', 'playback.volume' => 0.55]],
    ]);
    check($save['status'] === 200, 'Guardar preferencias responde 200.');
    $settings = request('GET', '/api/settings/get.php');
    check(($settings['json']['data']['settings']['theme'] ?? '') === 'neon', 'Las preferencias se leen de MySQL.');
    check(abs((float) ($settings['json']['data']['settings']['playback.volume'] ?? 0) - 0.55) < 0.001, 'El volumen guardado se conserva.');

    // -----------------------------------------------------------------
    echo "\n-- Aislamiento entre usuarios --\n";
    $otherCookies = $cookies;
    $cookies = [];
    $csrf = '';
    $me2 = request('GET', '/api/auth/me.php');
    $csrf2 = (string) ($me2['json']['data']['csrfToken'] ?? '');
    $suffix2 = bin2hex(random_bytes(5));
    $username2 = 'http2_' . $suffix2;
    $register2 = request('POST', '/api/auth/register.php', [
        'csrf' => true,
        'json' => ['username' => $username2, 'email' => $username2 . '@example.test', 'password' => 'Sakai-Http-456!'],
    ]);
    check($register2['status'] === 201, 'Se registra un segundo usuario.');

    $foreignStream = request('GET', $streamPath);
    check($foreignStream['status'] === 404, 'Otro usuario no puede reproducir el archivo ajeno (404).');

    $foreignDelete = request('POST', '/api/library/delete.php', [
        'csrf' => true,
        'json' => ['id' => $musicId],
    ]);
    check($foreignDelete['status'] === 404, 'Otro usuario no puede borrar la canción ajena (404).');

    $foreignPlaylist = request('POST', '/api/playlists/update.php', [
        'csrf' => true,
        'json' => ['id' => $playlistId, 'name' => 'Robada'],
    ]);
    check($foreignPlaylist['status'] === 404, 'Otro usuario no puede modificar la playlist ajena (404).');

    // Restaura la sesión del propietario.
    $cookies = $otherCookies;
    $csrf = '';
    $meOwner = request('GET', '/api/auth/me.php');
    $csrf = (string) ($meOwner['json']['data']['csrfToken'] ?? '');

    // -----------------------------------------------------------------
    echo "\n-- Eliminar playlist conserva canciones --\n";
    $deletePlaylist = request('POST', '/api/playlists/delete.php', [
        'csrf' => true,
        'json' => ['id' => $playlistId],
    ]);
    check($deletePlaylist['status'] === 200, 'Eliminar playlist responde 200.');
    $listAfter = request('GET', '/api/library/list.php');
    check(count($listAfter['json']['data']['tracks'] ?? []) === 1, 'La canción sigue en la biblioteca tras borrar la playlist.');

    // -----------------------------------------------------------------
    echo "\n-- Guardar video de YouTube --\n";
    $videoId = 'vid' . $suffix;

    $invalidVideo = request('POST', '/api/youtube/save.php', [
        'csrf' => true,
        'json' => ['youtubeId' => 'id no válido', 'title' => 'Video inválido'],
    ]);
    check($invalidVideo['status'] === 422, 'Un identificador de video inválido responde 422.');

    $savedVideo = request('POST', '/api/youtube/save.php', [
        'csrf' => true,
        'json' => ['youtubeId' => $videoId, 'title' => 'Video de prueba HTTP', 'artist' => 'Canal HTTP'],
    ]);
    check($savedVideo['status'] === 200, 'Guardar un video de YouTube responde 200.');
    $videoTrack = $savedVideo['json']['data']['track'] ?? [];
    $videoTrackId = (int) ($videoTrack['id'] ?? 0);
    check($videoTrackId > 0, 'El video guardado devuelve un id de biblioteca real.');
    check(($videoTrack['origin'] ?? '') === 'youtube', 'El video guardado se marca con origen "youtube".');
    check(($videoTrack['youtubeId'] ?? '') === $videoId, 'El track expone el identificador de YouTube.');
    check(array_key_exists('streamUrl', $videoTrack) && $videoTrack['streamUrl'] === null, 'El video de YouTube no expone streamUrl.');
    check((int) ($videoTrack['duration'] ?? -1) === 0, 'Sin duración conocida el track queda en 0.');

    $videoAgain = request('POST', '/api/youtube/save.php', [
        'csrf' => true,
        'json' => ['youtubeId' => $videoId, 'title' => 'Video de prueba HTTP', 'artist' => 'Canal HTTP'],
    ]);
    check($videoAgain['status'] === 200, 'Volver a guardar el mismo video responde 200.');
    check(
        (int) (($videoAgain['json']['data']['track']['id'] ?? 0)) === $videoTrackId,
        'El guardado repetido reutiliza el mismo id (sin duplicados).'
    );

    $videoDuration = request('POST', '/api/youtube/save.php', [
        'csrf' => true,
        'json' => ['youtubeId' => $videoId, 'title' => 'Video de prueba HTTP', 'artist' => 'Canal HTTP', 'duration' => 210],
    ]);
    check(
        (int) (($videoDuration['json']['data']['track']['duration'] ?? 0)) === 210,
        'La duración se completa al conocerse.'
    );

    $videoLibrary = request('GET', '/api/library/list.php');
    $listedVideo = null;
    foreach ($videoLibrary['json']['data']['tracks'] ?? [] as $remoteTrack) {
        if ((int) ($remoteTrack['id'] ?? 0) === $videoTrackId) {
            $listedVideo = $remoteTrack;
        }
    }
    check($listedVideo !== null, 'El video de YouTube aparece en la biblioteca remota.');

    $videoPlaylist = request('POST', '/api/playlists/create.php', [
        'csrf' => true,
        'json' => ['name' => 'Playlist YouTube', 'description' => 'Prueba'],
    ]);
    check($videoPlaylist['status'] === 201, 'Se puede crear una playlist para el video de YouTube.');
    $videoPlaylistId = (string) ($videoPlaylist['json']['data']['playlist']['id'] ?? '');

    $videoAddTrack = request('POST', '/api/playlists/add-track.php', [
        'csrf' => true,
        'json' => ['playlistId' => (int) $videoPlaylistId, 'musicId' => $videoTrackId],
    ]);
    check($videoAddTrack['status'] === 200, 'El video de YouTube se añade a la playlist (200).');
    $videoPlaylists = request('GET', '/api/playlists/list.php');
    $videoPlaylistAfter = null;
    foreach ($videoPlaylists['json']['data']['playlists'] ?? [] as $remotePlaylist) {
        if ((string) ($remotePlaylist['id'] ?? '') === $videoPlaylistId) {
            $videoPlaylistAfter = $remotePlaylist;
        }
    }
    check(
        $videoPlaylistAfter !== null
            && in_array((string) $videoTrackId, array_map('strval', $videoPlaylistAfter['songIds'] ?? []), true),
        'El video de YouTube queda dentro de la playlist.'
    );

    $videoFavorite = request('POST', '/api/library/update.php', [
        'csrf' => true,
        'json' => ['id' => $videoTrackId, 'favorite' => true],
    ]);
    check($videoFavorite['status'] === 200, 'Se puede marcar el video como favorito.');
    check(
        ($videoFavorite['json']['data']['track']['favorite'] ?? false) === true,
        'El video de YouTube queda favorito en la biblioteca remota.'
    );

    $videoHistory = request('POST', '/api/history/register.php', [
        'csrf' => true,
        'json' => ['musicId' => $videoTrackId, 'seconds' => 30],
    ]);
    check($videoHistory['status'] === 201, 'El video de YouTube se registra en el historial (201).');

    // -----------------------------------------------------------------
    echo "\n-- Cierre de sesión --\n";
    $logout = request('POST', '/api/auth/logout.php', ['csrf' => true]);
    check($logout['status'] === 200, 'Cerrar sesión responde 200.');
    $meAfter = request('GET', '/api/auth/me.php');
    check(($meAfter['json']['data']['authenticated'] ?? null) === false, 'Tras cerrar sesión vuelve el modo invitado.');
    check(strlen((string) ($logout['json']['data']['csrfToken'] ?? '')) === 64, 'El cierre de sesión entrega un token CSRF nuevo.');

    echo "\n-- Inicio de sesión con credenciales válidas --\n";
    $login = request('POST', '/api/auth/login.php', [
        'csrf' => true,
        'json' => ['login' => $username, 'password' => $password],
    ]);
    check($login['status'] === 200, 'Iniciar sesión responde 200.');
    check(($login['json']['data']['authenticated'] ?? null) === true, 'El inicio de sesión autentica al usuario.');
    check(($login['json']['data']['user']['username'] ?? '') === $username, 'El inicio de sesión devuelve el usuario.');

    $meLogged = request('GET', '/api/auth/me.php');
    check(($meLogged['json']['data']['authenticated'] ?? null) === true, 'La sesión iniciada persiste.');
    $reloginList = request('GET', '/api/library/list.php');
    check(count($reloginList['json']['data']['tracks'] ?? []) >= 2, 'La biblioteca remota (audio y video) sigue disponible tras volver a entrar.');

    $badPassword = request('POST', '/api/auth/login.php', [
        'csrf' => true,
        'json' => ['login' => $username, 'password' => 'Clave-Incorrecta-2'],
    ]);
    check($badPassword['status'] === 401, 'Una contraseña incorrecta responde 401.');

    $logout2 = request('POST', '/api/auth/logout.php', ['csrf' => true]);
    check($logout2['status'] === 200, 'Se puede cerrar sesión de nuevo.');

    $unauthList = request('GET', '/api/library/list.php');
    check($unauthList['status'] === 401, 'La biblioteca remota exige sesión (401).');

    // -----------------------------------------------------------------
    echo "\n-- Límite de intentos de autenticación --\n";
    $attemptLogin = 'nadie_' . $suffix . '@example.test';
    $statuses = [];

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $failedLogin = request('POST', '/api/auth/login.php', [
            'csrf' => true,
            'json' => ['login' => $attemptLogin, 'password' => 'Clave-Incorrecta-1'],
        ]);
        $statuses[] = $failedLogin['status'];
    }

    check($statuses === [401, 401, 401, 401, 401], 'Los primeros 5 intentos fallidos responden 401 (obtenido: ' . implode(',', $statuses) . ').');

    $limited = request('POST', '/api/auth/login.php', [
        'csrf' => true,
        'json' => ['login' => $attemptLogin, 'password' => 'Clave-Incorrecta-1'],
    ]);
    check($limited['status'] === 429, 'El sexto intento se bloquea con 429 (obtenido: ' . $limited['status'] . ').');

    // -----------------------------------------------------------------
    echo "\n-- Parser MP4 --\n";
    $tmp = tempnam(sys_get_temp_dir(), 'sakai_mp4_');
    file_put_contents($tmp, makeMp4WithoutAudio());
    check(Mp4Parser::hasAudioTrack($tmp) === false, 'Mp4Parser detecta que no hay pista de audio.');
    unlink($tmp);
} catch (Throwable $exception) {
    $failed++;
    $failures[] = $exception->getMessage();
    echo "  [FALLO] Excepción: {$exception->getMessage()}\n";
} finally {
    // Limpieza de cuentas de prueba (cascada).
    $cleanup = $pdo->prepare("DELETE FROM usuarios WHERE username LIKE 'http\\_%' OR username LIKE 'http2\\_%'");
    $cleanup->execute();
    $rules = $pdo->prepare("DELETE FROM cache_api WHERE proveedor = 'auth_rate'");
    $rules->execute();
}

echo "\n----------------------------------------\n";
echo "Pruebas correctas: {$passed}\n";
echo "Pruebas fallidas: {$failed}\n";

if ($failed > 0) {
    echo "Fallos:\n";
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}

echo "RESULTADO: OK\n";
exit(0);
