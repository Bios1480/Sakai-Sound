<?php
declare(strict_types=1);

namespace Sakai\Repositories;

use PDO;
use Sakai\Config\Database;

final class SettingsRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connection();
    }

    /** @return array<string, mixed> */
    public function get(int $usuarioId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT configuraciones FROM configuraciones_usuario WHERE usuario_id = :usuario_id LIMIT 1'
        );
        $stmt->execute([':usuario_id' => $usuarioId]);
        $value = $stmt->fetchColumn();

        if ($value === false) {
            return [];
        }

        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, mixed> $settings */
    public function save(int $usuarioId, array $settings): void
    {
        $json = json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($json === false) {
            throw new \Sakai\Http\ApiException('Las preferencias no se pudieron serializar.', 422);
        }

        if (strlen($json) > 65535) {
            throw new \Sakai\Http\ApiException('Las preferencias son demasiado grandes.', 422);
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO configuraciones_usuario (usuario_id, configuraciones)
             VALUES (:usuario_id, :configuraciones)
             ON DUPLICATE KEY UPDATE configuraciones = VALUES(configuraciones)'
        );
        $stmt->execute([
            ':usuario_id' => $usuarioId,
            ':configuraciones' => $json,
        ]);
    }

    public function clear(int $usuarioId): void
    {
        $this->save($usuarioId, []);
    }
}
