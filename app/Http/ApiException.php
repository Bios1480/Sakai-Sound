<?php
declare(strict_types=1);

namespace Sakai\Http;

/**
 * Excepción controlada que se traduce a una respuesta JSON segura.
 */
final class ApiException extends \RuntimeException
{
    private int $status;

    /** @var array<string, mixed> */
    private array $extra;

    /**
     * @param array<string, mixed> $extra
     */
    public function __construct(string $message, int $status = 400, array $extra = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->extra = $extra;
    }

    public function status(): int
    {
        return $this->status;
    }

    /** @return array<string, mixed> */
    public function extra(): array
    {
        return $this->extra;
    }
}
