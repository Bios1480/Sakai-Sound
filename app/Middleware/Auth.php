<?php
declare(strict_types=1);

namespace Sakai\Middleware;

use Sakai\Config\Database;
use Sakai\Helpers\Http;
use Sakai\Http\ApiException;

/**
 * Sesión PHP, usuario actual y protección CSRF.
 */
final class Auth
{
    /** @var array<string, mixed>|null */
    private static ?array $cachedUser = null;

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }

        return (string) $_SESSION['csrf'];
    }

    public static function verifyCsrf(): void
    {
        try {
            $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');

            if ($token === '' && isset($_POST['_csrf'])) {
                $token = (string) $_POST['_csrf'];
            }

            $expected = (string) ($_SESSION['csrf'] ?? '');

            if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
                throw new ApiException(
                    'La solicitud no es válida. Recarga la página e inténtalo de nuevo.',
                    403,
                    ['code' => 'csrf_invalid']
                );
            }
        } finally {
            self::closeSession();
        }
    }

    /** @return array<string, mixed>|null */
    public static function user(): ?array
    {
        if (self::$cachedUser !== null) {
            return self::$cachedUser;
        }

        $userId = (int) ($_SESSION['user_id'] ?? 0);

        if ($userId <= 0) {
            return null;
        }

        $stmt = Database::connection()->prepare(
            "SELECT id, username, email, avatar, account_status, created_at, last_login
             FROM usuarios
             WHERE id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $userId]);
        $user = $stmt->fetch();

        if ($user === false || (string) $user['account_status'] !== 'activo') {
            self::forget();
            return null;
        }

        self::$cachedUser = $user;

        return self::$cachedUser;
    }

    /** @return array<string, mixed> */
    public static function requireUser(): array
    {
        try {
            $user = self::user();

            if ($user === null) {
                throw new ApiException('Debes iniciar sesión para realizar esta operación.', 401);
            }

            return $user;
        } finally {
            self::closeSession();
        }
    }

    public static function userId(): int
    {
        return (int) self::requireUser()['id'];
    }

    public static function login(int $userId): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
            throw new ApiException('La sesión no está disponible.', 500);
        }

        session_regenerate_id(true);
        $_SESSION['user_id'] = $userId;
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        self::$cachedUser = null;

        // La cookie/sesión PHP anterior es la autenticación real. La tabla
        // `sesiones` es solo un registro auxiliar; un esquema desactualizado
        // en esa tabla no debe convertir un login/registro correcto en HTTP 500.
        try {
            $stmt = Database::connection()->prepare(
                'INSERT INTO sesiones (id, usuario_id, ip_address, user_agent, datos, last_activity)
                 VALUES (:id, :usuario_id, :ip, :agent, :datos, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE
                    usuario_id = VALUES(usuario_id),
                    ip_address = VALUES(ip_address),
                    user_agent = VALUES(user_agent),
                    last_activity = UTC_TIMESTAMP()'
            );
            $stmt->execute([
                ':id' => session_id(),
                ':usuario_id' => $userId,
                ':ip' => Http::clientIp(),
                ':agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
                ':datos' => json_encode(['csrf' => true], JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $exception) {
            error_log(sprintf(
                '[Sakai-Sound Auth] La sesión PHP del usuario %d quedó activa, pero no se pudo actualizar el registro auxiliar `sesiones`: %s',
                $userId,
                $exception->getMessage()
            ));
        }
    }

    public static function logout(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
            throw new ApiException('La sesión no está disponible.', 500);
        }

        $sessionId = session_id();
        $_SESSION = [];
        self::closeSession();

        try {
            $stmt = Database::connection()->prepare('DELETE FROM sesiones WHERE id = :id');
            $stmt->execute([':id' => $sessionId]);
        } catch (\Throwable $exception) {
            error_log('[Sakai-Sound Auth] No se pudo eliminar el registro auxiliar de sesión: ' . $exception->getMessage());
        }

        if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
            throw new ApiException('La sesión no está disponible.', 500);
        }

        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => (bool) $params['secure'],
                'httponly' => (bool) $params['httponly'],
                'samesite' => 'Lax',
            ]);
        }

        session_destroy();
        self::$cachedUser = null;
    }

    private static function closeSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    public static function forget(): void
    {
        unset($_SESSION['user_id']);
        self::$cachedUser = null;
    }

    /** @param array<string, mixed> $user */
    public static function publicUser(array $user): array
    {
        return [
            'id' => (int) $user['id'],
            'username' => (string) $user['username'],
            'email' => (string) $user['email'],
            'avatar' => $user['avatar'] !== null ? (string) $user['avatar'] : null,
            'created_at' => (string) $user['created_at'],
            'last_login' => $user['last_login'] !== null ? (string) $user['last_login'] : null,
        ];
    }
}
