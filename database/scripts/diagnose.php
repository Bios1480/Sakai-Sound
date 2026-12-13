<?php
declare(strict_types=1);

/**
 * Diagnóstico de la conexión y del esquema que utiliza la API de producción.
 * Uso: php database/scripts/diagnose.php
 * No modifica datos ni imprime contraseñas.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

use Sakai\Config\Database;
use Sakai\Repositories\FavoriteRepository;
use Sakai\Repositories\HistoryRepository;
use Sakai\Repositories\LibraryRepository;
use Sakai\Repositories\PlaylistRepository;
use Sakai\Repositories\SettingsRepository;

$report = [
    'ok' => false,
    'connection' => null,
    'runtime' => [
        'php_version' => PHP_VERSION,
        'pdo_mysql_available' => extension_loaded('pdo_mysql'),
        'mbstring_available' => extension_loaded('mbstring'),
    ],
    'schema' => [],
    'queries' => [],
    'errors' => [],
    'warnings' => [],
];

try {
    $config = Database::config();
    $pdo = Database::connection();
    $server = $pdo->query(
        'SELECT DATABASE() AS database_name, @@port AS server_port, VERSION() AS server_version,
                USER() AS connection_user, CURRENT_USER() AS authenticated_user'
    )->fetch(PDO::FETCH_ASSOC);
    $sslStatus = $pdo->query("SHOW STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_ASSOC);
    $sslCipher = is_array($sslStatus) ? trim((string) ($sslStatus['Value'] ?? '')) : '';

    $report['connection'] = [
        'configured_host' => (string) $config['host'],
        'configured_port' => (int) $config['port'],
        'configured_database' => (string) $config['name'],
        'connected_database' => (string) ($server['database_name'] ?? ''),
        'server_port' => (int) ($server['server_port'] ?? 0),
        'server_version' => (string) ($server['server_version'] ?? ''),
        'connection_user' => (string) ($server['connection_user'] ?? ''),
        'authenticated_user' => (string) ($server['authenticated_user'] ?? ''),
        'ssl_active' => $sslCipher !== '',
        'ssl_cipher' => $sslCipher,
        'database_matches_config' => (string) ($server['database_name'] ?? '') === (string) $config['name'],
        'note_port' => 'El puerto configurado puede diferir del puerto interno del servidor si existe un proxy o socket gestionado por el hosting.',
    ];

    if (!$report['runtime']['mbstring_available']) {
        $report['warnings'][] = 'mbstring no está instalada; las validaciones UTF-8 usan el fallback interno.';
    }

    $expected = [
        'usuarios' => ['id', 'username', 'email', 'password_hash', 'avatar', 'account_status', 'created_at', 'updated_at', 'last_login'],
        'artistas' => ['id', 'nombre'],
        'albumes' => ['id', 'titulo', 'artista_id'],
        'musicas' => ['id', 'usuario_id', 'titulo', 'artista_id', 'album_id', 'duracion', 'genero', 'formato', 'mime_type', 'origen', 'archivo_id', 'youtube_video_id', 'created_at', 'updated_at'],
        'archivos_musica' => ['id', 'usuario_id', 'nombre_original', 'nombre_interno', 'mime_type', 'formato', 'tamano_bytes', 'contenido', 'checksum', 'created_at'],
        'favoritos' => ['id', 'usuario_id', 'musica_id', 'created_at'],
        'playlists' => ['id', 'usuario_id', 'nombre', 'descripcion', 'es_publica', 'created_at', 'updated_at'],
        'playlist_musicas' => ['id', 'playlist_id', 'musica_id', 'posicion', 'added_at'],
        'historial_reproduccion' => ['id', 'usuario_id', 'musica_id', 'reproduccion_iniciada', 'reproduccion_finalizada', 'segundos_reproducidos', 'created_at'],
        'configuraciones_usuario' => ['id', 'usuario_id', 'configuraciones'],
        'sesiones' => ['id', 'usuario_id', 'ip_address', 'user_agent', 'datos', 'last_activity'],
        'cache_api' => ['id', 'proveedor', 'clave_cache', 'respuesta', 'expira_at'],
    ];

    $columnQuery = $pdo->prepare(
        'SELECT COLUMN_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name'
    );

    foreach ($expected as $table => $columns) {
        $columnQuery->execute([':table_name' => $table]);
        $available = array_map('strval', array_column($columnQuery->fetchAll(PDO::FETCH_ASSOC), 'COLUMN_NAME'));
        $missing = array_values(array_diff($columns, $available));
        $report['schema'][$table] = [
            'exists' => $available !== [],
            'missing_columns' => $missing,
            'ok' => $available !== [] && $missing === [],
        ];
        if ($available === []) {
            $report['errors'][] = "Falta la tabla {$table}.";
        } elseif ($missing !== []) {
            $report['errors'][] = "La tabla {$table} no contiene: " . implode(', ', $missing) . '.';
        }
    }

    $viewQuery = $pdo->prepare(
        'SELECT TABLE_NAME FROM information_schema.VIEWS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :view_name LIMIT 1'
    );
    foreach (['vw_archivos_musica_meta', 'vw_musicas_biblioteca', 'vw_playlist_contenido', 'vw_historial_detalle'] as $view) {
        $viewQuery->execute([':view_name' => $view]);
        $exists = $viewQuery->fetchColumn() !== false;
        $report['schema']['view:' . $view] = ['exists' => $exists, 'ok' => $exists];
        if (!$exists) {
            $report['errors'][] = "Falta la vista {$view}.";
        }
    }

    $indexQuery = $pdo->prepare(
        'SELECT COLUMN_NAME, NON_UNIQUE, SEQ_IN_INDEX
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND INDEX_NAME = :index_name
         ORDER BY SEQ_IN_INDEX'
    );
    $requiredIndexes = [
        ['table' => 'archivos_musica', 'name' => 'uq_archivos_usuario_checksum', 'columns' => ['usuario_id', 'checksum']],
        ['table' => 'archivos_musica', 'name' => 'uq_archivos_nombre_interno', 'columns' => ['nombre_interno']],
    ];
    foreach ($requiredIndexes as $index) {
        $indexQuery->execute([':table_name' => $index['table'], ':index_name' => $index['name']]);
        $rows = $indexQuery->fetchAll(PDO::FETCH_ASSOC);
        $columns = array_map('strval', array_column($rows, 'COLUMN_NAME'));
        $unique = $rows !== [] && (int) $rows[0]['NON_UNIQUE'] === 0;
        $ok = $unique && $columns === $index['columns'];
        $report['schema']['index:' . $index['name']] = ['columns' => $columns, 'unique' => $unique, 'ok' => $ok];
        if (!$ok) {
            $report['errors'][] = "El índice {$index['name']} falta o no tiene las columnas esperadas.";
        }
    }

    // Ejecuta las consultas reales de lectura que intervienen al iniciar sesión.
    $queries = [
        'library.list' => static fn () => (new LibraryRepository($pdo))->listForUser(0),
        'playlists.list' => static fn () => (new PlaylistRepository($pdo))->listForUser(0),
        'favorites.list' => static fn () => (new FavoriteRepository($pdo))->musicIds(0),
        'history.list' => static fn () => (new HistoryRepository($pdo))->listForUser(0, 5),
        'settings.get' => static fn () => (new SettingsRepository($pdo))->get(0),
    ];

    foreach ($queries as $name => $run) {
        try {
            $result = $run();
            $report['queries'][$name] = ['ok' => true, 'rows' => is_array($result) ? count($result) : null];
        } catch (Throwable $exception) {
            $report['queries'][$name] = [
                'ok' => false,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ];
            $report['errors'][] = "Falló la consulta {$name}: " . $exception->getMessage();
        }
    }

    if (!$report['connection']['database_matches_config']) {
        $report['errors'][] = 'PHP se conectó a una base de datos distinta de DB_NAME.';
    }
    if ((int) $config['port'] !== (int) ($server['server_port'] ?? 0)) {
        $report['warnings'][] = 'DB_PORT y @@port no coinciden. Puede ser normal si el hosting usa proxy/socket, pero comprueba el puerto documentado por el proveedor.';
    }

    $report['ok'] = $report['errors'] === [];
} catch (Throwable $exception) {
    $report['errors'][] = $exception::class . ': ' . $exception->getMessage();
}

$encoded = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
echo ($encoded !== false ? $encoded : '{"ok":false,"errors":["No se pudo serializar el informe."]}') . PHP_EOL;
exit($report['ok'] ? 0 : 1);
