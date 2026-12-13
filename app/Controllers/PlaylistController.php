<?php
declare(strict_types=1);

namespace Sakai\Controllers;

use Sakai\Helpers\Http;
use Sakai\Http\Api;
use Sakai\Http\ApiException;
use Sakai\Services\PlaylistService;

final class PlaylistController
{
    private PlaylistService $playlists;

    public function __construct(?PlaylistService $playlists = null)
    {
        $this->playlists = $playlists ?? new PlaylistService();
    }

    public function list(): void
    {
        $user = Api::requireUser();

        Api::success(['playlists' => $this->playlists->list((int) $user['id'])]);
    }

    public function create(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();
        $input = Http::input();

        $playlist = $this->playlists->create(
            (int) $user['id'],
            Http::string($input, 'name', 150),
            Http::string($input, 'description', 2000),
            Http::bool($input, 'isPublic')
        );

        Api::success(['playlist' => $playlist], 'Playlist creada.', 201);
    }

    public function update(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();
        $input = Http::input();
        $id = Http::int($input, 'id', 0);

        if ($id === null || $id <= 0) {
            throw new ApiException('La playlist no es válida.', 422);
        }

        $playlist = $this->playlists->sync((int) $user['id'], $id, $input);

        Api::success(['playlist' => $playlist], 'Playlist actualizada.');
    }

    public function delete(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();
        $input = Http::input();
        $id = Http::int($input, 'id', 0);

        if ($id === null || $id <= 0) {
            throw new ApiException('La playlist no es válida.', 422);
        }

        $this->playlists->delete((int) $user['id'], $id);

        Api::success([], 'Playlist eliminada. Las canciones se conservaron.');
    }

    public function addTrack(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();
        $input = Http::input();
        $playlistId = Http::int($input, 'playlistId', 0);
        $musicId = Http::int($input, 'musicId', 0);

        if ($playlistId === null || $playlistId <= 0 || $musicId === null || $musicId <= 0) {
            throw new ApiException('La playlist o la canción no son válidas.', 422);
        }

        $this->playlists->addTrack((int) $user['id'], $playlistId, $musicId);

        Api::success([], 'Canción añadida a la playlist.');
    }

    public function removeTrack(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();
        $input = Http::input();
        $playlistId = Http::int($input, 'playlistId', 0);
        $musicId = Http::int($input, 'musicId', 0);

        if ($playlistId === null || $playlistId <= 0 || $musicId === null || $musicId <= 0) {
            throw new ApiException('La playlist o la canción no son válidas.', 422);
        }

        $this->playlists->removeTrack((int) $user['id'], $playlistId, $musicId);

        Api::success([], 'Canción retirada de la playlist.');
    }

    public function reorder(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();
        $input = Http::input();
        $playlistId = Http::int($input, 'id', 0);
        $songIds = $input['songIds'] ?? null;

        if ($playlistId === null || $playlistId <= 0) {
            throw new ApiException('La playlist no es válida.', 422);
        }

        if (!is_array($songIds)) {
            throw new ApiException('El orden de canciones no es válido.', 422);
        }

        $this->playlists->reorder((int) $user['id'], $playlistId, $songIds);

        Api::success([], 'Playlist reordenada.');
    }
}
