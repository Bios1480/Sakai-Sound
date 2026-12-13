<?php
declare(strict_types=1);

namespace Sakai\Helpers;

use Sakai\Http\ApiException;

/**
 * Validación real de archivos de audio.
 *
 * El formato se decide por el CONTENIDO (finfo), no por el nombre: un archivo
 * migrado desde el navegador puede no tener extensión o tener una incorrecta.
 * La extensión solo se usa como apoyo cuando finfo devuelve un tipo genérico
 * (application/octet-stream), algo habitual en MP3 sin cabecera ID3 y en MP4.
 */
final class AudioValidator
{
    /** Extensiones admitidas => formato interno. */
    private const EXTENSIONS = [
        'mp3' => 'mp3',
        'wav' => 'wav',
        'flac' => 'flac',
        'ogg' => 'ogg',
        'oga' => 'ogg',
        'opus' => 'ogg',
        'm4a' => 'm4a',
        'mp4' => 'mp4',
        'aac' => 'aac',
    ];

    /** MIME detectado por finfo => formato interno. */
    private const MIME_FORMATS = [
        'audio/mpeg' => 'mp3',
        'audio/mp3' => 'mp3',
        'audio/x-mp3' => 'mp3',
        'audio/x-mpeg' => 'mp3',
        'audio/mpeg3' => 'mp3',
        'audio/x-mpeg-3' => 'mp3',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
        'audio/wave' => 'wav',
        'audio/vnd.wave' => 'wav',
        'audio/flac' => 'flac',
        'audio/x-flac' => 'flac',
        'audio/ogg' => 'ogg',
        'application/ogg' => 'ogg',
        'audio/vorbis' => 'ogg',
        'audio/x-vorbis+ogg' => 'ogg',
        'audio/x-opus+ogg' => 'ogg',
        'audio/opus' => 'ogg',
        'audio/mp4' => 'm4a',
        'audio/x-m4a' => 'm4a',
        'audio/m4a' => 'm4a',
        'audio/aac' => 'aac',
        'audio/aacp' => 'aac',
        'audio/x-aac' => 'aac',
        'audio/x-hx-aac-adts' => 'aac',
        // Contenedor MP4: puede ser .m4a o .mp4 (se decide con la extensión).
        'video/mp4' => 'mp4',
        'application/mp4' => 'mp4',
    ];

    /** Tipo MIME canónico con el que se guarda y se sirve cada formato. */
    private const CANONICAL_MIME = [
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'flac' => 'audio/flac',
        'ogg' => 'audio/ogg',
        'm4a' => 'audio/mp4',
        'mp4' => 'video/mp4',
        'aac' => 'audio/aac',
    ];

    /** Tipos que finfo usa cuando no reconoce el contenido con precisión. */
    private const GENERIC_MIMES = ['', 'application/octet-stream', 'application/x-empty', 'binary/octet-stream'];

    /**
     * @return array{mime:string, format:string}
     */
    public static function inspect(string $tmpPath, string $originalName): array
    {
        if (!is_file($tmpPath) || !is_readable($tmpPath)) {
            throw new ApiException('No se recibió un archivo válido.', 422);
        }

        $size = (int) filesize($tmpPath);

        if ($size <= 0) {
            throw new ApiException('El archivo está vacío.', 422);
        }

        if ($size > UploadLimits::maxBytes()) {
            throw new ApiException(
                'El archivo supera el límite permitido de ' . UploadLimits::maxMegabytes() . ' MB.',
                413
            );
        }

        if (!class_exists(\finfo::class)) {
            throw new ApiException('El servidor no puede verificar el tipo real del archivo.', 500);
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $extensionFormat = self::EXTENSIONS[$extension] ?? null;

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = strtolower(trim((string) $finfo->file($tmpPath)));
        // Algunos libmagic devuelven "audio/mpeg; charset=binary".
        $mime = trim(explode(';', $mime)[0]);

        $format = self::MIME_FORMATS[$mime] ?? null;

        if ($format === null) {
            // Contenido no reconocido: solo se confía en la extensión si finfo
            // devolvió un tipo genérico y la extensión es de audio admitido.
            if ($extensionFormat === null) {
                throw new ApiException('Formato no permitido. Usa MP3, WAV, FLAC, OGG, M4A, AAC o MP4 con audio.', 422);
            }

            if (!in_array($mime, self::GENERIC_MIMES, true)) {
                throw new ApiException('El contenido del archivo no coincide con un formato de audio permitido.', 422);
            }

            $format = $extensionFormat;
        } elseif ($format === 'mp4' && in_array($extensionFormat, ['m4a', 'mp4'], true)) {
            // Un contenedor MP4 se conserva como .m4a o .mp4 según su nombre.
            $format = $extensionFormat;
        } elseif ($format === 'mp4') {
            $format = 'm4a';
        }

        if (in_array($format, ['m4a', 'mp4'], true) && !Mp4Parser::hasAudioTrack($tmpPath)) {
            throw new ApiException('El archivo MP4 no contiene una pista de audio compatible.', 422);
        }

        return [
            'mime' => self::CANONICAL_MIME[$format],
            'format' => $format,
        ];
    }
}
