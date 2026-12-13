<?php
declare(strict_types=1);

define('SAKAI_SKIP_SESSION', true);

require_once __DIR__ . '/_init.php';

use Sakai\Config\Database;
use Sakai\Http\Api;
use Sakai\Http\ApiException;

Api::handle('GET', static function (): void {
    $pdo = Database::connection();
    $pdo->query('SELECT 1')->fetchColumn();

    $sslRow = $pdo->query("SHOW STATUS LIKE 'Ssl_cipher'")->fetch();
    $sslActive = is_array($sslRow) && trim((string) ($sslRow['Value'] ?? '')) !== '';

    $schemaStmt = $pdo->query(
        "SELECT 1 FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios'
         LIMIT 1"
    );

    if ($schemaStmt->fetchColumn() === false) {
        throw new ApiException(
            'La base de datos está conectada, pero falta importar database/schema.sql.',
            503,
            ['code' => 'database_schema_missing']
        );
    }

    Api::success([
        'status' => 'ok',
        'database' => 'ok',
        'ssl' => $sslActive,
    ]);
});
