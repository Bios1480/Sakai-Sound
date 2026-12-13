<?php
declare(strict_types=1);

namespace Sakai\Repositories;

use PDO;
use Sakai\Config\Database;

/**
 * Fragmentos de subida para conexiones con límite de tamaño por petición.
 *
 * Vercel Functions limita el cuerpo de cada petición a 4.5 MB. El navegador
 * envía el audio en fragmentos de 3 MB; aquí se guardan temporalmente en MySQL
 * (no en el sistema de archivos, que es efímero) y al final se reconstruye el
 * archivo en /tmp para reutilizar la validación y el almacenamiento LONGBLOB
 * existentes.
 *
 * Se usan dos tablas: `upload_sessions` (metadatos) y `upload_chunks`
 * (fragmentos). Al borrar la sesión, sus fragmentos se eliminan en cascada.
 */
final class UploadChunkRepository
{
    private const SESSIONS = 'upload_sessions';

    private const CHUNKS = 'upload_chunks';

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * Crea las tablas si aún no existen. La migración normal ya las crea; esto
     * permite que una instalación existente funcione sin pasos manuales.
     */
    public function ensureTable(): void
    {
        try {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS ' . self::SESSIONS . ' (
                    usuario_id BIGINT UNSIGNED NOT NULL,
                    upload_id CHAR(32) NOT NULL,
                    nombre_original VARCHAR(255) NOT NULL,
                    tamano_total BIGINT UNSIGNED NOT NULL,
                    total_chunks INT UNSIGNED NOT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (usuario_id, upload_id),
                    KEY idx_upload_sessions_created (created_at),
                    CONSTRAINT fk_upload_sessions_usuario
                        FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE
                 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS ' . self::CHUNKS . ' (
                    usuario_id BIGINT UNSIGNED NOT NULL,
                    upload_id CHAR(32) NOT NULL,
                    idx INT UNSIGNED NOT NULL,
                    datos LONGBLOB NOT NULL,
                    PRIMARY KEY (usuario_id, upload_id, idx),
                    CONSTRAINT fk_upload_chunks_session
                        FOREIGN KEY (usuario_id, upload_id)
                        REFERENCES ' . self::SESSIONS . ' (usuario_id, upload_id) ON DELETE CASCADE
                 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } catch (\Throwable $exception) {
            error_log('[Sakai-Sound Upload] No se pudieron crear las tablas de fragmentos: ' . $exception->getMessage());
        }
    }

    public function begin(
        int $usuarioId,
        string $uploadId,
        string $originalName,
        int $totalSize,
        int $totalChunks
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . self::SESSIONS . '
                (usuario_id, upload_id, nombre_original, tamano_total, total_chunks)
             VALUES
                (:usuario_id, :upload_id, :nombre, :tamano, :total)'
        );
        $stmt->bindValue(':usuario_id', $usuarioId, PDO::PARAM_INT);
        $stmt->bindValue(':upload_id', $uploadId);
        $stmt->bindValue(':nombre', $originalName);
        $stmt->bindValue(':tamano', $totalSize, PDO::PARAM_INT);
        $stmt->bindValue(':total', $totalChunks, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function save(
        int $usuarioId,
        string $uploadId,
        int $index,
        string $data
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . self::CHUNKS . '
                (usuario_id, upload_id, idx, datos)
             VALUES
                (:usuario_id, :upload_id, :idx, :datos)
             ON DUPLICATE KEY UPDATE datos = VALUES(datos)'
        );
        $stmt->bindValue(':usuario_id', $usuarioId, PDO::PARAM_INT);
        $stmt->bindValue(':upload_id', $uploadId);
        $stmt->bindValue(':idx', $index, PDO::PARAM_INT);
        $stmt->bindValue(':datos', $data, PDO::PARAM_LOB);
        $stmt->execute();
    }

    /** @return array<string, mixed>|null */
    public function metadata(int $usuarioId, string $uploadId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT nombre_original, tamano_total, total_chunks
             FROM ' . self::SESSIONS . '
             WHERE usuario_id = :usuario_id AND upload_id = :upload_id
             LIMIT 1'
        );
        $stmt->execute([':usuario_id' => $usuarioId, ':upload_id' => $uploadId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function hasAll(int $usuarioId, string $uploadId, int $totalChunks): bool
    {
        if ($totalChunks < 1) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS recibidos, MIN(idx) AS primero, MAX(idx) AS ultimo
             FROM ' . self::CHUNKS . '
             WHERE usuario_id = :usuario_id AND upload_id = :upload_id AND idx < :total'
        );
        $stmt->execute([
            ':usuario_id' => $usuarioId,
            ':upload_id' => $uploadId,
            ':total' => $totalChunks,
        ]);
        $row = $stmt->fetch();

        return is_array($row)
            && (int) ($row['recibidos'] ?? 0) === $totalChunks
            && (int) ($row['primero'] ?? -1) === 0
            && (int) ($row['ultimo'] ?? -1) === $totalChunks - 1;
    }

    /**
     * Escribe los fragmentos en orden en el archivo indicado.
     */
    public function assemble(int $usuarioId, string $uploadId, int $totalChunks, string $targetPath): bool
    {
        $handle = @fopen($targetPath, 'wb');

        if ($handle === false) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'SELECT datos FROM ' . self::CHUNKS . '
             WHERE usuario_id = :usuario_id AND upload_id = :upload_id AND idx = :idx
             LIMIT 1'
        );

        try {
            for ($index = 0; $index < $totalChunks; $index++) {
                $stmt->bindValue(':usuario_id', $usuarioId, PDO::PARAM_INT);
                $stmt->bindValue(':upload_id', $uploadId);
                $stmt->bindValue(':idx', $index, PDO::PARAM_INT);
                $stmt->execute();
                $chunk = $stmt->fetchColumn();

                if ($chunk === false || fwrite($handle, (string) $chunk) === false) {
                    return false;
                }
            }
        } finally {
            fclose($handle);
        }

        return true;
    }

    public function delete(int $usuarioId, string $uploadId): void
    {
        try {
            $stmt = $this->pdo->prepare(
                'DELETE FROM ' . self::SESSIONS . ' WHERE usuario_id = :usuario_id AND upload_id = :upload_id'
            );
            $stmt->execute([':usuario_id' => $usuarioId, ':upload_id' => $uploadId]);
        } catch (\Throwable $exception) {
            error_log('[Sakai-Sound Upload] No se pudieron limpiar los fragmentos: ' . $exception->getMessage());
        }
    }

    /**
     * Limpia subidas abandonadas (más de 24 horas). Los fragmentos se borran
     * en cascada.
     */
    public function gc(): void
    {
        try {
            $this->pdo->exec(
                'DELETE FROM ' . self::SESSIONS . ' WHERE created_at < (UTC_TIMESTAMP() - INTERVAL 1 DAY)'
            );
        } catch (\Throwable $exception) {
            error_log('[Sakai-Sound Upload] No se pudo limpiar fragmentos antiguos: ' . $exception->getMessage());
        }
    }
}
