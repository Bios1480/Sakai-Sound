<?php
declare(strict_types=1);

/**
 * Migración no destructiva de Sakai-Sound a un MySQL/TiDB remoto.
 *
 * Uso:
 *   php database/scripts/migrate_to_target.php            # simulación (no escribe)
 *   php database/scripts/migrate_to_target.php --apply    # aplica esquema y datos
 *
 * Origen (por defecto, MySQL local):
 *   SOURCE_DB_HOST=127.0.0.1
 *   SOURCE_DB_PORT=3306
 *   SOURCE_DB_NAME=sakai_sound
 *   SOURCE_DB_USER=...
 *   SOURCE_DB_PASSWORD=...
 *
 * Destino (TiDB Cloud):
 *   TARGET_DB_HOST=...
 *   TARGET_DB_PORT=4000
 *   TARGET_DB_NAME=sakai_sound
 *   TARGET_DB_USER=...
 *   TARGET_DB_PASSWORD=...
 *   TARGET_DB_SSL_CA=/etc/ssl/certs/ca-certificates.crt   # opcional
 *   TARGET_DB_SSL_VERIFY=1                               # opcional
 *
 * Nunca imprime contraseñas ni el contenido de los archivos. Solo escribe en
 * el destino si se pasa --apply y solo si las tablas están vacías. No borra ni
 * modifica la base de datos de origen.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/php/Setup.php';

$apply = in_array('--apply', $argv, true);
$rootDir = dirname(__DIR__, 2);
$schemaPath = dirname(__DIR__) . '/schema.sql';

const EPHEMERAL_TABLES = ['php_sesiones', 'upload_sessions', 'upload_chunks'];

const COPY_ORDER = [
    'usuarios',
    'artistas',
    'albumes',
    'archivos_musica',
    'musicas',
    'playlists',
    'playlist_musicas',
    'favoritos',
    'historial_reproduccion',
    'configuraciones_usuario',
    'sesiones',
    'notificaciones',
    'cache_api',
    'letras',
];

function envValue(string $key, string $default = ''): string
{
    $value = getenv($key);

    if ($value === false || trim((string) $value) === '') {
        return $default;
    }

    return trim((string) $value);
}

function envPort(string $key, int $default): int
{
    $value = envValue($key, (string) $default);

    if (!ctype_digit($value)) {
        throw new RuntimeException("{$key} debe ser un puerto numérico.");
    }

    return (int) $value;
}

function sslOptions(string $host, string $label): array
{
    $ca = envValue($label . '_DB_SSL_CA');
    $mode = strtolower(envValue($label . '_DB_SSL_MODE'));
    $verify = !in_array(strtolower(envValue($label . '_DB_SSL_VERIFY', '1')), ['0', 'false', 'off', 'no'], true);

    if ($ca === '' && (str_ends_with(strtolower($host), '.tidbcloud.com') || in_array($mode, ['require', 'required', 'verify', 'verify_identity'], true))) {
        foreach ([
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/cert.pem',
        ] as $path) {
            if (is_file($path) && is_readable($path)) {
                $ca = $path;
                break;
            }
        }
    }

    $options = [];

    if ($ca !== '') {
        if (!is_file($ca) || !is_readable($ca)) {
            throw new RuntimeException("{$label}_DB_SSL_CA no es un archivo legible.");
        }

        $options[PDO::MYSQL_ATTR_SSL_CA] = $ca;

        if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = $verify;
        }
    }

    return $options;
}

/**
 * @return array{0: PDO, 1: string} conexión y nombre de la base de datos
 */
function connect(string $label, bool $withDatabase): array
{
    $host = envValue($label . '_DB_HOST');
    $user = envValue($label . '_DB_USER');
    $password = getenv($label . '_DB_PASSWORD');
    $password = $password === false ? '' : (string) $password;
    $name = envValue($label . '_DB_NAME', $label === 'SOURCE' ? 'sakai_sound' : '');

    if ($host === '' || $user === '' || $name === '') {
        throw new RuntimeException("Faltan {$label}_DB_HOST, {$label}_DB_USER o {$label}_DB_NAME.");
    }

    $port = envPort($label . '_DB_PORT', $label === 'SOURCE' ? 3306 : 4000);
    $dsn = sprintf(
        'mysql:host=%s;port=%d;charset=utf8mb4%s',
        $host,
        $port,
        $withDatabase ? ';dbname=' . $name : ''
    );

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_STRINGIFY_FETCHES => false,
        PDO::ATTR_TIMEOUT => 20,
    ] + sslOptions($host, $label);

    $pdo = new PDO($dsn, $user, $password, $options);
    $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');

    return [$pdo, $name];
}

function quoteIdent(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

/** @return list<string> */
function listTables(PDO $pdo, string $database): array
{
    $stmt = $pdo->prepare(
        "SELECT TABLE_NAME FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = :db AND TABLE_TYPE = 'BASE TABLE'"
    );
    $stmt->execute([':db' => $database]);

    return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** @return array<string, string> columna => tipo de dato */
function listColumns(PDO $pdo, string $database, string $table): array
{
    $stmt = $pdo->prepare(
        'SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = :db AND TABLE_NAME = :table
         ORDER BY ORDINAL_POSITION'
    );
    $stmt->execute([':db' => $database, ':table' => $table]);

    $columns = [];

    foreach ($stmt->fetchAll() as $row) {
        $columns[(string) $row['COLUMN_NAME']] = strtolower((string) $row['DATA_TYPE']);
    }

    return $columns;
}

function countRows(PDO $pdo, string $table): int
{
    return (int) $pdo->query('SELECT COUNT(*) FROM ' . quoteIdent($table))->fetchColumn();
}

function isBinaryType(string $type): bool
{
    return in_array($type, ['tinyblob', 'blob', 'mediumblob', 'longblob', 'binary', 'varbinary'], true);
}

try {
    [$source, $sourceDb] = connect('SOURCE', true);
    [$target, $targetDb] = connect('TARGET', false);

    $sourceVersion = (string) $source->query('SELECT VERSION()')->fetchColumn();
    $sourceTables = listTables($source, $sourceDb);
    $ordered = array_values(array_intersect(COPY_ORDER, $sourceTables));
    $extra = array_values(array_diff($sourceTables, $ordered));

    foreach ($extra as $table) {
        if (!in_array($table, EPHEMERAL_TABLES, true)) {
            $ordered[] = $table;
        }
    }

    echo "Origen: {$sourceDb} (" . count($sourceTables) . " tablas, {$sourceVersion})\n";
    echo 'Destino: ' . envValue('TARGET_DB_HOST') . ':' . envPort('TARGET_DB_PORT', 4000) . " / {$targetDb}\n";
    echo $apply ? "Modo: APLICAR\n\n" : "Modo: SIMULACIÓN (usa --apply para escribir)\n\n";

    $totalBytes = 0;

    foreach ($ordered as $table) {
        $count = countRows($source, $table);
        echo sprintf("  %-28s %6d filas\n", $table, $count);

        if ($table === 'archivos_musica') {
            $totalBytes = (int) $source->query('SELECT COALESCE(SUM(tamano_bytes), 0) FROM archivos_musica')->fetchColumn();
        }
    }

    echo "\nAudio almacenado en origen: " . number_format($totalBytes / 1048576, 2) . " MB\n";

    if (!$apply) {
        echo "\nSimulación completada. No se escribió nada.\n";
        exit(0);
    }

    // Esquema: crea tablas/vistas nuevas sin borrar nada existente.
    $quotedDb = quoteIdent($targetDb);
    $target->exec("CREATE DATABASE IF NOT EXISTS {$quotedDb} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $target->exec("USE {$quotedDb}");
    $target->exec('SET time_zone = \'+00:00\'');
    $targetVersion = (string) $target->query('SELECT VERSION()')->fetchColumn();
    $isTidb = stripos($targetVersion, 'tidb') !== false;

    if ($isTidb) {
        // TiDB limita cada fila a 6 MiB por defecto; las canciones grandes se
        // guardan en un único LONGBLOB, así que se eleva el límite de sesión.
        $target->exec('SET SESSION tidb_txn_entry_size_limit = 125829120');
    }

    $sql = file_get_contents($schemaPath);

    if ($sql === false || trim($sql) === '') {
        throw new RuntimeException('No se pudo leer database/schema.sql.');
    }

    $statements = Setup::split($sql);
    $executed = 0;

    foreach ($statements as $statement) {
        $target->exec($statement);
        $executed++;
    }

    echo "\nEsquema aplicado: {$executed} sentencias.\n";

    // El destino debe estar vacío; si no, se aborta sin tocar nada.
    $nonEmpty = [];

    foreach ($ordered as $table) {
        if (countRows($target, $table) > 0) {
            $nonEmpty[] = $table;
        }
    }

    if ($nonEmpty !== []) {
        throw new RuntimeException(
            'El destino ya contiene datos en: ' . implode(', ', $nonEmpty)
            . '. Usa una base de datos nueva para no sobrescribir información.'
        );
    }

    $target->exec('SET FOREIGN_KEY_CHECKS = 0');
    $copied = 0;

    foreach ($ordered as $table) {
        $sourceColumns = listColumns($source, $sourceDb, $table);
        $targetColumns = listColumns($target, $targetDb, $table);
        $missing = array_diff(array_keys($sourceColumns), array_keys($targetColumns));

        if ($missing !== []) {
            throw new RuntimeException(
                "La tabla {$table} del origen tiene columnas que el esquema destino no define: "
                . implode(', ', $missing)
            );
        }

        $columnList = implode(', ', array_map('quoteIdent', array_keys($sourceColumns)));
        $placeholders = implode(', ', array_map(
            static fn (string $column): string => ':' . $column,
            array_keys($sourceColumns)
        ));

        $rows = $source->query('SELECT * FROM ' . quoteIdent($table))->fetchAll();
        $insert = $target->prepare(
            'INSERT INTO ' . quoteIdent($table) . " ({$columnList}) VALUES ({$placeholders})"
        );

        foreach ($rows as $row) {
            foreach ($sourceColumns as $column => $type) {
                $value = $row[$column] ?? null;

                if ($value === null) {
                    $insert->bindValue(':' . $column, null, PDO::PARAM_NULL);
                } elseif (isBinaryType($type)) {
                    $insert->bindValue(':' . $column, $value, PDO::PARAM_LOB);
                } elseif (is_int($value)) {
                    $insert->bindValue(':' . $column, $value, PDO::PARAM_INT);
                } else {
                    $insert->bindValue(':' . $column, (string) $value, PDO::PARAM_STR);
                }
            }

            $insert->execute();
            $copied++;
        }
    }

    $target->exec('SET FOREIGN_KEY_CHECKS = 1');

    // Verificación de conteos y del contenido binario.
    $errors = [];

    foreach ($ordered as $table) {
        $sourceCount = countRows($source, $table);
        $targetCount = countRows($target, $table);

        if ($sourceCount !== $targetCount) {
            $errors[] = "{$table}: origen {$sourceCount}, destino {$targetCount}";
        }
    }

    $sourceAudio = $source->query('SELECT id, checksum, tamano_bytes FROM archivos_musica ORDER BY id')->fetchAll();
    $targetAudio = $target->query('SELECT id, checksum, tamano_bytes FROM archivos_musica ORDER BY id')->fetchAll();

    if ($sourceAudio !== $targetAudio) {
        $errors[] = 'archivos_musica: los checksums o tamaños no coinciden';
    }

    if ($errors !== []) {
        throw new RuntimeException('Verificación fallida: ' . implode(' | ', $errors));
    }

    echo "Datos copiados y verificados: {$copied} filas.\n";
    echo "Migración completada sin modificar la base de datos de origen.\n";
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, 'ERROR: ' . $exception->getMessage() . "\n");

    if ($exception instanceof PDOException && is_array($exception->errorInfo)) {
        fwrite(STDERR, 'SQLSTATE: ' . ($exception->errorInfo[0] ?? '') . "\n");
    }

    exit(1);
}
