<?php
declare(strict_types=1);

/** Prueba aislada: no requiere una conexión MySQL. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

use Sakai\Helpers\DatabaseError;

$tests = [
    'checksum unique index is classified as duplicate' => static function (): bool {
        $exception = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry for key 'uq_archivos_usuario_checksum'");
        $exception->errorInfo = ['23000', 1062, 'Duplicate entry'];
        return DatabaseError::isDuplicateIndex($exception, 'uq_archivos_usuario_checksum');
    },
    'different unique index is not classified as checksum duplicate' => static function (): bool {
        $exception = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry for key 'uq_archivos_nombre_interno'");
        $exception->errorInfo = ['23000', 1062, 'Duplicate entry'];
        return !DatabaseError::isDuplicateIndex($exception, 'uq_archivos_usuario_checksum');
    },
    'foreign key violation is not classified as duplicate' => static function (): bool {
        $exception = new PDOException('SQLSTATE[23000]: Integrity constraint violation: 1452 Cannot add or update a child row');
        $exception->errorInfo = ['23000', 1452, 'Cannot add or update a child row'];
        return !DatabaseError::isDuplicateIndex($exception, 'uq_archivos_usuario_checksum');
    },
];

$failed = 0;
foreach ($tests as $name => $test) {
    $ok = $test();
    echo ($ok ? '[OK] ' : '[FAIL] ') . $name . PHP_EOL;
    if (!$ok) $failed++;
}

echo count($tests) . ' tests, ' . $failed . ' failures.' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
