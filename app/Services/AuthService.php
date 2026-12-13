<?php
declare(strict_types=1);

namespace Sakai\Services;

use Sakai\Helpers\Validator;
use Sakai\Helpers\DatabaseError;
use Sakai\Http\ApiException;
use Sakai\Middleware\Auth;
use Sakai\Middleware\RateLimit;
use Sakai\Repositories\UserRepository;

final class AuthService
{
    private ?UserRepository $users;

    public function __construct(?UserRepository $users = null)
    {
        $this->users = $users;
    }

    /** @return array<string, mixed> */
    public function register(string $username, string $email, string $password): array
    {
        $username = Validator::username($username);
        $email = Validator::email($email);
        $password = Validator::password($password);

        if ($this->users()->usernameExists($username)) {
            throw new ApiException('Ese nombre de usuario ya está registrado.', 409);
        }

        if ($this->users()->emailExists($email)) {
            throw new ApiException('Ese correo ya está registrado.', 409);
        }

        try {
            $userId = $this->users()->create($username, $email, password_hash($password, PASSWORD_DEFAULT));
        } catch (\PDOException $exception) {
            if (
                DatabaseError::isDuplicateIndex($exception, 'uq_usuarios_username')
                || DatabaseError::isDuplicateIndex($exception, 'uq_usuarios_email')
            ) {
                throw new ApiException('El usuario o el correo ya están registrados.', 409);
            }

            throw $exception;
        }

        Auth::login($userId);

        $user = $this->users()->findById($userId);

        if ($user === null) {
            throw new ApiException('La cuenta se creó, pero no se pudo recuperar.', 500);
        }

        return Auth::publicUser($user);
    }

    /** @return array<string, mixed> */
    public function login(string $login, string $password): array
    {
        $login = trim($login);

        if ($login === '' || $password === '') {
            throw new ApiException('Escribe tu usuario o correo y tu contraseña.', 422);
        }

        $users = $this->users();
        RateLimit::assertAllowed($login);
        $user = $users->findByLogin($login);

        if ($user === null || !password_verify($password, (string) $user['password_hash'])) {
            RateLimit::recordFailure($login);
            throw new ApiException('Las credenciales no son correctas.', 401);
        }

        if ((string) $user['account_status'] !== 'activo') {
            throw new ApiException('Esta cuenta no está activa.', 403);
        }

        $userId = (int) $user['id'];

        if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
            $this->users()->updatePassword($userId, password_hash($password, PASSWORD_DEFAULT));
        }

        RateLimit::clear($login);
        Auth::login($userId);
        $this->users()->updateLastLogin($userId);

        $fresh = $this->users()->findById($userId);

        if ($fresh === null) {
            throw new ApiException('No se pudo recuperar la cuenta.', 500);
        }

        return Auth::publicUser($fresh);
    }

    private function users(): UserRepository
    {
        return $this->users ??= new UserRepository();
    }

    /** @return array<string, mixed> */
    public function updateProfile(int $userId, string $username, string $email, ?string $avatar): array
    {
        $username = Validator::username($username);
        $email = Validator::email($email);

        $current = $this->users->findById($userId);

        if ($current === null) {
            throw new ApiException('La cuenta no existe.', 404);
        }

        if (\Sakai\Helpers\Utf8::lower($username) !== \Sakai\Helpers\Utf8::lower((string) $current['username']) && $this->users->usernameExists($username)) {
            throw new ApiException('Ese nombre de usuario ya está en uso.', 409);
        }

        if (\Sakai\Helpers\Utf8::lower($email) !== \Sakai\Helpers\Utf8::lower((string) $current['email']) && $this->users->emailExists($email)) {
            throw new ApiException('Ese correo ya está en uso.', 409);
        }

        if ($avatar !== null && \Sakai\Helpers\Utf8::length($avatar) > 255) {
            throw new ApiException('La URL del avatar es demasiado larga.', 422);
        }

        $this->users->updateProfile($userId, $username, $email, $avatar === '' ? null : $avatar);

        $fresh = $this->users->findById($userId);

        if ($fresh === null) {
            throw new ApiException('No se pudo recuperar la cuenta.', 500);
        }

        return Auth::publicUser($fresh);
    }
}
