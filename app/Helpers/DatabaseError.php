<?php
declare(strict_types=1);

namespace Sakai\Helpers;

use PDOException;

/** Clasifica errores de índices únicos sin confundirlos con otras violaciones SQLSTATE 23000. */
final class DatabaseError
{
    public static function isDuplicateIndex(PDOException $exception, string $indexName): bool
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        if ($driverCode !== 1062) {
            return false;
        }

        $message = strtolower((string) $exception->getMessage());
        $index = strtolower($indexName);

        // MariaDB/MySQL normalmente informan: Duplicate entry ... for key 'index_name'.
        return str_contains($message, $index);
    }
}
