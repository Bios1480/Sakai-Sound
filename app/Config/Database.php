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

        if ($port === null || !ctype_digit($port)) {
            throw new RuntimeException('DB_PORT debe ser un número de puerto válido.');
        }

        $config = [
            'host' => Env::get('DB_HOST', '127.0.0.1') ?? '127.0.0.1',
            'port' => (int) $port,
            'name' => Env::get('DB_NAME', 'sakai_sound') ?? 'sakai_sound',
            'user' => Env::get('DB_USER', '') ?? '',
            'password' => Env::get('DB_PASSWORD', '') ?? '',
        ];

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
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4;connect_timeout=%d',
            $config['host'],
            $config['port'],
            $config['name'],
            self::connectTimeout()
        );

        self::$connection = self::createPdo(
            $dsn,
            (string) $config['user'],
            (string) $config['password'],
            (string) $config['name']
        );

        return self::$connection;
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
            'mysql:host=%s;port=%d;charset=utf8mb4;connect_timeout=%d',
            $config['host'],
            $config['port'],
            self::connectTimeout()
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

        try {
            $pdo = new PDO($dsn, $user, $password, $options);
            $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("SET time_zone = '+00:00'");
            self::applyTidbRowLimit($pdo);

            return $pdo;
        } catch (PDOException $exception) {
            // El mensaje de PDO no contiene la contraseña, pero no se propaga al navegador.
            throw new RuntimeException(
                sprintf('No se pudo conectar a MySQL en %s: %s', $context, $exception->getMessage()),
                0,
                $exception
            );
        }
    }

    /**
     * TiDB Cloud exige TLS en el endpoint público. Si DB_SSL_CA no se declara,
     * se usa el bundle del sistema para los hosts de TiDB Cloud.
     */
    private static function sslCaBundle(): ?string
    {
        $configured = trim((string) Env::get('DB_SSL_CA', ''));

        if ($configured !== '') {
            return $configured;
        }

        $mode = strtolower(trim((string) Env::get('DB_SSL_MODE', '')));
        $host = strtolower((string) self::config()['host']);
        $isTidb = str_ends_with($host, '.tidbcloud.com');

        if (!$isTidb && !in_array($mode, ['require', 'required', 'verify', 'verify_identity'], true)) {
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
        $value = Env::get('DB_TXN_ENTRY_SIZE_LIMIT', '0');

        if ($value === null || !ctype_digit($value)) {
            return;
        }

        $limit = (int) $value;

        if ($limit < 1) {
            return;
        }

        $limit = min(125829120, max(67108864, $limit));

        try {
            $pdo->exec('SET SESSION tidb_txn_entry_size_limit = ' . $limit);
        } catch (PDOException $exception) {
            // MySQL/MariaDB no conocen la variable: se ignora en silencio.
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
