<?php
declare(strict_types=1);

/**
 * Arranque privado de Sakai-Sound.
 *
 * Este archivo vive fuera de public/. Carga el autoloader, el .env y la
 * sesión segura. Ningún archivo de app/ debe servirse por HTTP.
 */

define('SAKAI_ROOT', dirname(__DIR__));

date_default_timezone_set('UTC');

spl_autoload_register(static function (string $class): void {
    $prefix = 'Sakai\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';

    if (is_file($path)) {
        require_once $path;
    }
});

Sakai\Config\Env::load(SAKAI_ROOT);

if (PHP_SAPI !== 'cli' && !defined('SAKAI_SKIP_SESSION')) {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.gc_maxlifetime', '86400');

    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_name('SAKAISOUNDSESSID');

    $defaultDriver = Sakai\Config\Env::get('VERCEL') !== null ? 'database' : 'files';
    $sessionDriver = strtolower(trim((string) Sakai\Config\Env::get('SESSION_DRIVER', $defaultDriver)));

    if ($sessionDriver === 'database') {
        // La cookie dura 30 días; la sesión en la base de datos debe durar lo
        // mismo para no cerrar la sesión del usuario antes de tiempo.
        $handler = new Sakai\Config\SessionStore(null, 60 * 60 * 24 * 30);
        session_set_save_handler($handler, true);
    }

    session_set_cookie_params([
        // Sesión persistente (30 días) con cookie HttpOnly y SameSite.
        'lifetime' => 60 * 60 * 24 * 30,
        'path' => '/',
        'domain' => '',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }

    unset($https, $defaultDriver, $sessionDriver);
} elseif (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}
