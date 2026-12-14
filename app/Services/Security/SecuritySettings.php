<?php

namespace App\Services\Security;

use App\Services\Platform\AppSettings;
use Throwable;

/**
 * Thresholds of the suspicious sign-in rules (Phase 19, D4): the app settings group `security` (edited in the console),
 * with `config('legalworkspace.security.*')` as the default when a key is missing or the settings cannot be read — the
 * alerts never fail because of a settings problem.
 */
class SecuritySettings
{
    public function __construct(private readonly AppSettings $settings) {}

    public function newDeviceDays(): int
    {
        return $this->int('new_device_days', 1, 3650);
    }

    public function failedAccountThreshold(): int
    {
        return $this->int('failed_account_threshold', 2, 1000);
    }

    public function failedWindowMinutes(): int
    {
        return $this->int('failed_window_minutes', 1, 1440);
    }

    public function failedNetworkThreshold(): int
    {
        return $this->int('failed_network_threshold', 2, 10000);
    }

    public function twoFactorFailureThreshold(): int
    {
        return $this->int('two_factor_failure_threshold', 2, 100);
    }

    private function int(string $key, int $min, int $max): int
    {
        $default = (int) config("legalworkspace.security.{$key}");
        try {
            $value = $this->settings->get("security.{$key}");
        } catch (Throwable) {
            $value = null;
        }
        $value = is_numeric($value) ? (int) $value : $default;

        return max($min, min($max, $value > 0 ? $value : $default));
    }
}
