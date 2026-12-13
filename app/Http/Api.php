<?php
declare(strict_types=1);

namespace Sakai\Http;

use Sakai\Helpers\Http;
use Throwable;

/**
 * Despachador común de la API.
 *
 * - Solo responde JSON.
 * - No expone trazas, SQL ni rutas internas.
 * - Centraliza códigos HTTP y errores.
 */
final class Api
{
    private static ?string $requestId = null;

    public static function handle(string $method, callable $handler): void
    {
        self::securityHeaders();
        self::$requestId = bin2hex(random_bytes(8));
        header('X-Request-ID: ' . self::$requestId);

        try {
            $requested = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

            if ($method === 'STREAM') {
                if (!in_array($requested, ['GET', 'HEAD'], true)) {
                    throw new ApiException('Método no permitido.', 405);
                }
            } elseif ($requested !== $method) {
                header('Allow: ' . $method);
                throw new ApiException('Método no permitido.', 405);
            }

            $handler();
        } catch (ApiException $exception) {
            self::json([
                'success' => false,
                'message' => $exception->getMessage(),
            ] + $exception->extra(), $exception->status());
        } catch (Throwable $exception) {
            self::logUnexpectedException($exception);

            if (self::isSchemaMissing($exception)) {
                self::json([
                    'success' => false,
                    'message' => 'La base de datos está conectada, pero faltan tablas del esquema. Importa database/schema.sql antes de usar la aplicación.',
                    'code' => 'database_schema_missing',
                    'errorId' => self::$requestId,
                ], 503);
            }

            if (self::isDatabaseUnavailable($exception)) {
                self::json([
                    'success' => false,
                    'message' => 'El servidor no pudo conectar con la base de datos. Revisa DB_HOST, DB_PORT y las credenciales en las variables de entorno del servidor (o en el .env local) y que MySQL/TiDB esté activo.',
                    'code' => 'database_unavailable',
                    'errorId' => self::$requestId,
                ], 503);
            }

            self::json([
                'success' => false,
                'message' => 'No se pudo completar la operación. Inténtalo de nuevo.',
                'errorId' => self::$requestId,
            ], 500);
        }
    }

    /** @param array<string, mixed> $payload */
    public static function json(array $payload, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');

        echo json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        exit;
    }

    /** @param array<string, mixed> $data */
    public static function success(array $data = [], string $message = '', int $status = 200): void
    {
        $payload = ['success' => true, 'data' => $data];

        if ($message !== '') {
            $payload['message'] = $message;
        }

        self::json($payload, $status);
    }

    public static function error(string $message, int $status = 400): void
    {
        self::json(['success' => false, 'message' => $message], $status);
    }

    public static function requireUser(): array
    {
        return \Sakai\Middleware\Auth::requireUser();
    }

    public static function verifyCsrf(): void
    {
        \Sakai\Middleware\Auth::verifyCsrf();
    }

    public static function input(): array
    {
        return Http::input();
    }


    /** Distingue "no hay conexión con MySQL" (503) de un fallo interno cualquiera (500). */
    private static function isDatabaseUnavailable(Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            $message = $current->getMessage();

            if ($current instanceof \RuntimeException && (
                str_starts_with($message, 'No se pudo conectar a MySQL')
                || str_starts_with($message, 'Falta DB_USER')
                || str_starts_with($message, 'Falta DB_HOST')
                || str_starts_with($message, 'DB_PORT debe ser')
            )) {
                return true;
            }

            if ($current instanceof \PDOException) {
                $driverCode = (int) ($current->errorInfo[1] ?? 0);

                if (in_array($driverCode, [1040, 1044, 1045, 1049, 1130, 1203, 2002, 2003, 2006, 2013, 2026, 3159], true)) {
                    return true;
                }

                if (preg_match('/\[(1040|1044|1045|1049|1130|1203|2002|2003|2006|2013|2026|3159)\]/', $message) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isSchemaMissing(Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if (!$current instanceof \PDOException) {
                continue;
            }

            $sqlState = strtoupper((string) ($current->errorInfo[0] ?? $current->getCode()));
            $driverCode = (int) ($current->errorInfo[1] ?? 0);

            if ($sqlState === '42S02' || $driverCode === 1146) {
                return true;
            }
        }

        return false;
    }

    private static function logUnexpectedException(Throwable $exception): void
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'CLI'));
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
        $parts = [];

        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            $detail = $current::class . ': ' . $current->getMessage();
            $detail .= ' @ ' . $current->getFile() . ':' . $current->getLine();

            if ($current instanceof \PDOException && is_array($current->errorInfo)) {
                $sqlState = (string) ($current->errorInfo[0] ?? '');
                $driverCode = (string) ($current->errorInfo[1] ?? '');
                $detail .= ' [SQLSTATE=' . $sqlState . ', driver=' . $driverCode . ']';
            }

            $parts[] = $detail;
        }

        error_log(sprintf(
            '[Sakai-Sound API][%s] %s %s | %s',
            self::$requestId ?? 'no-request-id',
            $method,
            $path,
            implode(' <- ', $parts)
        ));
    }

    private static function securityHeaders(): void
    {
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');
        header('X-Content-Type-Options: nosniff');
        header('Permissions-Policy: microphone=(), camera=(), geolocation=()');
    }
}
