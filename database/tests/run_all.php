<?php
declare(strict_types=1);

/**
 * Ejecutor de todas las pruebas de la base de datos.
 * Uso: php database/tests/run_all.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/php/bootstrap.php';
require_once __DIR__ . '/TestRunner.php';

$runner = new TestRunner();
$files = glob(__DIR__ . '/[0-9][0-9]_*_test.php') ?: [];
sort($files);

if ($files === []) {
    fwrite(STDERR, "No se encontraron archivos de prueba.\n");
    exit(1);
}

foreach ($files as $file) {
    $test = require $file;

    if (!is_callable($test)) {
        $runner->fail('El archivo de prueba no devolvió una función: ' . basename($file));
        continue;
    }

    try {
        $test($runner);
    } catch (Throwable $exception) {
        $runner->fail('Excepción no controlada en ' . basename($file), $exception->getMessage());
    }
}

exit($runner->summary());
