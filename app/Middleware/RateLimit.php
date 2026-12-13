<?php
declare(strict_types=1);

namespace Sakai\Middleware;

use Sakai\Config\Database;

/**
 * Limitación básica de intentos de autenticación usando cache_api.
 * No requiere tablas adicionales ni almacenamiento en memoria compartida.
 */
final class RateLimit
{
    private const MAX_ATTEMPTS = 5;

    private const WINDOW_SECONDS = 900;

    public static function assertAllowed(string $login): void
    {
        try {
            $row = self::read($login);
        } catch (\Throwable $exception) {
            // La limitación de intentos es una protección auxiliar: si su tabla
            // no responde, el login no debe quedar bloqueado por ello.
            self::logFailure('consultar', $exception);
            return;
        }

        if ($row !== null && (int) $row['count'] >= self::MAX_ATTEMPTS) {
            throw new \Sakai\Http\ApiException(
                'Demasiados intentos. Espera unos minutos antes de volver a intentarlo.',
                429
            );
        }
    }

    public static function recordFailure(string $login): void
    {
        try {
            self::writeFailure($login);
        } catch (\Throwable $exception) {
            self::logFailure('registrar', $exception);
        }
    }

    public static function clear(string $login): void
    {
        try {
            $stmt = Database::connection()->prepare(
                "DELETE FROM cache_api WHERE proveedor = 'auth_rate' AND clave_cache = :clave"
            );
            $stmt->execute([':clave' => self::key($login)]);
        } catch (\Throwable $exception) {
            self::logFailure('limpiar', $exception);
        }
    }

    private static function writeFailure(string $login): void
    {
        $row = self::read($login);
        $count = $row === null ? 1 : (int) $row['count'] + 1;

        // WINDOW_SECONDS es una constante entera, nunca entrada del usuario.
        $sql = "INSERT INTO cache_api (proveedor, clave_cache, respuesta, expira_at)
                VALUES ('auth_rate', :clave, :respuesta, DATE_ADD(UTC_TIMESTAMP(), INTERVAL "
            . self::WINDOW_SECONDS . " SECOND))
                ON DUPLICATE KEY UPDATE
                   respuesta = VALUES(respuesta),
                   expira_at = VALUES(expira_at)";

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute([
            ':clave' => self::key($login),
            ':respuesta' => json_encode(['count' => $count], JSON_UNESCAPED_UNICODE),
        ]);
    }

    /** @return array{count:int}|null */
    private static function read(string $login): ?array
    {
        $stmt = Database::connection()->prepare(
            "SELECT respuesta FROM cache_api
             WHERE proveedor = 'auth_rate' AND clave_cache = :clave AND expira_at > UTC_TIMESTAMP()
             LIMIT 1"
        );
        $stmt->execute([':clave' => self::key($login)]);
        $value = $stmt->fetchColumn();

        if ($value === false) {
            return null;
        }

        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? ['count' => (int) ($decoded['count'] ?? 0)] : ['count' => 0];
    }

    private static function logFailure(string $action, \Throwable $exception): void
    {
        error_log('[Sakai-Sound RateLimit] No se pudo ' . $action . ' el contador de intentos: ' . $exception->getMessage());
    }

    private static function key(string $login): string
    {
        return hash('sha256', \Sakai\Helpers\Utf8::lower(trim($login)) . '|' . \Sakai\Helpers\Http::clientIp());
    }
}
