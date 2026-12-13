<?php
declare(strict_types=1);

namespace Sakai\Services;

use Sakai\Http\ApiException;
use Sakai\Repositories\HistoryRepository;

final class HistoryService
{
    private HistoryRepository $history;

    public function __construct(?HistoryRepository $history = null)
    {
        $this->history = $history ?? new HistoryRepository();
    }

    /** @return list<array<string, mixed>> */
    public function list(int $userId, int $limit = 100): array
    {
        return $this->history->listForUser($userId, $limit);
    }

    public function start(int $userId, int $musicId, int $seconds = 0): int
    {
        if ($musicId <= 0) {
            throw new ApiException('La canción no es válida.', 422);
        }

        return $this->history->start($userId, $musicId, $seconds);
    }

    public function finish(int $userId, int $historyId, int $seconds): void
    {
        if ($historyId <= 0) {
            throw new ApiException('El evento de reproducción no es válido.', 422);
        }

        $this->history->finish($historyId, $userId, $seconds);
    }

    public function clear(int $userId): void
    {
        $this->history->clear($userId);
    }
}
