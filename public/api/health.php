<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';

use Sakai\Http\Api;
use Sakai\Config\Database;

Api::handle('GET', static function (): void {
    Database::connection()->query('SELECT 1')->fetchColumn();

    Api::success([
        'status' => 'ok',
        'database' => 'ok',
    ]);
});
