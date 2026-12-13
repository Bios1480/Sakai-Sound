<?php
declare(strict_types=1);

namespace Sakai\Exceptions;

use RuntimeException;

final class DuplicateChecksumException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Ya existe un archivo con el mismo checksum para este usuario.');
    }
}
