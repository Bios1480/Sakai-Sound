<?php
declare(strict_types=1);

/**
 * Punto de arranque común de la capa de base de datos.
 * El .env vive fuera de public/ y no es accesible desde el navegador.
 */
require_once __DIR__ . '/Env.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ArchivoRepository.php';

$rootDir = dirname(__DIR__, 2);

Env::load($rootDir);

unset($rootDir);
