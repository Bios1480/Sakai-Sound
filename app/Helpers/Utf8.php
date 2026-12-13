<?php
declare(strict_types=1);

namespace Sakai\Helpers;

/**
 * Funciones UTF-8 con fallback para hostings PHP que no tienen mbstring.
 * En los campos de usuario, los identificadores permitidos son ASCII; para
 * textos generales, el fallback cuenta caracteres UTF-8 sin depender de una
 * extensión opcional.
 */
final class Utf8
{
    public static function length(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }

        $count = preg_match_all('/./us', $value, $matches);
        return $count === false ? strlen($value) : $count;
    }

    public static function lower(string $value): string
    {
        if (function_exists('mb_strtolower')) {
            return mb_strtolower($value, 'UTF-8');
        }

        // strtolower cubre el conjunto ASCII usado por usernames y emails
        // convencionales. No transforma letras Unicode sin mbstring.
        return strtolower($value);
    }

    /** Recorta a un máximo de caracteres UTF-8 sin cortar secuencias a la mitad. */
    public static function truncate(string $value, int $max): string
    {
        if ($max <= 0) {
            return '';
        }

        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $max, 'UTF-8');
        }

        return preg_match('/^.{0,' . $max . '}/us', $value, $matches) === 1 ? $matches[0] : substr($value, 0, $max);
    }
}
