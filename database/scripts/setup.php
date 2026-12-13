<?php
declare(strict_types=1);

/**
 * Script CLI para crear la base de datos sakai_sound y todas sus tablas.
 * Uso: php database/scripts/setup.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/php/bootstrap.php';
require_once dirname(__DIR__) . '/php/Setup.php';

try {
    $schemaPath = dirname(__DIR__) . '/schema.sql';
    $result = Setup::run($schemaPath);

    echo "OK: esquema aplicado en la base de datos '{$result['database']}'.\n";
    echo "Sentencias ejecutadas: {$result['statements']}.\n";
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, "ERROR: {$exception->getMessage()}\n");
    exit(1);
}
