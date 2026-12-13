<?php
declare(strict_types=1);

namespace Sakai\Helpers;

use Sakai\Http\ApiException;

/**
 * Utilidades HTTP y de validación de entrada.
 */
final class Http
{
    /** @return array<string, mixed> */
    public static function input(): array
    {
        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));

        if (str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input');

            if ($raw === false || trim($raw) === '') {
                return [];
            }

            $decoded = json_decode($raw, true);

            if (!is_array($decoded)) {
                throw new ApiException('El cuerpo JSON no es válido.', 400);
            }

            return $decoded;
        }

        return $_POST;
    }

    public static function query(string $key, ?string $default = null): ?string
    {
        $value = $_GET[$key] ?? null;

        return is_string($value) ? $value : $default;
    }

    public static function string(array $input, string $key, int $maxLength = 255): string
    {
        $value = $input[$key] ?? '';

        if (!is_string($value)) {
            throw new ApiException('El campo ' . $key . ' no es válido.', 422);
        }

        $value = trim($value);

        if (Utf8::length($value) > $maxLength) {
            throw new ApiException('El campo ' . $key . ' es demasiado largo.', 422);
        }

        return $value;
    }

    public static function int(array $input, string $key, ?int $default = null): ?int
    {
        if (!array_key_exists($key, $input) || $input[$key] === '' || $input[$key] === null) {
            return $default;
        }

        if (!is_numeric($input[$key])) {
            throw new ApiException('El campo ' . $key . ' debe ser numérico.', 422);
        }

        return (int) $input[$key];
    }

    public static function bool(array $input, string $key, bool $default = false): bool
    {
        if (!array_key_exists($key, $input)) {
            return $default;
        }

        $value = $input[$key];

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'on', 'yes', 'si', 'sí'], true);
        }

        return $default;
    }

    public static function clientIp(): string
    {
        return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
    }
}
