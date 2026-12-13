<?php
declare(strict_types=1);

namespace Sakai\Repositories;

use PDO;
use Sakai\Config\Database;

final class FavoriteRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /** @return list<string> */
    public function musicIds(int $usuarioId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT musica_id FROM favoritos WHERE usuario_id = :usuario_id ORDER BY created_at DESC, id DESC'
        );
        $stmt->execute([':usuario_id' => $usuarioId]);

        return array_map('strval', array_column($stmt->fetchAll(), 'musica_id'));
    }

    /**
     * Alterna el favorito y devuelve el estado final.
     */
    public function toggle(int $usuarioId, int $musicaId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM musicas WHERE id = :id AND usuario_id = :usuario_id LIMIT 1');
        $stmt->execute([':id' => $musicaId, ':usuario_id' => $usuarioId]);

        if ($stmt->fetchColumn() === false) {
            throw new \Sakai\Http\ApiException('La canción no pertenece a tu biblioteca.', 403);
        }

        $stmt = $this->pdo->prepare(
            'SELECT id FROM favoritos WHERE usuario_id = :usuario_id AND musica_id = :musica_id LIMIT 1'
        );
        $stmt->execute([':usuario_id' => $usuarioId, ':musica_id' => $musicaId]);
        $favoriteId = $stmt->fetchColumn();

        if ($favoriteId !== false) {
            $stmt = $this->pdo->prepare('DELETE FROM favoritos WHERE id = :id');
            $stmt->execute([':id' => (int) $favoriteId]);

            return false;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO favoritos (usuario_id, musica_id) VALUES (:usuario_id, :musica_id)'
        );
        $stmt->execute([':usuario_id' => $usuarioId, ':musica_id' => $musicaId]);

        return true;
    }

    public function set(int $usuarioId, int $musicaId, bool $favorite): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM favoritos WHERE usuario_id = :usuario_id AND musica_id = :musica_id LIMIT 1'
        );
        $stmt->execute([':usuario_id' => $usuarioId, ':musica_id' => $musicaId]);
        $exists = $stmt->fetchColumn() !== false;

        if ($favorite === $exists) {
            return $favorite;
        }

        return $this->toggle($usuarioId, $musicaId);
    }

    public function clear(int $usuarioId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM favoritos WHERE usuario_id = :usuario_id');
        $stmt->execute([':usuario_id' => $usuarioId]);
    }
}
