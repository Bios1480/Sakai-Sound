<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

use Sakai\Controllers\AuthController;
use Sakai\Http\Api;

Api::handle('POST', static function (): void {
    (new AuthController())->register();
});
