<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

use Sakai\Http\Api;
use Sakai\Http\ApiException;
use Sakai\Helpers\Http;
use Sakai\Helpers\Utf8;
use Sakai\Services\YouTubeService;
use Sakai\Middleware\ExternalApiRateLimit;

Api::handle('GET', static function (): void {
    ExternalApiRateLimit::assertAllowed('youtube');
    $query = trim((string) (Http::query('q', '') ?? ''));
    if (Utf8::length($query) < 2) {
        throw new ApiException('Escribe al menos 2 caracteres para buscar.', 422);
    }
    if (Utf8::length($query) > 100) {
        throw new ApiException('La búsqueda no puede superar los 100 caracteres.', 422);
    }
    $limit = (int) (Http::query('limit', '15') ?? '15');
    $pageToken = Http::query('pageToken');
    Api::success((new YouTubeService())->search($query, $limit, $pageToken));
});
