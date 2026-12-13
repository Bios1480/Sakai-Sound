<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/_init.php';

use Sakai\Http\Api;
use Sakai\Http\ApiException;
use Sakai\Helpers\Http;
use Sakai\Services\LrclibService;
use Sakai\Middleware\ExternalApiRateLimit;

Api::handle('GET', static function (): void {
    ExternalApiRateLimit::assertAllowed('lrclib_lyrics', 30, 60);
    $trackId = (int) (Http::query('track_id', '0') ?? '0');
    if ($trackId < 1) throw new ApiException('El identificador de canción no es válido.', 422);
    Api::success((new LrclibService())->lyrics($trackId));
});
