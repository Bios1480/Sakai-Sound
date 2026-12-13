<?php
declare(strict_types=1);

namespace Sakai\Middleware;

use Sakai\Http\ApiException;

/** Limita llamadas a proveedores externos por sesión para proteger cuotas y claves. */
final class ExternalApiRateLimit
{
    public static function assertAllowed(string $provider, int $maxRequests = 20, int $windowSeconds = 60): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) return;
        $now = time();
        $key = 'external_api_rate_' . preg_replace('/[^a-z0-9_]/i', '', $provider);
        $bucket = $_SESSION[$key] ?? ['started' => $now, 'count' => 0];
        if (!is_array($bucket) || ($now - (int) ($bucket['started'] ?? 0)) >= $windowSeconds) {
            $bucket = ['started' => $now, 'count' => 0];
        }
        $bucket['count'] = (int) ($bucket['count'] ?? 0) + 1;
        $_SESSION[$key] = $bucket;
        if ($bucket['count'] > $maxRequests) {
            throw new ApiException('Has realizado demasiadas búsquedas. Espera un minuto e inténtalo de nuevo.', 429, ['code' => 'external_api_rate_limited']);
        }
    }
}
