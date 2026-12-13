<?php
declare(strict_types=1);

namespace Sakai\Controllers;

use Sakai\Helpers\Http;
use Sakai\Http\Api;
use Sakai\Http\ApiException;
use Sakai\Repositories\FavoriteRepository;

final class FavoriteController
{
    private FavoriteRepository $favorites;

    public function __construct(?FavoriteRepository $favorites = null)
    {
        $this->favorites = $favorites ?? new FavoriteRepository();
    }

    public function list(): void
    {
        $user = Api::requireUser();

        Api::success(['ids' => $this->favorites->musicIds((int) $user['id'])]);
    }

    public function toggle(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();
        $input = Http::input();
        $musicId = Http::int($input, 'musicId', 0);

        if ($musicId === null || $musicId <= 0) {
            throw new ApiException('La canción no es válida.', 422);
        }

        $favorite = $this->favorites->toggle((int) $user['id'], $musicId);

        Api::success(
            ['favorite' => $favorite, 'musicId' => (string) $musicId],
            $favorite ? 'Canción añadida a favoritos.' : 'Canción retirada de favoritos.'
        );
    }
}
