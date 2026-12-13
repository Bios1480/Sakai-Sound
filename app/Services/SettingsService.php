<?php
declare(strict_types=1);

namespace Sakai\Services;

use Sakai\Http\ApiException;
use Sakai\Repositories\SettingsRepository;

final class SettingsService
{
    private SettingsRepository $settings;

    public function __construct(?SettingsRepository $settings = null)
    {
        $this->settings = $settings ?? new SettingsRepository();
    }

    /** @return array<string, mixed> */
    public function get(int $userId): array
    {
        return $this->settings->get($userId);
    }

    /** @param array<string, mixed> $settings */
    public function save(int $userId, array $settings): void
    {
        $this->validate($settings);
        $this->settings->save($userId, $settings);
    }

    public function clear(int $userId): void
    {
        $this->settings->clear($userId);
    }

    /** @param array<string, mixed> $settings */
    private function validate(array $settings): void
    {
        if (count($settings) > 200) {
            throw new ApiException('Hay demasiadas preferencias.', 422);
        }

        $this->walk($settings, 0);
    }

    /**
     * @param mixed $value
     */
    private function walk($value, int $depth): void
    {
        if ($depth > 6) {
            throw new ApiException('La estructura de preferencias es demasiado profunda.', 422);
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_string($key) && \Sakai\Helpers\Utf8::length($key) > 100) {
                    throw new ApiException('Una clave de preferencia es demasiado larga.', 422);
                }

                $this->walk($item, $depth + 1);
            }

            return;
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return;
        }

        if (is_string($value) && \Sakai\Helpers\Utf8::length($value) <= 4096) {
            return;
        }

        throw new ApiException('Una preferencia contiene un valor no válido.', 422);
    }
}
