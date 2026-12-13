<?php
declare(strict_types=1);

namespace Sakai\Helpers;

use Sakai\Http\ApiException;

final class Validator
{
    public static function username(string $value): string
    {
        $value = trim($value);

        if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $value)) {
            throw new ApiException('El usuario debe tener entre 3 y 50 caracteres y solo puede usar letras, números, punto, guion o guion bajo.', 422);
        }

        return $value;
    }

    public static function email(string $value): string
    {
        $value = Utf8::lower(trim($value));

        if ($value === '' || Utf8::length($value) > 190 || !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            throw new ApiException('El correo electrónico no es válido.', 422);
        }

        return $value;
    }

    public static function password(string $value): string
    {
        if (strlen($value) < 8 || strlen($value) > 200) {
            throw new ApiException('La contraseña debe tener al menos 8 caracteres.', 422);
        }

        return $value;
    }

    public static function title(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            throw new ApiException('El título no puede estar vacío.', 422);
        }

        if (Utf8::length($value) > 200) {
            throw new ApiException('El título es demasiado largo.', 422);
        }

        return $value;
    }

    public static function idList($value): array
    {
        if (!is_array($value)) {
            throw new ApiException('La lista de canciones no es válida.', 422);
        }

        $ids = [];

        foreach ($value as $id) {
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                throw new ApiException('La lista contiene un identificador no válido.', 422);
            }

            $id = (int) $id;

            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }
}
