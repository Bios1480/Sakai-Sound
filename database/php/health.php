<?php
declare(strict_types=1);

/**
 * Diagnóstico local de la base de datos de Sakai-Sound.
 * No devuelve credenciales ni rutas sensibles.
 */
require_once __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    $pdo = Database::connection();
    $database = Database::databaseName();

    $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    $maxPacket = (int) $pdo->query('SELECT @@max_allowed_packet')->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = :db AND TABLE_TYPE = 'BASE TABLE'"
    );
    $stmt->execute([':db' => $database]);
    $tableCount = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = :db"
    );
    $stmt->execute([':db' => $database]);
    $viewCount = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT DATA_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = :db AND TABLE_NAME = 'archivos_musica' AND COLUMN_NAME = 'contenido'"
    );
    $stmt->execute([':db' => $database]);
    $blobType = $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT DATA_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = :db AND TABLE_NAME = 'configuraciones_usuario'
           AND COLUMN_NAME = 'configuraciones'"
    );
    $stmt->execute([':db' => $database]);
    $jsonType = $stmt->fetchColumn();

    echo json_encode([
        'ok' => true,
        'database' => $database,
        'engine' => str_contains($version, 'MariaDB') ? 'MariaDB' : 'MySQL',
        'server_version' => $version,
        'php_version' => PHP_VERSION,
        'tables' => $tableCount,
        'views' => $viewCount,
        'blob_column' => $blobType,
        'json_column' => $jsonType,
        'max_allowed_packet' => $maxPacket,
        'charset' => 'utf8mb4',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $exception) {
    http_response_code(500);

    echo json_encode([
        'ok' => false,
        'error' => 'No se pudo verificar la base de datos.',
        'detail' => $exception->getMessage(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
}
