<?php
declare(strict_types=1);

namespace Sakai\Repositories;

use PDO;
use Sakai\Config\Database;

final class UserRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM usuarios WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function findByLogin(string $login): ?array
    {
        // PDO con prepares nativos no permite repetir el mismo marcador.
        $stmt = $this->pdo->prepare(
            'SELECT * FROM usuarios WHERE username = :login_username OR email = :login_email LIMIT 1'
        );
        $stmt->execute([':login_username' => $login, ':login_email' => $login]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function usernameExists(string $username): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM usuarios WHERE username = :value LIMIT 1');
        $stmt->execute([':value' => $username]);

        return $stmt->fetchColumn() !== false;
    }

    public function emailExists(string $email): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM usuarios WHERE email = :value LIMIT 1');
        $stmt->execute([':value' => $email]);

        return $stmt->fetchColumn() !== false;
    }

    public function create(string $username, string $email, string $passwordHash): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO usuarios (username, email, password_hash, account_status)
             VALUES (:username, :email, :password_hash, 'activo')"
        );
        $stmt->execute([
            ':username' => $username,
            ':email' => $email,
            ':password_hash' => $passwordHash,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function updateLastLogin(int $userId): void
    {
        $stmt = $this->pdo->prepare('UPDATE usuarios SET last_login = UTC_TIMESTAMP() WHERE id = :id');
        $stmt->execute([':id' => $userId]);
    }

    public function updateProfile(int $userId, string $username, string $email, ?string $avatar): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE usuarios SET username = :username, email = :email, avatar = :avatar WHERE id = :id'
        );
        $stmt->execute([
            ':username' => $username,
            ':email' => $email,
            ':avatar' => $avatar,
            ':id' => $userId,
        ]);
    }

    public function updatePassword(int $userId, string $passwordHash): void
    {
        $stmt = $this->pdo->prepare('UPDATE usuarios SET password_hash = :hash WHERE id = :id');
        $stmt->execute([':hash' => $passwordHash, ':id' => $userId]);
    }
}
