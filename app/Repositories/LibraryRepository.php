<?php
declare(strict_types=1);

namespace Sakai\Repositories;

use PDO;
use Sakai\Config\Database;

/**
 * Biblioteca musical de metadatos. Nunca selecciona archivos_musica.contenido.
 */
final class LibraryRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /** @return list<array<string, mixed>> */
    public function listForUser(int $usuarioId, string $scope = 'library'): array
    {
        $where = 'WHERE m.usuario_id = :usuario_id';
        if ($scope === 'uploads') {
            $where .= " AND m.origen = 'upload'";
        } elseif ($scope === 'library') {
            // Biblioteca/colección: solo subidas o canciones locales reales.
            // YouTube no se lista aquí para evitar contaminación por búsqueda/reproducción.
            $where .= " AND m.origen IN ('upload', 'local')";
        }
        // scope 'all' devuelve todo (uso interno/compatibilidad).

        $stmt = $this->pdo->prepare(
            'SELECT m.id, m.titulo, ar.nombre AS artista, al.titulo AS album,
                    m.duracion, m.genero, m.formato, m.mime_type, m.origen,
                    m.archivo_id, m.youtube_video_id, m.created_at, m.updated_at,
                    a.tamano_bytes, a.checksum,
                    (f.id IS NOT NULL) AS favorite
             FROM musicas m
             LEFT JOIN artistas ar ON ar.id = m.artista_id
             LEFT JOIN albumes al ON al.id = m.album_id
             LEFT JOIN archivos_musica a ON a.id = m.archivo_id AND a.usuario_id = m.usuario_id
             LEFT JOIN favoritos f ON f.musica_id = m.id AND f.usuario_id = m.usuario_id
             ' . $where . '
             ORDER BY m.created_at DESC, m.id DESC'
        );
        $stmt->execute([':usuario_id' => $usuarioId]);

        return array_map([$this, 'formatTrack'], $stmt->fetchAll());
    }

    /** @return array<string, mixed>|null */
    public function findForUser(int $musicaId, int $usuarioId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT m.id, m.titulo, ar.nombre AS artista, al.titulo AS album,
                    m.duracion, m.genero, m.formato, m.mime_type, m.origen,
                    m.archivo_id, m.youtube_video_id, m.created_at, m.updated_at,
                    a.tamano_bytes, a.checksum,
                    (f.id IS NOT NULL) AS favorite
             FROM musicas m
             LEFT JOIN artistas ar ON ar.id = m.artista_id
             LEFT JOIN albumes al ON al.id = m.album_id
             LEFT JOIN archivos_musica a ON a.id = m.archivo_id AND a.usuario_id = m.usuario_id
             LEFT JOIN favoritos f ON f.musica_id = m.id AND f.usuario_id = m.usuario_id
             WHERE m.id = :id AND m.usuario_id = :usuario_id
             LIMIT 1'
        );
        $stmt->execute([':id' => $musicaId, ':usuario_id' => $usuarioId]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->formatTrack($row);
    }

    public function findOwnedIds(int $usuarioId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT id FROM musicas WHERE usuario_id = ? AND id IN ({$placeholders})"
        );
        $stmt->execute(array_merge([$usuarioId], $ids));

        return array_map('intval', array_column($stmt->fetchAll(), 'id'));
    }

    public function createArtist(string $name): int
    {
        $name = trim($name) !== '' ? trim($name) : 'Artista desconocido';
        $stmt = $this->pdo->prepare('SELECT id FROM artistas WHERE nombre = :nombre ORDER BY id ASC LIMIT 1');
        $stmt->execute([':nombre' => $name]);
        $id = $stmt->fetchColumn();

        if ($id !== false) {
            return (int) $id;
        }

        $insert = $this->pdo->prepare('INSERT INTO artistas (nombre) VALUES (:nombre)');
        $insert->execute([':nombre' => $name]);

        return (int) $this->pdo->lastInsertId();
    }

    public function createAlbum(string $title, int $artistId): int
    {
        $title = trim($title) !== '' ? trim($title) : 'Sin álbum';
        $stmt = $this->pdo->prepare(
            'SELECT id FROM albumes WHERE titulo = :titulo AND artista_id = :artista_id ORDER BY id ASC LIMIT 1'
        );
        $stmt->execute([':titulo' => $title, ':artista_id' => $artistId]);
        $id = $stmt->fetchColumn();

        if ($id !== false) {
            return (int) $id;
        }

        $insert = $this->pdo->prepare(
            'INSERT INTO albumes (titulo, artista_id) VALUES (:titulo, :artista_id)'
        );
        $insert->execute([':titulo' => $title, ':artista_id' => $artistId]);

        return (int) $this->pdo->lastInsertId();
    }

    public function insertMusic(
        int $usuarioId,
        string $titulo,
        int $artistaId,
        int $albumId,
        ?int $duracion,
        ?string $genero,
        ?string $formato,
        ?string $mimeType,
        int $archivoId
    ): int {
        $stmt = $this->pdo->prepare(
            "INSERT INTO musicas
                (usuario_id, titulo, artista_id, album_id, duracion, genero,
                 formato, mime_type, origen, archivo_id)
             VALUES
                (:usuario_id, :titulo, :artista_id, :album_id, :duracion, :genero,
                 :formato, :mime_type, 'upload', :archivo_id)"
        );
        $stmt->execute([
            ':usuario_id' => $usuarioId,
            ':titulo' => $titulo,
            ':artista_id' => $artistaId,
            ':album_id' => $albumId,
            ':duracion' => $duracion,
            ':genero' => $genero,
            ':formato' => $formato,
            ':mime_type' => $mimeType,
            ':archivo_id' => $archivoId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Busca el video de YouTube ya guardado en la biblioteca del usuario.
     *
     * @return array<string, mixed>|null
     */
    public function findYouTubeForUser(string $videoId, int $usuarioId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM musicas
              WHERE usuario_id = :usuario_id
                AND youtube_video_id = :video_id
                AND origen = \'youtube\'
              ORDER BY id ASC
              LIMIT 1'
        );
        $stmt->execute([':usuario_id' => $usuarioId, ':video_id' => $videoId]);
        $row = $stmt->fetch();

        if ($row === false) {
            return null;
        }

        return $this->findForUser((int) $row['id'], $usuarioId);
    }

    /** Guarda un video de YouTube como canción de la biblioteca (sin archivo). */
    public function insertYouTubeMusic(
        int $usuarioId,
        string $titulo,
        string $artista,
        ?int $duracion,
        string $videoId
    ): int {
        $artistId = $this->createArtist($artista);

        $stmt = $this->pdo->prepare(
            "INSERT INTO musicas
                (usuario_id, titulo, artista_id, duracion, formato, origen, youtube_video_id)
             VALUES
                (:usuario_id, :titulo, :artista_id, :duracion, 'youtube', 'youtube', :video_id)"
        );
        $stmt->execute([
            ':usuario_id' => $usuarioId,
            ':titulo' => $titulo,
            ':artista_id' => $artistId,
            ':duracion' => $duracion,
            ':video_id' => $videoId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** Completa la duración de un video cuando aún no la sabíamos. */
    public function updateYouTubeDuration(int $musicaId, int $usuarioId, int $duracion): bool
    {
        if ($duracion <= 0) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE musicas
                SET duracion = :duracion
              WHERE id = :id
                AND usuario_id = :usuario_id
                AND origen = \'youtube\'
                AND (duracion IS NULL OR duracion = 0)'
        );
        $stmt->execute([
            ':duracion' => $duracion,
            ':id' => $musicaId,
            ':usuario_id' => $usuarioId,
        ]);

        return $stmt->rowCount() > 0;
    }

    public function updateMusic(int $musicaId, int $usuarioId, string $titulo, string $artista, string $album): bool
    {
        $artistId = $this->createArtist($artista);
        $albumId = $this->createAlbum($album, $artistId);

        $stmt = $this->pdo->prepare(
            'UPDATE musicas
             SET titulo = :titulo, artista_id = :artista_id, album_id = :album_id
             WHERE id = :id AND usuario_id = :usuario_id'
        );
        $stmt->execute([
            ':titulo' => $titulo,
            ':artista_id' => $artistId,
            ':album_id' => $albumId,
            ':id' => $musicaId,
            ':usuario_id' => $usuarioId,
        ]);

        return $stmt->rowCount() > 0;
    }

    public function deleteMusic(int $musicaId, int $usuarioId): bool
    {
        $track = $this->findForUser($musicaId, $usuarioId);

        if ($track === null) {
            return false;
        }

        $archivoId = $track['archivo_id'] !== null ? (int) $track['archivo_id'] : 0;

        $this->pdo->beginTransaction();

        try {
            $stmt = $this->pdo->prepare('DELETE FROM musicas WHERE id = :id AND usuario_id = :usuario_id');
            $stmt->execute([':id' => $musicaId, ':usuario_id' => $usuarioId]);

            if ($archivoId > 0) {
                $stmt = $this->pdo->prepare('DELETE FROM archivos_musica WHERE id = :id AND usuario_id = :usuario_id');
                $stmt->execute([':id' => $archivoId, ':usuario_id' => $usuarioId]);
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

    /**
     * Localiza el archivo asociado a una canción del usuario para streaming.
     *
     * @return array<string, mixed>|null
     */
    public function streamFile(int $musicaId, int $usuarioId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.id AS archivo_id, a.mime_type, a.formato, a.tamano_bytes, a.nombre_original
             FROM musicas m
             INNER JOIN archivos_musica a ON a.id = m.archivo_id AND a.usuario_id = m.usuario_id
             WHERE m.id = :id AND m.usuario_id = :usuario_id
             LIMIT 1'
        );
        $stmt->execute([':id' => $musicaId, ':usuario_id' => $usuarioId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed> */
    public function formatTrack(array $row): array
    {
        $id = (string) $row['id'];

        return [
            'id' => $id,
            'title' => (string) $row['titulo'],
            'artist' => $row['artista'] !== null && $row['artista'] !== '' ? (string) $row['artista'] : 'Artista desconocido',
            'album' => $row['album'] !== null && $row['album'] !== '' ? (string) $row['album'] : 'Sin álbum',
            'duration' => $row['duracion'] !== null ? (int) $row['duracion'] : 0,
            'genre' => $row['genero'] !== null ? (string) $row['genero'] : null,
            'format' => $row['formato'] !== null ? (string) $row['formato'] : null,
            'type' => $row['mime_type'] !== null ? (string) $row['mime_type'] : null,
            'origin' => (string) $row['origen'],
            'archivoId' => $row['archivo_id'] !== null ? (string) $row['archivo_id'] : null,
            'youtubeVideoId' => $row['youtube_video_id'] !== null ? (string) $row['youtube_video_id'] : null,
            'youtubeId' => $row['youtube_video_id'] !== null ? (string) $row['youtube_video_id'] : null,
            'size' => isset($row['tamano_bytes']) ? (int) $row['tamano_bytes'] : 0,
            'checksum' => $row['checksum'] !== null ? (string) $row['checksum'] : null,
            'favorite' => (bool) $row['favorite'],
            'addedAt' => strtotime((string) $row['created_at'] . ' UTC') * 1000,
            'updatedAt' => strtotime((string) $row['updated_at'] . ' UTC') * 1000,
            'remote' => true,
            // Los videos de YouTube no tienen archivo propio: se reproducen a
            // través del IFrame Player, nunca por la ruta de streaming.
            'streamUrl' => (string) $row['origen'] === 'youtube'
                ? null
                : 'api/library/stream.php?id=' . rawurlencode($id),
        ];
    }
}
