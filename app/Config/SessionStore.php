<?php
declare(strict_types=1);

namespace Sakai\Config;

use PDO;
use Throwable;

/**
 * Almacén de sesiones PHP en MySQL/TiDB.
 *
 * En un entorno sin estado (Vercel escala a cero y puede crear varias
 * instancias) los archivos de sesión locales no son fiables. Con
 * SESSION_DRIVER=database la sesión se guarda en la tabla `php_sesiones`, de
 * modo que el login y el token CSRF sobreviven a reinicios y a varias réplicas.
 *
 * Si la base de datos falla, el handler no interrumpe la petición: registra el
 * error y devuelve una sesión vacía. Así la aplicación sigue respondiendo y el
 * fallo real se informa en los endpoints que necesitan MySQL.
 */
final class SessionStore implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface
{
    private const TABLE = 'php_sesiones';

    private const READY_ATTEMPTS = 2;

    private ?PDO $pdo = null;

    private bool $tableChecked = false;

    private int $ttl;

    public function __construct(?PDO $pdo = null, int $ttl = 86400)
    {
        $this->pdo = $pdo;
        $this->ttl = max(60, $ttl);
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        if (!$this->isValidId($id)) {
            return '';
        }

        for ($attempt = 0; $attempt < self::READY_ATTEMPTS; $attempt++) {
            $pdo = $this->connection();

            if ($pdo === null) {
                return '';
            }

            try {
                $stmt = $pdo->prepare(
                    'SELECT datos FROM ' . self::TABLE . ' WHERE id = :id AND last_activity >= :min LIMIT 1'
                );
                $stmt->bindValue(':id', $id);
                $stmt->bindValue(':min', time() - $this->ttl, PDO::PARAM_INT);
                $stmt->execute();
                $value = $stmt->fetchColumn();

                return $value === false ? '' : (string) $value;
            } catch (Throwable $exception) {
                if ($attempt === 0 && $this->ensureTable()) {
                    continue;
                }

                $this->log('read', $exception);
                return '';
            }
        }

        return '';
    }

    public function write(string $id, string $data): bool
    {
        if (!$this->isValidId($id)) {
            return false;
        }

        for ($attempt = 0; $attempt < self::READY_ATTEMPTS; $attempt++) {
            $pdo = $this->connection();

            if ($pdo === null) {
                return false;
            }

            try {
                $stmt = $pdo->prepare(
                    'INSERT INTO ' . self::TABLE . ' (id, datos, last_activity)
                     VALUES (:id, :datos, :actividad)
                     ON DUPLICATE KEY UPDATE datos = VALUES(datos), last_activity = VALUES(last_activity)'
                );
                $stmt->bindValue(':id', $id);
                $stmt->bindValue(':datos', $data, PDO::PARAM_LOB);
                $stmt->bindValue(':actividad', time(), PDO::PARAM_INT);
                $stmt->execute();

                return true;
            } catch (Throwable $exception) {
                if ($attempt === 0 && $this->ensureTable()) {
                    continue;
                }

                $this->log('write', $exception);
                return false;
            }
        }

        return false;
    }

    public function destroy(string $id): bool
    {
        if (!$this->isValidId($id)) {
            return true;
        }

        try {
            $pdo = $this->connection();
            $stmt = $pdo?->prepare('DELETE FROM ' . self::TABLE . ' WHERE id = :id');
            $stmt?->execute([':id' => $id]);
        } catch (Throwable $exception) {
            $this->log('destroy', $exception);
        }

        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        try {
            $pdo = $this->connection();
            $stmt = $pdo?->prepare('DELETE FROM ' . self::TABLE . ' WHERE last_activity < :min');
            $stmt?->execute([':min' => time() - max(60, $max_lifetime)]);

            return $stmt === null ? 0 : $stmt->rowCount();
        } catch (Throwable $exception) {
            $this->log('gc', $exception);

            return false;
        }
    }

    /**
     * Identificador de sesión fuerte para PHP con modo estricto activado.
     */
    public function create_sid(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function validateId(string $id): bool
    {
        return $this->isValidId($id);
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        if (!$this->isValidId($id)) {
            return false;
        }

        try {
            $pdo = $this->connection();
            $stmt = $pdo?->prepare(
                'UPDATE ' . self::TABLE . ' SET last_activity = :actividad WHERE id = :id'
            );
            $stmt?->execute([':actividad' => time(), ':id' => $id]);
        } catch (Throwable $exception) {
            $this->log('touch', $exception);
        }

        return true;
    }

    private function isValidId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9,-]{22,128}$/', $id) === 1;
    }

    private function connection(): ?PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        try {
            $this->pdo = Database::connection();

            return $this->pdo;
        } catch (Throwable $exception) {
            $this->log('connect', $exception);

            return null;
        }
    }

    private function ensureTable(): bool
    {
        if ($this->tableChecked) {
            return false;
        }

        $this->tableChecked = true;
        $pdo = $this->connection();

        if ($pdo === null) {
            return false;
        }

        try {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
                    id VARCHAR(128) NOT NULL,
                    datos MEDIUMBLOB NOT NULL,
                    last_activity INT UNSIGNED NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_php_sesiones_activity (last_activity)
                 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            return true;
        } catch (Throwable $exception) {
            $this->log('create-table', $exception);

            return false;
        }
    }

    private function log(string $operation, Throwable $exception): void
    {
        error_log(sprintf(
            '[Sakai-Sound Session] Fallo al %s la sesión en la base de datos: %s',
            $operation,
            $exception->getMessage()
        ));
    }
}
