<?php
declare(strict_types=1);

/**
 * Estado de solo lectura de la base de datos.
 * Uso: php database/scripts/status.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/php/bootstrap.php';

try {
    $pdo = Database::connection();
    $db = Database::databaseName();
    $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    $engine = str_contains($version, 'MariaDB') ? 'MariaDB' : 'MySQL';

    echo "Base de datos: {$db}\n";
    echo "Motor: {$engine} {$version}\n";
    echo 'Charset: ' . $pdo->query('SELECT @@character_set_database')->fetchColumn() . "\n";
    echo 'Collation: ' . $pdo->query('SELECT @@collation_database')->fetchColumn() . "\n";
    echo 'max_allowed_packet: ' . $pdo->query('SELECT @@max_allowed_packet')->fetchColumn() . " bytes\n";
    echo 'PHP: ' . PHP_VERSION . "\n\n";

    $stmt = $pdo->prepare(
        "SELECT TABLE_NAME FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = :db AND TABLE_TYPE = 'BASE TABLE'
         ORDER BY TABLE_NAME"
    );
    $stmt->execute([':db' => $db]);
    $tables = array_column($stmt->fetchAll(), 'TABLE_NAME');

    echo 'Tablas base: ' . count($tables) . "\n";

    foreach ($tables as $table) {
        $safe = str_replace('`', '``', (string) $table);
        $count = (int) $pdo->query("SELECT COUNT(*) FROM `{$safe}`")->fetchColumn();
        echo '  - ' . str_pad((string) $table, 26, ' ') . $count . " registros\n";
    }

    $stmt = $pdo->prepare(
        "SELECT TABLE_NAME FROM information_schema.VIEWS WHERE TABLE_SCHEMA = :db ORDER BY TABLE_NAME"
    );
    $stmt->execute([':db' => $db]);
    $views = array_column($stmt->fetchAll(), 'TABLE_NAME');

    echo "\nVistas: " . count($views) . "\n";
    foreach ($views as $view) {
        echo "  - {$view}\n";
    }

    $stmt = $pdo->query('SELECT COUNT(*) AS archivos, COALESCE(SUM(tamano_bytes), 0) AS bytes FROM archivos_musica');
    $blob = $stmt->fetch();
    echo "\nArchivos binarios: " . (int) $blob['archivos'] . ' (' . (int) $blob['bytes'] . " bytes)\n";

    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, "ERROR: {$exception->getMessage()}\n");
    exit(1);
}
