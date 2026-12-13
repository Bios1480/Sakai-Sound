<?php
declare(strict_types=1);

namespace Sakai\Helpers;

use Sakai\Config\Env;

/**
 * Límites reales de subida calculados a partir del entorno.
 *
 * maxBytes() es el tamaño máximo del archivo completo (puede superar el límite
 * de una sola petición HTTP y subirse por fragmentos). requestBytes() es el
 * máximo que acepta una petición HTTP concreta y chunkBytes() el tamaño de cada
 * fragmento enviado desde el navegador.
 */
final class UploadLimits
{
    private const MAX_UPLOAD_BYTES = 64 * 1024 * 1024;

    /**
     * Vercel limita el cuerpo de cada petición a 4.5 MB. Se usa 4 MB para
     * dejar margen a las cabeceras multipart; los archivos mayores se envían
     * por fragmentos de 3 MB. En local se puede subir con MAX_REQUEST_BYTES.
     */
    private const MAX_REQUEST_BYTES = 4 * 1024 * 1024;

    /** Fragmento seguro por debajo del límite de 4.5 MB de Vercel Functions. */
    private const CHUNK_BYTES = 3 * 1024 * 1024;

    /** Margen para cabeceras del protocolo y la sentencia SQL del INSERT. */
    private const PACKET_OVERHEAD = 256 * 1024;

    private static ?int $packetLimit = null;

    public static function maxBytes(): int
    {
        $configured = self::iniBytes((string) Env::get('MAX_UPLOAD_BYTES', '0'));
        $packet = self::databasePacketBytes();

        $candidates = array_filter(
            [self::MAX_UPLOAD_BYTES, $configured, $packet],
            static fn (int $value): bool => $value > 0
        );

        return (int) min($candidates);
    }

    /**
     * Tamaño máximo aceptado en una única petición HTTP.
     */
    public static function requestBytes(): int
    {
        $upload = self::iniBytes((string) ini_get('upload_max_filesize'));
        $post = self::iniBytes((string) ini_get('post_max_size'));
        $configured = self::iniBytes((string) Env::get('MAX_REQUEST_BYTES', '0'));

        $candidates = array_filter(
            [$upload, $post, $configured, self::MAX_REQUEST_BYTES, self::maxBytes()],
            static fn (int $value): bool => $value > 0
        );

        return (int) min($candidates);
    }

    /**
     * Tamaño de cada fragmento de subida. En Vercel las peticiones están
     * limitadas a 4.5 MB, por lo que se usan fragmentos de 3 MB.
     */
    public static function chunkBytes(): int
    {
        return (int) min(self::CHUNK_BYTES, self::requestBytes(), self::maxBytes());
    }

    /**
     * El audio se guarda en un LONGBLOB y viaja en un único paquete SQL, por lo
     * que max_allowed_packet limita el tamaño de cada canción. Devuelve 0 si no
     * se puede consultar.
     */
    public static function databasePacketBytes(): int
    {
        if (self::$packetLimit !== null) {
            return self::$packetLimit;
        }

        self::$packetLimit = 0;

        try {
            $value = \Sakai\Config\Database::connection()->query('SELECT @@max_allowed_packet')->fetchColumn();

            if ($value !== false && (int) $value > 0) {
                self::$packetLimit = max(0, (int) $value - self::PACKET_OVERHEAD);
            }
        } catch (\Throwable $exception) {
            error_log('[Sakai-Sound Upload] No se pudo consultar max_allowed_packet: ' . $exception->getMessage());
        }

        return self::$packetLimit;
    }

    public static function maxMegabytes(): int
    {
        $bytes = self::maxBytes();

        // Por debajo de 1 MB se muestra al menos 1 para no anunciar "0 MB".
        return max(1, (int) floor($bytes / 1024 / 1024));
    }

    public static function requestMegabytes(): int
    {
        return max(1, (int) floor(self::requestBytes() / 1024 / 1024));
    }

    public static function chunkMegabytes(): int
    {
        return max(1, (int) floor(self::chunkBytes() / 1024 / 1024));
    }

    private static function iniBytes(string $value): int
    {
        $value = trim($value);

        if ($value === '' || $value === '-1') {
            return PHP_INT_MAX;
        }

        $number = (float) $value;
        $suffix = strtolower(substr($value, -1));

        switch ($suffix) {
            case 'g':
                $number *= 1024;
                // no break
            case 'm':
                $number *= 1024;
                // no break
            case 'k':
                $number *= 1024;
        }

        return (int) $number;
    }
}
