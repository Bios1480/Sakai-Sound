<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/_init.php';

use Sakai\Http\Api;
use Sakai\Http\ApiException;
use Sakai\Helpers\Http;
use Sakai\Helpers\Utf8;
use Sakai\Services\LrclibService;
use Sakai\Middleware\ExternalApiRateLimit;

Api::handle('GET', static function (): void {
    ExternalApiRateLimit::assertAllowed('lrclib_search', 15, 60);
    $query = trim((string) (Http::query('q', '') ?? ''));
    if (Utf8::length($query) < 2 || Utf8::length($query) > 100) {
        throw new ApiException('Escribe entre 2 y 100 caracteres para buscar letras.', 422);
    }
    $limit = (int) (Http::query('limit', '8') ?? '8');
    Api::success(['items' => (new LrclibService())->search($query, $limit)]);
});
