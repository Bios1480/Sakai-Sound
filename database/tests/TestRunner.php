<?php
declare(strict_types=1);

final class TestRunner
{
    private int $passed = 0;

    private int $failed = 0;

    private int $skipped = 0;

    /** @var list<string> */
    private array $failures = [];

    /**
     * Detecta TiDB (Serverless incluido): MySQL-compatible, pero descarta las
     * restricciones CHECK del DDL y no las materializa en information_schema.
     */
    public static function isTiDB(PDO $pdo): bool
    {
        try {
            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();

            return stripos($version, 'TiDB') !== false;
        } catch (Throwable $exception) {
            return false;
        }
    }

    /** Marca una aserción como no aplicable en este motor (no cuenta como fallo). */
    public function skip(string $message): void
    {
        $this->skipped++;
        echo '  [SKIP] ' . $message . "\n";
    }

    public function section(string $name): void
    {
        echo "\n== {$name} ==\n";
    }

    public function assertTrue(bool $condition, string $message): void
    {
        if ($condition) {
            $this->pass($message);
            return;
        }

        $this->fail($message);
    }

    public function assertSame($expected, $actual, string $message): void
    {
        if ($expected === $actual) {
            $this->pass($message);
            return;
        }

        $this->fail($message . ' (esperado: ' . var_export($expected, true) . '; obtenido: ' . var_export($actual, true) . ')');
    }

    public function assertNotNull($value, string $message): void
    {
        $this->assertTrue($value !== null, $message);
    }

    public function assertThrows(callable $callback, string $message, ?string $sqlState = null): void
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            if ($sqlState !== null && $exception instanceof PDOException) {
                $state = $exception->getCode();
                $driverCode = $exception->errorInfo[0] ?? $state;

                if ($state !== $sqlState && $driverCode !== $sqlState) {
                    $this->fail($message . ' (excepción con estado ' . (string) $state . ', esperado ' . $sqlState . ')');
                    return;
                }
            }

            $this->pass($message);
            return;
        }

        $this->fail($message . ' (no se lanzó ninguna excepción)');
    }

    public function fail(string $message, string $detail = ''): void
    {
        $this->failed++;
        $line = '  [FALLO] ' . $message;

        if ($detail !== '') {
            $line .= ': ' . $detail;
        }

        echo $line . "\n";
        $this->failures[] = $message;
    }

    private function pass(string $message): void
    {
        $this->passed++;
        echo '  [OK] ' . $message . "\n";
    }

    public function summary(): int
    {
        echo "\n----------------------------------------\n";
        echo "Pruebas correctas: {$this->passed}\n";
        echo "Pruebas fallidas: {$this->failed}\n";

        if ($this->skipped > 0) {
            echo "Pruebas omitidas (no aplicables a este motor): {$this->skipped}\n";
        }

        if ($this->failures !== []) {
            echo "Fallos:\n";
            foreach ($this->failures as $failure) {
                echo " - {$failure}\n";
            }
        }

        echo "RESULTADO: " . ($this->failed === 0 ? 'OK' : 'CON FALLOS') . "\n";

        return $this->failed === 0 ? 0 : 1;
    }
}
