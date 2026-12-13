<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_init.php';

use Sakai\Controllers\PlaylistController;
use Sakai\Http\Api;

Api::handle('GET', static function (): void {
    (new PlaylistController())->list();
});
