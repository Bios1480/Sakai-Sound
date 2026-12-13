<?php
declare(strict_types=1);

namespace Sakai\Repositories;

use PDO;
use Sakai\Config\Database;
use Sakai\Exceptions\DuplicateChecksumException;
use Sakai\Helpers\DatabaseError;

/**
 * Archivos de audio almacenados como LONGBLOB.
 * Todas las consultas de contenido exigen el propietario.
 */
final class ArchivoRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    public function guardar(
        int $usuarioId,
        string $nombreOriginal,
        string $mimeType,
        string $formato,
        string $contenido
    ): int {
        if ($usuarioId <= 0) {
            throw new \InvalidArgumentException('El usuario propietario no es válido.');
        }

        if ($contenido === '') {
            throw new \InvalidArgumentException('El archivo de audio está vacío.');
        }

        $checksum = hash('sha256', $contenido);

        // Comprobación anticipada para devolver un 409 únicamente cuando el
        // mismo usuario ya tiene exactamente el mismo contenido.
        $existing = $this->pdo->prepare(
            'SELECT id FROM archivos_musica WHERE usuario_id = :usuario_id AND checksum = :checksum LIMIT 1'
        );
        $existing->execute([':usuario_id' => $usuarioId, ':checksum' => $checksum]);
        if ($existing->fetchColumn() !== false) {
            throw new DuplicateChecksumException();
        }

        // La extensión sale del formato ya validado, no del nombre enviado por el cliente.
        $extension = (string) preg_replace('/[^a-z0-9]/', '', strtolower($formato));
        $sql = 'INSERT INTO archivos_musica
                    (usuario_id, nombre_original, nombre_interno, mime_type, formato, tamano_bytes, contenido, checksum)
                VALUES
                    (:usuario_id, :nombre_original, :nombre_interno, :mime_type, :formato, :tamano_bytes, :contenido, :checksum)';

        // El nombre interno es aleatorio. Si colisiona (extremadamente improbable),
        // generamos otro; nunca etiquetamos esa colisión como checksum duplicado.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $nombreInterno = bin2hex(random_bytes(16)) . ($extension !== '' ? '.' . $extension : '');

            try {
                $stmt = $this->pdo->prepare($sql);
                $stmt->bindValue(':usuario_id', $usuarioId, PDO::PARAM_INT);
                $stmt->bindValue(':nombre_original', $nombreOriginal, PDO::PARAM_STR);
                $stmt->bindValue(':nombre_interno', $nombreInterno, PDO::PARAM_STR);
                $stmt->bindValue(':mime_type', $mimeType, PDO::PARAM_STR);
                $stmt->bindValue(':formato', strtolower($formato), PDO::PARAM_STR);
                $stmt->bindValue(':tamano_bytes', strlen($contenido), PDO::PARAM_INT);
                $stmt->bindValue(':contenido', $contenido, PDO::PARAM_LOB);
                $stmt->bindValue(':checksum', $checksum, PDO::PARAM_STR);
                $stmt->execute();

                return (int) $this->pdo->lastInsertId();
            } catch (\PDOException $exception) {
                if (DatabaseError::isDuplicateIndex($exception, 'uq_archivos_usuario_checksum')) {
                    throw new DuplicateChecksumException();
                }

                if (DatabaseError::isDuplicateIndex($exception, 'uq_archivos_nombre_interno') && $attempt < 2) {
                    continue;
                }

                throw $exception;
            }
        }

        throw new \RuntimeException('No se pudo generar un nombre interno único para el archivo.');
    }

    /** @return array<string, mixed>|null */
    public function metadata(int $archivoId, int $usuarioId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, usuario_id, nombre_original, nombre_interno, mime_type, formato,
                    tamano_bytes, checksum, created_at
             FROM vw_archivos_musica_meta
             WHERE id = :id AND usuario_id = :usuario_id LIMIT 1'
        );
        $stmt->execute([':id' => $archivoId, ':usuario_id' => $usuarioId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function obtenerContenido(int $archivoId, int $usuarioId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, usuario_id, nombre_original, nombre_interno, mime_type, formato,
                    tamano_bytes, checksum, contenido, created_at
             FROM archivos_musica
             WHERE id = :archivo_id AND usuario_id = :usuario_id LIMIT 1'
        );
        $stmt->execute([':archivo_id' => $archivoId, ':usuario_id' => $usuarioId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Devuelve un fragmento del LONGBLOB sin cargar el archivo completo.
     */
    public function chunk(int $archivoId, int $usuarioId, int $offset, int $length): string
    {
        $stmt = $this->pdo->prepare(
            'SELECT SUBSTRING(contenido, :inicio, :longitud) AS fragmento
             FROM archivos_musica
             WHERE id = :archivo_id AND usuario_id = :usuario_id
             LIMIT 1'
        );
        $stmt->bindValue(':inicio', $offset + 1, PDO::PARAM_INT);
        $stmt->bindValue(':longitud', $length, PDO::PARAM_INT);
        $stmt->bindValue(':archivo_id', $archivoId, PDO::PARAM_INT);
        $stmt->bindValue(':usuario_id', $usuarioId, PDO::PARAM_INT);
        $stmt->execute();
        $value = $stmt->fetchColumn();

        return $value === false ? '' : (string) $value;
    }

    public function verificarChecksum(int $archivoId, int $usuarioId): bool
    {
        $row = $this->obtenerContenido($archivoId, $usuarioId);

        if ($row === null) {
            return false;
        }

        return hash_equals((string) $row['checksum'], hash('sha256', (string) $row['contenido']));
    }
}
