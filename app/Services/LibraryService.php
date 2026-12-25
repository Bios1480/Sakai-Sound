<?php
declare(strict_types=1);

namespace Sakai\Services;

use Sakai\Config\Database;
use Sakai\Exceptions\DuplicateChecksumException;
use Sakai\Helpers\AudioValidator;
use Sakai\Helpers\UploadLimits;
use Sakai\Helpers\Utf8;
use Sakai\Helpers\Validator;
use Sakai\Http\ApiException;
use Sakai\Repositories\ArchivoRepository;
use Sakai\Repositories\FavoriteRepository;
use Sakai\Repositories\LibraryRepository;

final class LibraryService
{
    private LibraryRepository $library;

    private ArchivoRepository $files;

    private FavoriteRepository $favorites;

    public function __construct(
        ?LibraryRepository $library = null,
        ?ArchivoRepository $files = null,
        ?FavoriteRepository $favorites = null
    ) {
        $this->library = $library ?? new LibraryRepository();
        $this->files = $files ?? new ArchivoRepository();
        $this->favorites = $favorites ?? new FavoriteRepository();
    }

    /** @return list<array<string, mixed>> */
    public function list(int $userId, string $scope = 'library'): array
    {
        $scope = in_array($scope, ['library', 'uploads', 'all'], true) ? $scope : 'library';
        return $this->library->listForUser($userId, $scope);
    }

    /**
     * Sube un archivo real a archivos_musica.contenido y crea su metadato.
     *
     * @param array<string, mixed> $file Entrada de $_FILES
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function upload(int $userId, array $file, array $meta): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new ApiException($this->uploadError((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE)), 422);
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        $originalName = $this->safeFileName((string) ($file['name'] ?? 'audio'));

        if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
            throw new ApiException('La subida no llegó al servidor correctamente.', 400);
        }

        return $this->storeFile($userId, $tmpPath, $originalName, $meta);
    }

    /**
     * Variante usada por la subida por fragmentos: el archivo se reconstruyó en
     * /tmp desde la base de datos y ya pasó por el control de autenticación.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function uploadFromPath(int $userId, string $tmpPath, string $originalName, array $meta): array
    {
        if ($tmpPath === '' || !is_file($tmpPath) || !is_readable($tmpPath)) {
            throw new ApiException('No se pudo reconstruir el archivo subido.', 400);
        }

        return $this->storeFile($userId, $tmpPath, $this->safeFileName($originalName), $meta);
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function storeFile(int $userId, string $tmpPath, string $originalName, array $meta): array
    {
        $realSize = (int) filesize($tmpPath);

        if ($realSize > UploadLimits::maxBytes()) {
            throw new ApiException($this->tooLargeMessage($realSize), 413);
        }

        $validated = AudioValidator::inspect($tmpPath, $originalName);
        $content = file_get_contents($tmpPath);

        if ($content === false || $content === '') {
            throw new ApiException('No se pudo leer el archivo temporal.', 500);
        }

        // Los metadatos llegan del cliente (también al migrar desde el navegador):
        // se normalizan y recortan al tamaño de cada columna en vez de fallar.
        $fallbackTitle = trim((string) pathinfo($originalName, PATHINFO_FILENAME));
        $title = trim((string) ($meta['title'] ?? ''));
        $title = Utf8::truncate($title !== '' ? $title : ($fallbackTitle !== '' ? $fallbackTitle : 'Sin título'), 200);
        $title = Validator::title($title);
        $artist = Utf8::truncate(trim((string) ($meta['artist'] ?? '')), 150);
        $artist = $artist !== '' ? $artist : 'Artista desconocido';
        $album = Utf8::truncate(trim((string) ($meta['album'] ?? '')), 200);
        $album = $album !== '' ? $album : 'Sin álbum';
        $genre = Utf8::truncate(trim((string) ($meta['genre'] ?? '')), 80);
        $duration = isset($meta['duration']) && is_numeric($meta['duration'])
            ? max(0, min(86400, (int) $meta['duration']))
            : null;

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $artistId = $this->library->createArtist($artist);
            $albumId = $this->library->createAlbum($album, $artistId);
            $fileId = $this->files->guardar(
                $userId,
                $originalName,
                $validated['mime'],
                $validated['format'],
                $content
            );
            $musicId = $this->library->insertMusic(
                $userId,
                $title,
                $artistId,
                $albumId,
                $duration,
                $genre !== '' ? $genre : null,
                $validated['format'],
                $validated['mime'],
                $fileId
            );

            $pdo->commit();
        } catch (DuplicateChecksumException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw new ApiException('Ya tienes una canción idéntica en tu biblioteca (mismo checksum).', 409);
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        }

        $track = $this->library->findForUser($musicId, $userId);

        if ($track === null) {
            throw new ApiException('La canción se guardó, pero no se pudo recuperar.', 500);
        }

        return $track;
    }

    /** @return array<string, mixed> */
    public function update(int $userId, int $musicId, array $input): array
    {
        $current = $this->library->findForUser($musicId, $userId);

        if ($current === null) {
            throw new ApiException('La canción no existe en tu biblioteca.', 404);
        }

        $title = Validator::title((string) ($input['title'] ?? $current['title']));
        $artist = trim((string) ($input['artist'] ?? $current['artist'])) ?: 'Artista desconocido';
        $album = trim((string) ($input['album'] ?? $current['album'])) ?: 'Sin álbum';

        $this->library->updateMusic($musicId, $userId, $title, $artist, $album);

        if (array_key_exists('favorite', $input)) {
            $favorite = $input['favorite'];
            $favorite = is_bool($favorite) ? $favorite : in_array((string) $favorite, ['1', 'true', 'on'], true);
            $this->favorites->set($userId, $musicId, $favorite);
        }

        $updated = $this->library->findForUser($musicId, $userId);

        if ($updated === null) {
            throw new ApiException('No se pudo recuperar la canción actualizada.', 500);
        }

        return $updated;
    }

    /**
     * Guarda un video de YouTube en la biblioteca del usuario para que pueda
     * usarse como una canción más (playlists, favoritos e historial).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function saveYouTube(int $userId, array $input): array
    {
        $videoId = trim((string) ($input['youtubeId'] ?? $input['youtubeVideoId'] ?? ''));

        if (preg_match('/^[A-Za-z0-9_-]{5,64}$/', $videoId) !== 1) {
            throw new ApiException('El identificador del video de YouTube no es válido.', 422);
        }

        // El título llega desde el cliente: se recorta para no rechazar la
        // reproducción por un texto demasiado largo.
        $title = Validator::title(Utf8::truncate(trim((string) ($input['title'] ?? '')), 200) ?: 'Video de YouTube');
        $artist = Utf8::truncate(trim((string) ($input['artist'] ?? '')), 150) ?: 'YouTube';

        $duration = filter_var(
            $input['duration'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => 43200]]
        );
        $duration = $duration === false ? null : $duration;

        $current = $this->library->findYouTubeForUser($videoId, $userId);

        if ($current === null) {
            $musicId = $this->library->insertYouTubeMusic($userId, $title, $artist, $duration, $videoId);
        } else {
            $musicId = (int) $current['id'];
            // Si la primera vez no conocíamos la duración, la completamos.
            if ($duration !== null && $duration > 0 && (int) ($current['duration'] ?? 0) === 0) {
                $this->library->updateYouTubeDuration($musicId, $userId, $duration);
            }
        }

        $track = $this->library->findForUser($musicId, $userId);

        if ($track === null) {
            throw new ApiException('El video se guardó, pero no se pudo recuperar.', 500);
        }

        return $track;
    }

    public function delete(int $userId, int $musicId): void
    {
        if (!$this->library->deleteMusic($musicId, $userId)) {
            throw new ApiException('La canción no existe en tu biblioteca.', 404);
        }
    }

    /** @return array<string, mixed>|null */
    public function streamFile(int $userId, int $musicId): ?array
    {
        return $this->library->streamFile($musicId, $userId);
    }

    /** Nombre de archivo seguro: sin rutas, sin control y como máximo 255 caracteres. */
    private function safeFileName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $name);
        $name = trim($name);

        if ($name === '' || $name === '.' || $name === '..') {
            return 'audio';
        }

        if (Utf8::length($name) <= 255) {
            return $name;
        }

        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $suffix = $extension !== '' && strlen($extension) <= 10 ? '.' . $extension : '';

        return Utf8::truncate($name, 255 - strlen($suffix)) . $suffix;
    }

    private function tooLargeMessage(int $size): string
    {
        $limit = UploadLimits::maxBytes();
        $packet = UploadLimits::databasePacketBytes();
        $message = sprintf(
            'El archivo pesa %.1f MB y el servidor admite como máximo %.1f MB por canción.',
            $size / 1048576,
            $limit / 1048576
        );

        if ($packet > 0 && $packet <= $limit) {
            $message .= ' El límite lo impone max_allowed_packet de MySQL: configúralo en al menos 16M en my.ini/my.cnf y reinicia MySQL.';
        }

        return $message;
    }

    private function uploadError(int $code): string
    {
        switch ($code) {
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                return 'El archivo supera el límite configurado en el servidor.';
            case UPLOAD_ERR_PARTIAL:
                return 'La subida se interrumpió. Inténtalo de nuevo.';
            case UPLOAD_ERR_NO_FILE:
                return 'No seleccionaste ningún archivo.';
            case UPLOAD_ERR_NO_TMP_DIR:
            case UPLOAD_ERR_CANT_WRITE:
                return 'El servidor no pudo guardar el archivo temporal.';
            default:
                return 'No se pudo subir el archivo.';
        }
    }
}
