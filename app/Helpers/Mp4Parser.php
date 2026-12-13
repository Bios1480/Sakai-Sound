<?php
declare(strict_types=1);

namespace Sakai\Helpers;

/**
 * Detector mínimo de pista de audio en contenedores MP4.
 * Recorre las cajas ISO BMFF sin cargar el archivo completo en memoria.
 */
final class Mp4Parser
{
    private const CONTAINERS = ['moov', 'trak', 'mdia', 'minf', 'stbl'];

    public static function hasAudioTrack(string $path): bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            $size = (int) filesize($path);

            return self::scan($handle, 0, $size, 0);
        } finally {
            fclose($handle);
        }
    }

    private static function scan($handle, int $start, int $end, int $depth): bool
    {
        if ($depth > 6) {
            return false;
        }

        $offset = $start;

        while ($offset + 8 <= $end) {
            fseek($handle, $offset);
            $header = fread($handle, 8);

            if ($header === false || strlen($header) < 8) {
                return false;
            }

            $size = unpack('N', substr($header, 0, 4))[1];
            $type = substr($header, 4, 4);
            $headerSize = 8;

            if ($size === 1) {
                $extended = fread($handle, 8);

                if ($extended === false || strlen($extended) < 8) {
                    return false;
                }

                $parts = unpack('N2', $extended);
                $size = ((int) $parts[1] << 32) | (int) $parts[2];
                $headerSize = 16;
            } elseif ($size === 0) {
                $size = $end - $offset;
            }

            if ($size < $headerSize || $offset + $size > $end) {
                return false;
            }

            if ($type === 'hdlr') {
                fseek($handle, $offset + $headerSize + 8);
                $handler = fread($handle, 4);

                if ($handler === 'soun') {
                    return true;
                }
            }

            if (in_array($type, self::CONTAINERS, true)) {
                if (self::scan($handle, $offset + $headerSize, $offset + $size, $depth + 1)) {
                    return true;
                }
            }

            $offset += $size;
        }

        return false;
    }
}
