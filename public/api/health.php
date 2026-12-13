<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';

use Sakai\Http\Api;

Api::handle('GET', static function (): void {
    Api::success(['status' => 'ok']);
});
