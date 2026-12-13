<?php
declare(strict_types=1);

/**
 * Ejecuta el archivo schema.sql sobre una instalación limpia.
 * No elimina bases de datos, tablas ni registros existentes.
 */
final class Setup
{
    /**
     * @return array{statements:int, database:string}
     */
    public static function run(string $schemaPath): array
    {
        if (!is_file($schemaPath) || !is_readable($schemaPath)) {
            throw new RuntimeException("No se encontró el esquema SQL en {$schemaPath}.");
        }

        $sql = file_get_contents($schemaPath);

        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException('El archivo schema.sql está vacío o no se pudo leer.');
        }

        $pdo = Database::serverConnection();
        $database = Database::databaseName();
        $quotedDatabase = '`' . str_replace('`', '``', $database) . '`';

        // El esquema es portable: no fija el nombre de la base de datos.
        // En local se crea aquí (si falta) y se selecciona antes de aplicarlo.
        $pdo->exec(
            "CREATE DATABASE IF NOT EXISTS {$quotedDatabase}
             CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
        $pdo->exec("USE {$quotedDatabase}");

        $statements = self::split($sql);
        $executed = 0;

        foreach ($statements as $statement) {
            $pdo->exec($statement);
            $executed++;
        }

        return [
            'statements' => $executed,
            'database' => $database,
        ];
    }

    /**
     * Divide un script SQL en sentencias sin romper cadenas ni comentarios.
     * El esquema no usa DELIMITER, procedimientos ni triggers.
     *
     * @return list<string>
     */
    public static function split(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $length = strlen($sql);
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';

            if ($inLineComment) {
                if ($char === "\n") {
                    $inLineComment = false;
                    $buffer .= "\n";
                }

                continue;
            }

            if ($inBlockComment) {
                if ($char === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i++;
                }

                continue;
            }

            if (!$inSingle && !$inDouble && !$inBacktick) {
                if ($char === '-' && $next === '-') {
                    $inLineComment = true;
                    $i++;
                    continue;
                }

                if ($char === '#') {
                    $inLineComment = true;
                    continue;
                }

                if ($char === '/' && $next === '*') {
                    $inBlockComment = true;
                    $i++;
                    continue;
                }
            }

            if ($char === "'" && !$inDouble && !$inBacktick) {
                $escaped = $i > 0 && $sql[$i - 1] === '\\';
                if (!$escaped) {
                    $inSingle = !$inSingle;
                }
                $buffer .= $char;
                continue;
            }

            if ($char === '"' && !$inSingle && !$inBacktick) {
                $escaped = $i > 0 && $sql[$i - 1] === '\\';
                if (!$escaped) {
                    $inDouble = !$inDouble;
                }
                $buffer .= $char;
                continue;
            }

            if ($char === '`' && !$inSingle && !$inDouble) {
                $inBacktick = !$inBacktick;
                $buffer .= $char;
                continue;
            }

            if ($char === ';' && !$inSingle && !$inDouble && !$inBacktick) {
                $statement = trim($buffer);
                if ($statement !== '') {
                    $statements[] = $statement;
                }
                $buffer = '';
                continue;
            }

            $buffer .= $char;
        }

        $statement = trim($buffer);
        if ($statement !== '') {
            $statements[] = $statement;
        }

        return $statements;
    }
}
