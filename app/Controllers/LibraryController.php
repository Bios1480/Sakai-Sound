<?php
declare(strict_types=1);

namespace Sakai\Controllers;

use Sakai\Config\Database;
use Sakai\Helpers\Http;
use Sakai\Helpers\UploadLimits;
use Sakai\Helpers\Utf8;
use Sakai\Http\Api;
use Sakai\Http\ApiException;
use Sakai\Middleware\Auth;
use Sakai\Repositories\ArchivoRepository;
use Sakai\Repositories\UploadChunkRepository;
use Sakai\Services\LibraryService;

final class LibraryController
{
    private LibraryService $library;

    public function __construct(?LibraryService $library = null)
    {
        $this->library = $library ?? new LibraryService();
    }

    public function list(): void
    {
        $user = Api::requireUser();
        $userId = (int) $user['id'];
        $scope = trim((string) ($_GET['scope'] ?? 'library'));

        Api::success([
            'tracks' => $this->library->list($userId, $scope),
            'scope' => $scope,
            'limits' => [
                'maxUploadBytes' => UploadLimits::maxBytes(),
                'maxUploadMegabytes' => UploadLimits::maxMegabytes(),
                'requestBytes' => UploadLimits::requestBytes(),
                'requestMegabytes' => UploadLimits::requestMegabytes(),
                'chunkBytes' => UploadLimits::chunkBytes(),
                'chunkMegabytes' => UploadLimits::chunkMegabytes(),
            ],
        ]);
    }

    public function upload(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();

        // Cuando post_max_size se supera, PHP deja $_POST y $_FILES vacíos.
        $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($contentLength > 0 && $_POST === [] && $_FILES === []) {
            throw new ApiException(
                'El archivo supera el límite de ' . UploadLimits::requestMegabytes() . ' MB por petición.',
                413
            );
        }

        $file = $_FILES['audio'] ?? null;

        if (!is_array($file)) {
            throw new ApiException('Selecciona un archivo de audio.', 422);
        }

        $input = $_POST;
        $track = $this->library->upload((int) $user['id'], $file, $input);

        Api::success(['track' => $track], 'Canción subida y guardada en MySQL.', 201);
    }

    /**
     * Inicia una subida por fragmentos (necesaria en Vercel, donde cada
     * petición está limitada a 4.5 MB).
     */
    public function uploadInit(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();
        $input = Http::input();

        $fileName = Utf8::truncate(trim((string) ($input['fileName'] ?? '')), 255);
        $totalSize = Http::int($input, 'totalSize', 0);
        $totalChunks = Http::int($input, 'totalChunks', 0);

        if ($fileName === '') {
            throw new ApiException('Falta el nombre del archivo.', 422);
        }

        if ($totalSize === null || $totalSize < 1) {
            throw new ApiException('El tamaño del archivo no es válido.', 422);
        }

        if ($totalSize > UploadLimits::maxBytes()) {
            throw new ApiException(
                'El archivo supera el límite de ' . UploadLimits::maxMegabytes() . ' MB por canción.',
                413
            );
        }

        $chunkBytes = UploadLimits::chunkBytes();

        if ($chunkBytes < 1) {
            throw new ApiException('El servidor no tiene configurado un tamaño de fragmento válido.', 500);
        }

        $expectedChunks = (int) ceil($totalSize / $chunkBytes);

        if ($totalChunks !== $expectedChunks) {
            throw new ApiException(
                'El número de fragmentos no coincide con el tamaño del archivo. Vuelve a intentarlo.',
                422
            );
        }

        $repository = new UploadChunkRepository();
        $repository->ensureTable();
        $repository->gc();

        $uploadId = bin2hex(random_bytes(16));
        $repository->begin((int) $user['id'], $uploadId, $fileName, $totalSize, $totalChunks);

        Api::success([
            'uploadId' => $uploadId,
            'chunkBytes' => $chunkBytes,
            'totalChunks' => $totalChunks,
        ], 'Subida iniciada.');
    }

    /**
     * Guarda un fragmento concreto. El archivo llega como multipart para que
     * PHP lo trate como una subida normal y no se cargue el cuerpo en memoria.
     */
    public function uploadChunk(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();

        $userId = (int) $user['id'];
        $uploadId = trim((string) ($_POST['uploadId'] ?? ''));
        $index = (int) ($_POST['index'] ?? -1);
        $file = $_FILES['chunk'] ?? null;

        if (preg_match('/^[a-f0-9]{32}$/', $uploadId) !== 1) {
            throw new ApiException('La subida no es válida.', 422);
        }

        $repository = new UploadChunkRepository();
        $metadata = $repository->metadata($userId, $uploadId);

        if ($metadata === null) {
            throw new ApiException('La subida no existe o caducó. Vuelve a intentarlo.', 410);
        }

        $totalChunks = (int) $metadata['total_chunks'];

        if ($index < 0 || $index >= $totalChunks) {
            throw new ApiException('El fragmento no es válido.', 422);
        }

        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new ApiException('El fragmento no llegó al servidor.', 422);
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');

        if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
            throw new ApiException('El fragmento no llegó al servidor correctamente.', 400);
        }

        $chunkBytes = UploadLimits::chunkBytes();
        $size = (int) filesize($tmpPath);
        $totalSize = (int) $metadata['tamano_total'];
        $isLast = $index === $totalChunks - 1;
        $expectedSize = $isLast
            ? max(1, $totalSize - ($chunkBytes * ($totalChunks - 1)))
            : $chunkBytes;

        if ($size < 1 || $size > $chunkBytes || $size !== $expectedSize) {
            throw new ApiException('El fragmento tiene un tamaño inesperado. Vuelve a intentarlo.', 422);
        }

        $data = file_get_contents($tmpPath);

        if ($data === false) {
            throw new ApiException('No se pudo leer el fragmento.', 500);
        }

        $repository->save(
            $userId,
            $uploadId,
            $index,
            $data
        );

        Api::success(['index' => $index]);
    }

    /**
     * Reconstruye el archivo y reutiliza la validación/almacenamiento normal.
     */
    public function uploadComplete(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();
        $input = Http::input();

        $userId = (int) $user['id'];
        $uploadId = trim((string) ($input['uploadId'] ?? ''));

        if (preg_match('/^[a-f0-9]{32}$/', $uploadId) !== 1) {
            throw new ApiException('La subida no es válida.', 422);
        }

        $repository = new UploadChunkRepository();
        $metadata = $repository->metadata($userId, $uploadId);

        if ($metadata === null) {
            throw new ApiException('La subida no existe o caducó. Vuelve a intentarlo.', 410);
        }

        $totalChunks = (int) $metadata['total_chunks'];

        if (!$repository->hasAll($userId, $uploadId, $totalChunks)) {
            throw new ApiException('Faltan fragmentos por subir. Vuelve a intentarlo.', 409);
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'sakai-upload-');

        if ($tmpPath === false) {
            throw new ApiException('El servidor no pudo preparar el archivo temporal.', 500);
        }

        try {
            if (!$repository->assemble($userId, $uploadId, $totalChunks, $tmpPath)) {
                throw new ApiException('No se pudo reconstruir el archivo subido.', 500);
            }

            clearstatcache(true, $tmpPath);

            if ((int) filesize($tmpPath) !== (int) $metadata['tamano_total']) {
                throw new ApiException('El archivo reconstruido está incompleto. Vuelve a intentarlo.', 409);
            }

            $track = $this->library->uploadFromPath(
                $userId,
                $tmpPath,
                (string) $metadata['nombre_original'],
                $input
            );
        } finally {
            @unlink($tmpPath);
            $repository->delete($userId, $uploadId);
        }

        Api::success(['track' => $track], 'Canción subida y guardada en MySQL.', 201);
    }

    public function update(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();
        $input = Http::input();
        $id = Http::int($input, 'id', 0);

        if ($id === null || $id <= 0) {
            throw new ApiException('La canción no es válida.', 422);
        }

        $track = $this->library->update((int) $user['id'], $id, $input);

        Api::success(['track' => $track], 'Canción actualizada.');
    }

    /**
     * Guarda un video de YouTube como canción de la biblioteca del usuario.
     * Devuelve la canción con su id definitivo, listo para playlists,
     * favoritos e historial.
     */
    public function saveYouTube(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();
        $input = Http::input();

        $track = $this->library->saveYouTube((int) $user['id'], $input);

        Api::success(['track' => $track], 'Video guardado en tu biblioteca.');
    }

    public function delete(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();
        $input = Http::input();
        $id = Http::int($input, 'id', 0);

        if ($id === null || $id <= 0) {
            throw new ApiException('La canción no es válida.', 422);
        }

        $this->library->delete((int) $user['id'], $id);

        Api::success([], 'Canción eliminada.');
    }

    public function stream(): void
    {
        $user = Api::requireUser();
        $userId = (int) $user['id'];

        $id = (int) (Http::query('id', '0') ?? '0');

        if ($id <= 0) {
            throw new ApiException('La canción no es válida.', 422);
        }

        $file = $this->library->streamFile($userId, $id);

        if ($file === null) {
            throw new ApiException('El archivo no existe o no te pertenece.', 404);
        }

        $archivoId = (int) $file['archivo_id'];
        $size = (int) $file['tamano_bytes'];
        $mime = (string) $file['mime_type'];
        $repository = new ArchivoRepository(Database::connection());

        $range = $this->parseRange((string) ($_SERVER['HTTP_RANGE'] ?? ''), $size);
        $start = $range['start'];
        $end = $range['end'];
        $length = $end - $start + 1;

        if ($range['unsatisfiable']) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }

        if ($range['partial']) {
            http_response_code(206);
            header(sprintf('Content-Range: bytes %d-%d/%d', $start, $end, $size));
        } else {
            http_response_code(200);
        }

        header('Content-Type: ' . $mime);
        header('Accept-Ranges: bytes');
        header('Content-Length: ' . $length);
        header('Cache-Control: private, max-age=0, no-transform');
        header('Content-Disposition: inline; filename="' . rawurlencode((string) $file['nombre_original']) . '"');
        header('X-Content-Type-Options: nosniff');

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') {
            exit;
        }

        // Evita bloquear la sesión mientras se envía el audio.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $chunkSize = 512 * 1024;
        $offset = $start;

        while ($offset <= $end) {
            $read = min($chunkSize, $end - $offset + 1);
            $chunk = $repository->chunk($archivoId, $userId, $offset, $read);

            if ($chunk === '') {
                break;
            }

            echo $chunk;
            $offset += strlen($chunk);

            if (ob_get_level() > 0) {
                @ob_flush();
            }

            flush();

            if (connection_aborted()) {
                break;
            }
        }

        exit;
    }

    /** @return array{start:int,end:int,partial:bool,unsatisfiable:bool} */
    private function parseRange(string $header, int $size): array
    {
        if ($size <= 0) {
            return ['start' => 0, 'end' => 0, 'partial' => false, 'unsatisfiable' => true];
        }

        $header = trim($header);

        if ($header === '' || !preg_match('/^bytes=(\d*)-(\d*)$/', $header, $matches)) {
            return ['start' => 0, 'end' => $size - 1, 'partial' => false, 'unsatisfiable' => false];
        }

        $rawStart = $matches[1];
        $rawEnd = $matches[2];

        if ($rawStart === '' && $rawEnd === '') {
            return ['start' => 0, 'end' => $size - 1, 'partial' => false, 'unsatisfiable' => false];
        }

        if ($rawStart === '') {
            $suffix = (int) $rawEnd;
            $suffix = max(1, $suffix);
            $start = max(0, $size - $suffix);
            $end = $size - 1;
        } else {
            $start = (int) $rawStart;
            $end = $rawEnd === '' ? $size - 1 : min((int) $rawEnd, $size - 1);
        }

        if ($start >= $size || $start > $end) {
            return ['start' => 0, 'end' => 0, 'partial' => true, 'unsatisfiable' => true];
        }

        return ['start' => $start, 'end' => $end, 'partial' => true, 'unsatisfiable' => false];
    }
}
