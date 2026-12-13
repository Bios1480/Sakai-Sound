<?php
declare(strict_types=1);

/**
 * Arranque compartido de los endpoints HTTP.
 * Si se solicita directamente por el navegador, responde 404.
 */
if (PHP_SAPI === 'cli') {
    fwrite(STDERR, "Los endpoints solo se ejecutan por HTTP.\n");
    exit(1);
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
