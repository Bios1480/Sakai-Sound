<?php
declare(strict_types=1);

/**
 * Acceso a archivos musicales almacenados como LONGBLOB.
 *
 * Todas las lecturas de contenido incluyen el propietario en el WHERE:
 * la capa de aplicación nunca entrega un archivo de otro usuario.
 */
final class ArchivoRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /**
     * Guarda un archivo binario real en MySQL y devuelve su id.
     * El checksum SHA-256 permite detectar duplicados por usuario.
     */
    public function guardar(
        int $usuarioId,
        string $nombreOriginal,
        string $mimeType,
        string $formato,
        string $contenido
    ): int {
        if ($usuarioId <= 0) {
            throw new InvalidArgumentException('El usuario propietario no es válido.');
        }

        if ($contenido === '') {
            throw new InvalidArgumentException('El archivo de audio está vacío.');
        }

        $checksum = hash('sha256', $contenido);
        $extension = strtolower(pathinfo($nombreOriginal, PATHINFO_EXTENSION));
        $nombreInterno = bin2hex(random_bytes(16)) . ($extension !== '' ? '.' . $extension : '');

        $sql = 'INSERT INTO archivos_musica
                    (usuario_id, nombre_original, nombre_interno, mime_type, formato, tamano_bytes, contenido, checksum)
                VALUES
                    (:usuario_id, :nombre_original, :nombre_interno, :mime_type, :formato, :tamano_bytes, :contenido, :checksum)';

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
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                throw new RuntimeException(
                    'Ya existe un archivo con el mismo checksum para este usuario.',
                    0,
                    $exception
                );
            }

            throw $exception;
        }

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Devuelve el binario solo si pertenece al usuario indicado.
     *
     * @return array<string, mixed>|null
     */
    public function obtenerContenido(int $archivoId, int $usuarioId): ?array
    {
        $sql = 'SELECT id, usuario_id, nombre_original, nombre_interno, mime_type, formato,
                       tamano_bytes, checksum, contenido, created_at
                FROM archivos_musica
                WHERE id = :archivo_id AND usuario_id = :usuario_id
                LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':archivo_id' => $archivoId,
            ':usuario_id' => $usuarioId,
        ]);

        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Metadatos paginados sin cargar el LONGBLOB.
     *
     * @return list<array<string, mixed>>
     */
    public function listarMetadatos(int $usuarioId, int $limite = 50): array
    {
        $limite = max(1, min(200, $limite));

        $sql = 'SELECT id, usuario_id, nombre_original, nombre_interno, mime_type, formato,
                       tamano_bytes, checksum, created_at
                FROM vw_archivos_musica_meta
                WHERE usuario_id = :usuario_id
                ORDER BY created_at DESC, id DESC
                LIMIT ' . $limite;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':usuario_id' => $usuarioId]);

        return $stmt->fetchAll();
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
