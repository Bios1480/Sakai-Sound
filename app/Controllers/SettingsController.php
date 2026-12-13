<?php
declare(strict_types=1);

namespace Sakai\Controllers;

use Sakai\Http\Api;
use Sakai\Services\SettingsService;

final class SettingsController
{
    private SettingsService $settings;

    public function __construct(?SettingsService $settings = null)
    {
        $this->settings = $settings ?? new SettingsService();
    }

    public function get(): void
    {
        $user = Api::requireUser();

        Api::success(['settings' => $this->settings->get((int) $user['id'])]);
    }

    public function save(): void
    {
        Api::verifyCsrf();
        $user = Api::requireUser();
        $input = Api::input();
        $settings = $input['settings'] ?? null;

        if (!is_array($settings)) {
            throw new \Sakai\Http\ApiException('Las preferencias no son válidas.', 422);
        }

        $this->settings->save((int) $user['id'], $settings);

        Api::success(['settings' => $this->settings->get((int) $user['id'])], 'Preferencias guardadas.');
    }
}
