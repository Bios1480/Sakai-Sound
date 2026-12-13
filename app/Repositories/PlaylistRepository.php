<?php
declare(strict_types=1);

namespace Sakai\Repositories;

use PDO;
use Sakai\Config\Database;

final class PlaylistRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /** @return list<array<string, mixed>> */
    public function listForUser(int $usuarioId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, nombre, descripcion, es_publica, created_at, updated_at
             FROM playlists
             WHERE usuario_id = :usuario_id
             ORDER BY updated_at DESC, id DESC'
        );
        $stmt->execute([':usuario_id' => $usuarioId]);
        $playlists = $stmt->fetchAll();

        if ($playlists === []) {
            return [];
        }

        $stmt = $this->pdo->prepare(
            'SELECT pm.playlist_id, pm.musica_id
             FROM playlist_musicas pm
             INNER JOIN playlists p ON p.id = pm.playlist_id
             WHERE p.usuario_id = :usuario_id
             ORDER BY pm.playlist_id ASC, pm.posicion ASC, pm.id ASC'
        );
        $stmt->execute([':usuario_id' => $usuarioId]);

        $tracksByPlaylist = [];
        foreach ($stmt->fetchAll() as $row) {
            $tracksByPlaylist[(int) $row['playlist_id']][] = (string) $row['musica_id'];
        }

        return array_map(static function (array $playlist) use ($tracksByPlaylist): array {
            $id = (int) $playlist['id'];

            return [
                'id' => (string) $id,
                'name' => (string) $playlist['nombre'],
                'description' => $playlist['descripcion'] !== null ? (string) $playlist['descripcion'] : '',
                'isPublic' => (bool) $playlist['es_publica'],
                'songIds' => $tracksByPlaylist[$id] ?? [],
                'createdAt' => strtotime((string) $playlist['created_at'] . ' UTC') * 1000,
                'updatedAt' => strtotime((string) $playlist['updated_at'] . ' UTC') * 1000,
                'remote' => true,
            ];
        }, $playlists);
    }

    /** @return array<string, mixed>|null */
    public function findForUser(int $playlistId, int $usuarioId): ?array
    {
        foreach ($this->listForUser($usuarioId) as $playlist) {
            if ((int) $playlist['id'] === $playlistId) {
                return $playlist;
            }
        }

        return null;
    }

    public function create(int $usuarioId, string $name, string $description = '', bool $isPublic = false): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO playlists (usuario_id, nombre, descripcion, es_publica)
             VALUES (:usuario_id, :nombre, :descripcion, :es_publica)'
        );
        $stmt->execute([
            ':usuario_id' => $usuarioId,
            ':nombre' => $name,
            ':descripcion' => $description !== '' ? $description : null,
            ':es_publica' => $isPublic ? 1 : 0,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function owns(int $playlistId, int $usuarioId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM playlists WHERE id = :id AND usuario_id = :usuario_id LIMIT 1');
        $stmt->execute([':id' => $playlistId, ':usuario_id' => $usuarioId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Actualiza nombre/descripción y sincroniza el orden de canciones.
     * Solo acepta canciones que pertenecen al mismo usuario.
     *
     * @param list<int|string> $songIds
     */
    public function sync(int $playlistId, int $usuarioId, string $name, string $description, array $songIds): bool
    {
        if (!$this->owns($playlistId, $usuarioId)) {
            return false;
        }

        $songIds = array_values(array_unique(array_map('intval', $songIds)));
        $songIds = array_values(array_filter($songIds, static fn (int $id): bool => $id > 0));

        if ($songIds !== []) {
            $placeholders = implode(',', array_fill(0, count($songIds), '?'));
            $stmt = $this->pdo->prepare(
                "SELECT id FROM musicas WHERE usuario_id = ? AND id IN ({$placeholders})"
            );
            $stmt->execute(array_merge([$usuarioId], $songIds));
            $owned = array_map('intval', array_column($stmt->fetchAll(), 'id'));

            if (count($owned) !== count($songIds)) {
                throw new \Sakai\Http\ApiException('Una de las canciones no pertenece a tu biblioteca.', 403);
            }
        }

        $this->pdo->beginTransaction();

        try {
            $stmt = $this->pdo->prepare(
                'UPDATE playlists
                 SET nombre = :nombre, descripcion = :descripcion
                 WHERE id = :id AND usuario_id = :usuario_id'
            );
            $stmt->execute([
                ':nombre' => $name,
                ':descripcion' => $description !== '' ? $description : null,
                ':id' => $playlistId,
                ':usuario_id' => $usuarioId,
            ]);

            if ($songIds === []) {
                $stmt = $this->pdo->prepare('DELETE FROM playlist_musicas WHERE playlist_id = :playlist_id');
                $stmt->execute([':playlist_id' => $playlistId]);
            } else {
                $placeholders = implode(',', array_fill(0, count($songIds), '?'));
                $stmt = $this->pdo->prepare(
                    "DELETE FROM playlist_musicas
                     WHERE playlist_id = ? AND musica_id NOT IN ({$placeholders})"
                );
                $stmt->execute(array_merge([$playlistId], $songIds));

                $upsert = $this->pdo->prepare(
                    'INSERT INTO playlist_musicas (playlist_id, musica_id, posicion)
                     VALUES (:playlist_id, :musica_id, :posicion)
                     ON DUPLICATE KEY UPDATE posicion = VALUES(posicion)'
                );

                foreach ($songIds as $position => $songId) {
                    $upsert->execute([
                        ':playlist_id' => $playlistId,
                        ':musica_id' => $songId,
                        ':posicion' => $position + 1,
                    ]);
                }
            }

            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }

        return true;
    }

    public function delete(int $playlistId, int $usuarioId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM playlists WHERE id = :id AND usuario_id = :usuario_id');
        $stmt->execute([':id' => $playlistId, ':usuario_id' => $usuarioId]);

        return $stmt->rowCount() > 0;
    }

    public function addTrack(int $playlistId, int $usuarioId, int $musicaId): bool
    {
        if (!$this->owns($playlistId, $usuarioId)) {
            throw new \Sakai\Http\ApiException('La playlist no te pertenece.', 403);
        }

        $stmt = $this->pdo->prepare('SELECT 1 FROM musicas WHERE id = :id AND usuario_id = :usuario_id LIMIT 1');
        $stmt->execute([':id' => $musicaId, ':usuario_id' => $usuarioId]);

        if ($stmt->fetchColumn() === false) {
            throw new \Sakai\Http\ApiException('La canción no pertenece a tu biblioteca.', 403);
        }

        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(MAX(posicion), 0) + 1 FROM playlist_musicas WHERE playlist_id = :playlist_id'
        );
        $stmt->execute([':playlist_id' => $playlistId]);
        $position = (int) $stmt->fetchColumn();

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO playlist_musicas (playlist_id, musica_id, posicion)
                 VALUES (:playlist_id, :musica_id, :posicion)'
            );
            $stmt->execute([
                ':playlist_id' => $playlistId,
                ':musica_id' => $musicaId,
                ':posicion' => $position,
            ]);
        } catch (\PDOException $exception) {
            if ($exception->getCode() === '23000') {
                throw new \Sakai\Http\ApiException('La canción ya está en esta playlist.', 409);
            }

            throw $exception;
        }

        return true;
    }

    public function removeTrack(int $playlistId, int $usuarioId, int $musicaId): bool
    {
        if (!$this->owns($playlistId, $usuarioId)) {
            throw new \Sakai\Http\ApiException('La playlist no te pertenece.', 403);
        }

        $stmt = $this->pdo->prepare(
            'DELETE FROM playlist_musicas WHERE playlist_id = :playlist_id AND musica_id = :musica_id'
        );
        $stmt->execute([':playlist_id' => $playlistId, ':musica_id' => $musicaId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Reordena una playlist a partir de la lista completa de canciones.
     *
     * @param list<int|string> $songIds
     */
    public function reorder(int $playlistId, int $usuarioId, array $songIds): bool
    {
        $playlist = $this->findForUser($playlistId, $usuarioId);

        if ($playlist === null) {
            throw new \Sakai\Http\ApiException('La playlist no te pertenece.', 403);
        }

        $normalized = array_map('intval', $songIds);

        if (count($normalized) !== count((array) $playlist['songIds'])) {
            throw new \Sakai\Http\ApiException('El orden debe incluir todas las canciones de la playlist.', 422);
        }

        return $this->sync($playlistId, $usuarioId, (string) $playlist['name'], (string) $playlist['description'], $normalized);
    }
}
