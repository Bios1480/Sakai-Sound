<?php
declare(strict_types=1);

/**
 * Carga mínima de variables de entorno desde .env o desde el servidor.
 *
 * El archivo .env es opcional (en producción puede no existir). Las variables
 * reales del servidor tienen prioridad y DATABASE_URL se traduce a las
 * variables DB_* decodificando las credenciales. No usa dependencias externas
 * ni imprime valores sensibles.
 */
final class Env
{
    /** @var list<string> */
    private const DATABASE_KEYS = [
        'DB_HOST',
        'DB_PORT',
        'DB_NAME',
        'DB_USER',
        'DB_PASSWORD',
        'DB_SSL_CA',
        'DB_SSL_MODE',
    ];

    /** @var array<string, list<string>> */
    private const KEY_ALIASES = [
        'DB_HOST' => ['TIDB_HOST', 'MYSQL_HOST', 'MYSQLHOST'],
        'DB_PORT' => ['TIDB_PORT', 'MYSQL_PORT', 'MYSQLPORT'],
        'DB_NAME' => ['TIDB_DATABASE', 'TIDB_DB', 'MYSQL_DATABASE', 'MYSQLDATABASE'],
        'DB_USER' => ['TIDB_USER', 'TIDB_USERNAME', 'MYSQL_USER', 'MYSQLUSER'],
        'DB_PASSWORD' => ['TIDB_PASSWORD', 'MYSQL_PASSWORD', 'MYSQLPASSWORD'],
        'DB_SSL_CA' => ['TIDB_SSL_CA', 'MYSQL_SSL_CA'],
        'DB_SSL_MODE' => ['TIDB_SSL_MODE', 'MYSQL_SSL_MODE'],
    ];

    /** @var array<string, string> */
    private static array $values = [];

    private static bool $loaded = false;

    /** @var array<string, array<string, string>> */
    private static array $databaseUrlCache = [];

    public static function load(string $rootDir): void
    {
        if (self::$loaded) {
            return;
        }

        self::$loaded = true;

        $file = rtrim($rootDir, "\\/") . DIRECTORY_SEPARATOR . '.env';

        if (!is_file($file) || !is_readable($file)) {
            return;
        }

        $lines = @file($file, FILE_IGNORE_NEW_LINES);

        if ($lines === false) {
            return;
        }

        foreach ($lines as $index => $line) {
            $line = trim($line);

            // Eliminar BOM UTF-8 al inicio del archivo.
            if ($index === 0) {
                $line = preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? $line;
            }

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }

            $separator = strpos($line, '=');

            if ($separator === false) {
                continue;
            }

            $key = trim(substr($line, 0, $separator));

            if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                continue;
            }

            $value = trim(substr($line, $separator + 1));

            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = $value[strlen($value) - 1];

                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }

            // Las variables del servidor se consultan en get() y tienen prioridad.
            self::$values[$key] = $value;
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $systemValue = self::externalValue($key);

        if ($systemValue !== null) {
            return $systemValue;
        }

        $systemAlias = self::aliasValue($key, true);

        if ($systemAlias !== null) {
            return $systemAlias;
        }

        if (self::isDatabaseKey($key)) {
            $fromUrl = self::databaseUrlValue(
                $key,
                self::externalValue('DATABASE_URL')
            );

            if ($fromUrl !== null) {
                return $fromUrl;
            }
        }

        if (array_key_exists($key, self::$values)) {
            return self::$values[$key];
        }

        $localAlias = self::aliasValue($key, false);

        if ($localAlias !== null) {
            return $localAlias;
        }

        if (self::isDatabaseKey($key)) {
            $fromUrl = self::databaseUrlValue(
                $key,
                self::$values['DATABASE_URL'] ?? null
            );

            if ($fromUrl !== null) {
                return $fromUrl;
            }
        }

        return $default;
    }

    private static function aliasValue(string $key, bool $fromServer): ?string
    {
        foreach (self::KEY_ALIASES[$key] ?? [] as $alias) {
            $value = $fromServer
                ? self::externalValue($alias)
                : (self::$values[$alias] ?? null);

            if ($value !== null && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    public static function required(string $key): string
    {
        $value = self::get($key);

        if ($value === null || $value === '') {
            throw new RuntimeException("Falta la variable de entorno obligatoria {$key}.");
        }

        return $value;
    }

    private static function isDatabaseKey(string $key): bool
    {
        return in_array($key, self::DATABASE_KEYS, true);
    }

    private static function databaseUrlValue(string $key, ?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }

        $values = self::parseDatabaseUrl($url);

        return $values[$key] ?? null;
    }

    /** @return array<string, string> */
    private static function parseDatabaseUrl(string $url): array
    {
        $url = trim($url);

        if ($url === '') {
            return [];
        }

        if (array_key_exists($url, self::$databaseUrlCache)) {
            return self::$databaseUrlCache[$url];
        }

        $values = self::parseDatabaseUrlWithParseUrl($url);

        if ($values === []) {
            $values = self::parseDatabaseUrlManually($url);
        }

        self::$databaseUrlCache[$url] = $values;

        return $values;
    }

    /** @return array<string, string> */
    private static function parseDatabaseUrlWithParseUrl(string $url): array
    {
        $parts = parse_url($url);

        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return [];
        }

        $scheme = strtolower((string) $parts['scheme']);

        if (!in_array($scheme, ['mysql', 'mariadb', 'mysql2'], true)) {
            return [];
        }

        $host = rawurldecode((string) $parts['host']);

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        $values = ['DB_HOST' => $host];

        if (isset($parts['port']) && (int) $parts['port'] > 0) {
            $values['DB_PORT'] = (string) (int) $parts['port'];
        }

        if (isset($parts['user']) && (string) $parts['user'] !== '') {
            $values['DB_USER'] = rawurldecode((string) $parts['user']);
        }

        if (array_key_exists('pass', $parts)) {
            $values['DB_PASSWORD'] = rawurldecode((string) $parts['pass']);
        }

        if (isset($parts['path'])) {
            $name = rawurldecode(ltrim((string) $parts['path'], '/'));

            if ($name !== '') {
                $values['DB_NAME'] = $name;
            }
        }

        if (isset($parts['query'])) {
            $values += self::parseDatabaseQuery((string) $parts['query']);
        }

        return $values;
    }

    /** @return array<string, string> */
    private static function parseDatabaseUrlManually(string $url): array
    {
        if (!preg_match('~^(mysql2?|mariadb)://~i', $url, $matches)) {
            return [];
        }

        $rest = substr($url, strlen($matches[0]));
        $fragmentSplit = explode('#', $rest, 2)[0];
        $querySplit = explode('?', $fragmentSplit, 2);
        $rest = $querySplit[0];
        $query = $querySplit[1] ?? '';

        $authority = $rest;
        $path = '';

        $slash = strpos($rest, '/');

        if ($slash !== false) {
            $authority = substr($rest, 0, $slash);
            $path = substr($rest, $slash + 1);
        }

        $user = '';
        $password = null;

        $at = strrpos($authority, '@');

        if ($at !== false) {
            $userInfo = substr($authority, 0, $at);
            $authority = substr($authority, $at + 1);

            $colon = strpos($userInfo, ':');

            if ($colon === false) {
                $user = rawurldecode($userInfo);
            } else {
                $user = rawurldecode(substr($userInfo, 0, $colon));
                $password = rawurldecode(substr($userInfo, $colon + 1));
            }
        }

        $host = $authority;
        $port = null;

        if (preg_match('/^\[([^\]]+)\](?::(\d+))?$/', $authority, $matches)) {
            $host = $matches[1];
            $port = $matches[2] ?? null;
        } else {
            $colon = strrpos($authority, ':');

            if ($colon !== false) {
                $possiblePort = substr($authority, $colon + 1);

                if ($possiblePort !== '' && ctype_digit($possiblePort)) {
                    $host = substr($authority, 0, $colon);
                    $port = $possiblePort;
                }
            }
        }

        $host = rawurldecode($host);

        if ($host === '') {
            return [];
        }

        $values = ['DB_HOST' => $host];

        if ($port !== null && (int) $port > 0) {
            $values['DB_PORT'] = (string) (int) $port;
        }

        if ($user !== '') {
            $values['DB_USER'] = $user;
        }

        if ($password !== null) {
            $values['DB_PASSWORD'] = $password;
        }

        $name = rawurldecode(trim($path, '/'));

        if ($name !== '') {
            $values['DB_NAME'] = $name;
        }

        if ($query !== '') {
            $values += self::parseDatabaseQuery($query);
        }

        return $values;
    }

    /** @return array<string, string> */
    private static function parseDatabaseQuery(string $query): array
    {
        parse_str($query, $params);

        if (!is_array($params)) {
            return [];
        }

        $values = [];
        $sslMode = $params['ssl-mode'] ?? $params['sslmode'] ?? null;

        if (is_string($sslMode) && trim($sslMode) !== '') {
            $values['DB_SSL_MODE'] = strtolower(trim($sslMode));
        } elseif (isset($params['sslaccept']) && is_string($params['sslaccept'])) {
            $accept = strtolower(trim($params['sslaccept']));

            if ($accept === 'strict') {
                $values['DB_SSL_MODE'] = 'verify_identity';
            } elseif ($accept !== '') {
                $values['DB_SSL_MODE'] = $accept;
            }
        }

        $sslCa = $params['ssl_ca'] ?? $params['sslca'] ?? $params['sslrootcert'] ?? null;

        if (is_string($sslCa) && trim($sslCa) !== '') {
            $values['DB_SSL_CA'] = trim($sslCa);
        }

        return $values;
    }

    private static function externalValue(string $key): ?string
    {
        $value = getenv($key);

        if ($value !== false && trim((string) $value) !== '') {
            return trim((string) $value);
        }

        if (isset($_ENV[$key]) && is_scalar($_ENV[$key])) {
            $value = trim((string) $_ENV[$key]);

            if ($value !== '') {
                return $value;
            }
        }

        if (isset($_SERVER[$key]) && is_scalar($_SERVER[$key])) {
            $value = trim((string) $_SERVER[$key]);

            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }
}
