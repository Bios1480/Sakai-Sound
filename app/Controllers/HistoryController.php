<?php
declare(strict_types=1);

namespace Sakai\Controllers;

use Sakai\Helpers\Http;
use Sakai\Http\Api;
use Sakai\Http\ApiException;
use Sakai\Services\HistoryService;

final class HistoryController
{
    private HistoryService $history;

    public function __construct(?HistoryService $history = null)
    {
        $this->history = $history ?? new HistoryService();
    }

    public function list(): void
    {
        $user = Api::requireUser();
        $limit = (int) (Http::query('limit', '100') ?? '100');

        Api::success(['history' => $this->history->list((int) $user['id'], $limit)]);
    }

    public function register(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();
        $input = Http::input();
        $musicId = Http::int($input, 'musicId', 0);
        $seconds = Http::int($input, 'seconds', 0);

        if ($musicId === null || $musicId <= 0) {
            throw new ApiException('La canción no es válida.', 422);
        }

        $id = $this->history->start((int) $user['id'], $musicId, (int) ($seconds ?? 0));

        Api::success(['historyId' => (string) $id], 'Reproducción registrada.', 201);
    }

    public function finish(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();
        $input = Http::input();
        $historyId = Http::int($input, 'historyId', 0);
        $seconds = Http::int($input, 'seconds', 0);

        if ($historyId === null || $historyId <= 0) {
            throw new ApiException('El evento de reproducción no es válido.', 422);
        }

        $this->history->finish((int) $user['id'], $historyId, (int) ($seconds ?? 0));

        Api::success([], 'Reproducción actualizada.');
    }

    public function clear(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();

        $this->history->clear((int) $user['id']);

        Api::success([], 'Historial eliminado.');
    }
}
