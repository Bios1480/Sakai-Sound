<?php
declare(strict_types=1);

namespace Sakai\Services;

use Sakai\Helpers\Validator;
use Sakai\Http\ApiException;
use Sakai\Repositories\PlaylistRepository;

final class PlaylistService
{
    private PlaylistRepository $playlists;

    public function __construct(?PlaylistRepository $playlists = null)
    {
        $this->playlists = $playlists ?? new PlaylistRepository();
    }

    /** @return list<array<string, mixed>> */
    public function list(int $userId): array
    {
        return $this->playlists->listForUser($userId);
    }

    /** @return array<string, mixed> */
    public function create(int $userId, string $name, string $description = '', bool $isPublic = false): array
    {
        $name = $this->validateName($name);
        $id = $this->playlists->create($userId, $name, $description, $isPublic);
        $playlist = $this->playlists->findForUser($id, $userId);

        if ($playlist === null) {
            throw new ApiException('La playlist se creó, pero no se pudo recuperar.', 500);
        }

        return $playlist;
    }

    /** @return array<string, mixed> */
    public function sync(int $userId, int $playlistId, array $input): array
    {
        $current = $this->playlists->findForUser($playlistId, $userId);

        if ($current === null) {
            throw new ApiException('La playlist no existe o no te pertenece.', 404);
        }

        $name = $this->validateName((string) ($input['name'] ?? $current['name']));
        $description = trim((string) ($input['description'] ?? $current['description']));
        $songIds = array_key_exists('songIds', $input)
            ? Validator::idList($input['songIds'])
            : array_map('intval', (array) $current['songIds']);

        $this->playlists->sync($playlistId, $userId, $name, $description, $songIds);

        $updated = $this->playlists->findForUser($playlistId, $userId);

        if ($updated === null) {
            throw new ApiException('No se pudo recuperar la playlist actualizada.', 500);
        }

        return $updated;
    }

    public function delete(int $userId, int $playlistId): void
    {
        if (!$this->playlists->delete($playlistId, $userId)) {
            throw new ApiException('La playlist no existe o no te pertenece.', 404);
        }
    }

    public function addTrack(int $userId, int $playlistId, int $musicId): void
    {
        $this->playlists->addTrack($playlistId, $userId, $musicId);
    }

    public function removeTrack(int $userId, int $playlistId, int $musicId): void
    {
        if (!$this->playlists->removeTrack($playlistId, $userId, $musicId)) {
            throw new ApiException('La canción no estaba en la playlist.', 404);
        }
    }

    /** @param list<int|string> $songIds */
    public function reorder(int $userId, int $playlistId, array $songIds): void
    {
        $this->playlists->reorder($playlistId, $userId, $songIds);
    }

    private function validateName(string $name): string
    {
        $name = trim($name);

        if ($name === '') {
            throw new ApiException('El nombre de la playlist no puede estar vacío.', 422);
        }

        if (\Sakai\Helpers\Utf8::length($name) > 150) {
            throw new ApiException('El nombre de la playlist es demasiado largo.', 422);
        }

        return $name;
    }
}
