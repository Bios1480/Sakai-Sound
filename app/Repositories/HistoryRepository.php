<?php
declare(strict_types=1);

namespace Sakai\Repositories;

use PDO;
use Sakai\Config\Database;

final class HistoryRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    public function start(int $usuarioId, int $musicaId, int $seconds = 0): int
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM musicas WHERE id = :id AND usuario_id = :usuario_id LIMIT 1');
        $stmt->execute([':id' => $musicaId, ':usuario_id' => $usuarioId]);

        if ($stmt->fetchColumn() === false) {
            throw new \Sakai\Http\ApiException('La canción no pertenece a tu biblioteca.', 403);
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO historial_reproduccion
                (usuario_id, musica_id, reproduccion_iniciada, segundos_reproducidos)
             VALUES (:usuario_id, :musica_id, UTC_TIMESTAMP(), :segundos)'
        );
        $stmt->execute([
            ':usuario_id' => $usuarioId,
            ':musica_id' => $musicaId,
            ':segundos' => max(0, $seconds),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function finish(int $historyId, int $usuarioId, int $seconds): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE historial_reproduccion
             SET reproduccion_finalizada = UTC_TIMESTAMP(),
                 segundos_reproducidos = GREATEST(segundos_reproducidos, :segundos)
             WHERE id = :id AND usuario_id = :usuario_id'
        );
        $stmt->execute([
            ':segundos' => max(0, $seconds),
            ':id' => $historyId,
            ':usuario_id' => $usuarioId,
        ]);

        return $stmt->rowCount() > 0;
    }

    /** @return list<array<string, mixed>> */
    public function listForUser(int $usuarioId, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));

        $stmt = $this->pdo->prepare(
            'SELECT h.id, h.musica_id, h.reproduccion_iniciada, h.reproduccion_finalizada,
                    h.segundos_reproducidos, m.titulo, ar.nombre AS artista
             FROM historial_reproduccion h
             INNER JOIN musicas m ON m.id = h.musica_id AND m.usuario_id = h.usuario_id
             LEFT JOIN artistas ar ON ar.id = m.artista_id
             WHERE h.usuario_id = :usuario_id
             ORDER BY h.reproduccion_iniciada DESC, h.id DESC
             LIMIT ' . $limit
        );
        $stmt->execute([':usuario_id' => $usuarioId]);

        return array_map(static function (array $row): array {
            return [
                'id' => (string) $row['id'],
                'songId' => (string) $row['musica_id'],
                'title' => (string) $row['titulo'],
                'artist' => $row['artista'] !== null ? (string) $row['artista'] : 'Artista desconocido',
                'startedAt' => strtotime((string) $row['reproduccion_iniciada'] . ' UTC') * 1000,
                'finishedAt' => $row['reproduccion_finalizada'] !== null
                    ? strtotime((string) $row['reproduccion_finalizada'] . ' UTC') * 1000
                    : null,
                'seconds' => (int) $row['segundos_reproducidos'],
                'playedAt' => strtotime((string) $row['reproduccion_iniciada'] . ' UTC') * 1000,
            ];
        }, $stmt->fetchAll());
    }

    public function clear(int $usuarioId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM historial_reproduccion WHERE usuario_id = :usuario_id');
        $stmt->execute([':usuario_id' => $usuarioId]);
    }
}
