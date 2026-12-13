<?php
declare(strict_types=1);

namespace Sakai\Config;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Conexión PDO única y centralizada.
 */
final class Database
{
    private const DEFAULT_CONNECT_TIMEOUT_SECONDS = 10;

    private const DEFAULT_NET_READ_TIMEOUT_SECONDS = 60;

    private const MAX_CONNECT_ATTEMPTS = 3;

    private static ?PDO $connection = null;

    private static ?PDO $serverConnection = null;

    /** @var array<string, string|int>|null */
    private static ?array $config = null;

    /** @return array<string, string|int> */
    public static function config(): array
    {
        if (self::$config !== null) {
            return self::$config;
        }

        $port = Env::get('DB_PORT', '3306');

        if ($port === null || !ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            throw new RuntimeException('DB_PORT debe ser un número de puerto válido.');
        }

        $config = [
            'host' => trim((string) Env::get('DB_HOST', '127.0.0.1')),
            'port' => (int) $port,
            'name' => trim((string) Env::get('DB_NAME', 'sakai_sound')),
            'user' => trim((string) Env::get('DB_USER', '')),
            'password' => (string) (Env::get('DB_PASSWORD', '') ?? ''),
        ];

        if ($config['host'] === '') {
            throw new RuntimeException('Falta DB_HOST en la configuración.');
        }

        if ($config['user'] === '') {
            throw new RuntimeException('Falta DB_USER en la configuración.');
        }

        self::$config = $config;

        return self::$config;
    }

    public static function connection(): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $config = self::config();
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $config['host'],
            $config['port'],
            $config['name']
        );

        self::$connection = self::createPdo(
            $dsn,
            (string) $config['user'],
            (string) $config['password'],
            (string) $config['name']
        );

        return self::$connection;
    }

    public static function reconnect(): PDO
    {
        self::$connection = null;

        return self::connection();
    }

    /**
     * Conexión sin base de datos seleccionada, usada solo por scripts CLI
     * que aplican el esquema sobre una instalación limpia.
     */
    public static function serverConnection(): PDO
    {
        if (self::$serverConnection instanceof PDO) {
            return self::$serverConnection;
        }

        $config = self::config();
        $dsn = sprintf(
            'mysql:host=%s;port=%d;charset=utf8mb4',
            $config['host'],
            $config['port']
        );

        self::$serverConnection = self::createPdo(
            $dsn,
            (string) $config['user'],
            (string) $config['password'],
            '(servidor)'
        );

        return self::$serverConnection;
    }

    public static function databaseName(): string
    {
        return (string) self::config()['name'];
    }

    public static function reset(): void
    {
        self::$connection = null;
        self::$serverConnection = null;
        self::$config = null;
    }

    private static function createPdo(string $dsn, string $user, string $password, string $context): PDO
    {
        if (ini_get('mysqlnd.net_read_timeout') !== false) {
            ini_set('mysqlnd.net_read_timeout', (string) self::netReadTimeout());
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_TIMEOUT => self::connectTimeout(),
        ];

        $sslCa = self::sslCaBundle();

        if ($sslCa !== null) {
            $options[PDO::MYSQL_ATTR_SSL_CA] = $sslCa;

            if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = self::sslVerify();
            }
        }

        $lastException = null;

        for ($attempt = 1; $attempt <= self::MAX_CONNECT_ATTEMPTS; $attempt++) {
            try {
                $pdo = new PDO($dsn, $user, $password, $options);
                $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
                $pdo->exec("SET time_zone = '+00:00'");
                self::applyTidbRowLimit($pdo);

                return $pdo;
            } catch (PDOException $exception) {
                $lastException = $exception;

                if ($attempt < self::MAX_CONNECT_ATTEMPTS && self::isTransientConnectionError($exception)) {
                    // TiDB Cloud Starter puede tardar unos segundos en despertar tras inactividad.
                    usleep($attempt * 250000);
                    continue;
                }

                break;
            }
        }

        // El mensaje de PDO no contiene la contraseña, pero no se propaga al navegador.
        throw new RuntimeException(
            sprintf(
                'No se pudo conectar a MySQL en %s: %s',
                $context,
                $lastException instanceof PDOException ? $lastException->getMessage() : 'error desconocido'
            ),
            0,
            $lastException
        );
    }

    private static function isTransientConnectionError(PDOException $exception): bool
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        if (in_array($driverCode, [2002, 2003, 2006, 2013, 1105, 9005], true)) {
            return true;
        }

        $sqlState = strtoupper((string) ($exception->errorInfo[0] ?? $exception->getCode()));

        if ($sqlState === '08S01') {
            return true;
        }

        $message = strtolower($exception->getMessage());

        foreach (['timed out', 'gone away', 'lost connection', 'connection reset', 'broken pipe', 'try again'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * TiDB Cloud exige TLS en el endpoint público. Si DB_SSL_CA no se declara,
     * se usa el bundle del sistema para los hosts de TiDB Cloud.
     */
    private static function sslCaBundle(): ?string
    {
        $configured = trim((string) Env::get('DB_SSL_CA', ''));

        if ($configured !== '') {
            if (str_contains($configured, 'BEGIN CERTIFICATE')) {
                $pemPath = self::writeTempCaPem($configured);

                if ($pemPath !== null) {
                    return $pemPath;
                }
            } elseif (is_file($configured) && is_readable($configured)) {
                return $configured;
            } else {
                error_log('[Sakai-Sound DB] DB_SSL_CA no apunta a un archivo legible; se usará el bundle del sistema.');
            }
        }

        $mode = strtolower(trim((string) Env::get('DB_SSL_MODE', '')));
        $host = strtolower((string) self::config()['host']);
        $isTidb = str_ends_with($host, '.tidbcloud.com');

        if (!$isTidb && !in_array($mode, ['require', 'required', 'verify', 'verify_identity', 'strict'], true)) {
            return null;
        }

        foreach ([
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/cert.pem',
        ] as $path) {
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

    private static function writeTempCaPem(string $pem): ?string
    {
        $normalized = str_replace(["\\r\\n", "\\n", "\r\n"], "\n", trim($pem)) . "\n";
        $path = rtrim(sys_get_temp_dir(), "\\/") . DIRECTORY_SEPARATOR . 'sakai-tidb-ca.pem';

        if (is_file($path) && is_readable($path) && @file_get_contents($path) === $normalized) {
            return $path;
        }

        if (@file_put_contents($path, $normalized, LOCK_EX) === false) {
            return null;
        }

        return $path;
    }

    private static function sslVerify(): bool
    {
        $value = strtolower(trim((string) Env::get('DB_SSL_VERIFY', '1')));

        return !in_array($value, ['0', 'false', 'off', 'no'], true);
    }

    /**
     * TiDB limita cada fila a 6 MiB por defecto. Las canciones se guardan como
     * LONGBLOB en una sola fila, así que en TiDB se eleva el límite de la sesión
     * (máximo 120 MiB) mediante DB_TXN_ENTRY_SIZE_LIMIT. En MySQL/MariaDB la
     * variable no existe y el valor 0 desactiva este ajuste.
     */
    private static function applyTidbRowLimit(PDO $pdo): void
    {
        $raw = Env::get('DB_TXN_ENTRY_SIZE_LIMIT');

        if ($raw === null) {
            $host = strtolower((string) self::config()['host']);
            $raw = str_ends_with($host, '.tidbcloud.com') ? '125829120' : '0';
        }

        if (!ctype_digit($raw)) {
            return;
        }

        $limit = (int) $raw;

        if ($limit < 1) {
            return;
        }

        $limit = min(125829120, max(67108864, $limit));

        try {
            $pdo->exec('SET SESSION tidb_txn_entry_size_limit = ' . $limit);
        } catch (PDOException $exception) {
            // MySQL/MariaDB o ciertos planes serverless restringen la variable: se ignora.
            error_log('[Sakai-Sound DB] No se pudo ajustar tidb_txn_entry_size_limit: ' . $exception->getMessage());
        }
    }

    private static function connectTimeout(): int
    {
        return self::envInt(
            'DB_CONNECT_TIMEOUT',
            self::DEFAULT_CONNECT_TIMEOUT_SECONDS,
            1,
            60
        );
    }

    private static function netReadTimeout(): int
    {
        return self::envInt(
            'DB_NET_READ_TIMEOUT',
            self::DEFAULT_NET_READ_TIMEOUT_SECONDS,
            5,
            600
        );
    }

    private static function envInt(string $key, int $default, int $min, int $max): int
    {
        $value = Env::get($key);

        if ($value === null || !ctype_digit($value)) {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }
}
