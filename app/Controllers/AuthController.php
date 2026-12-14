<?php
declare(strict_types=1);

namespace Sakai\Controllers;

use Sakai\Helpers\Http;
use Sakai\Http\Api;
use Sakai\Middleware\Auth;
use Sakai\Services\AuthService;

final class AuthController
{
    private ?AuthService $auth;

    public function __construct(?AuthService $auth = null)
    {
        // El servicio se crea al necesitarlo: AuthService abre la conexión a
        // MySQL, y `me`/`logout` deben poder responder (y entregar el token CSRF)
        // aunque la base de datos no esté disponible.
        $this->auth = $auth;
    }

    private function auth(): AuthService
    {
        return $this->auth ??= new AuthService();
    }

    public function register(): void
    {
        Api::verifyCsrf();
        $input = Http::input();

        $user = $this->auth()->register(
            Http::string($input, 'username', 50),
            Http::string($input, 'email', 190),
            (string) ($input['password'] ?? '')
        );

        Api::success([
            'authenticated' => true,
            'user' => $user,
            'csrfToken' => Auth::csrfToken(),
        ], 'Cuenta creada correctamente.', 201);
    }

    public function login(): void
    {
        Api::verifyCsrf();
        $input = Http::input();

        $user = $this->auth()->login(
            Http::string($input, 'login', 190),
            (string) ($input['password'] ?? '')
        );

        Api::success([
            'authenticated' => true,
            'user' => $user,
            'csrfToken' => Auth::csrfToken(),
        ], 'Sesión iniciada correctamente.');
    }

    public function logout(): void
    {
        Api::verifyCsrf();
        Auth::logout();

        // La sesión se destruye: se abre una nueva para que el cliente pueda
        // seguir operando en modo invitado con un token CSRF válido.
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        // `Auth::logout()` borra la cookie de sesión y PHP ya no la vuelve a
        // emitir en esta misma petición: sin este paso el token devuelto
        // pertenecería a una sesión a la que el cliente no conserva acceso.
        if (ini_get('session.use_cookies')) {
            session_regenerate_id(true);
        }

        Api::success([
            'authenticated' => false,
            'user' => null,
            'csrfToken' => Auth::csrfToken(),
        ], 'Sesión cerrada.');
    }

    public function me(): void
    {
        $user = Auth::user();
        $csrfToken = Auth::csrfToken();
        session_write_close();

        Api::success([
            'authenticated' => $user !== null,
            'user' => $user !== null ? Auth::publicUser($user) : null,
            'csrfToken' => $csrfToken,
        ]);
    }

    public function update(): void
    {
        Api::verifyCsrf();
        $user = Auth::requireUser();
        $input = Http::input();

        $updated = $this->auth()->updateProfile(
            (int) $user['id'],
            Http::string($input, 'username', 50),
            Http::string($input, 'email', 190),
            array_key_exists('avatar', $input) && is_string($input['avatar']) ? $input['avatar'] : null
        );

        Api::success([
            'authenticated' => true,
            'user' => $updated,
            'csrfToken' => Auth::csrfToken(),
        ], 'Perfil actualizado.');
    }
}
