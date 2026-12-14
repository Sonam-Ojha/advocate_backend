<?php

namespace App\Enums;

/** Suspicious sign-in rules (Phase 19, D4). Thresholds live in the app settings group `security`. */
enum SecurityAlertRule: string
{
    /** A successful sign-in from a device and network not seen for the account in `security.new_device_days`. */
    case NewDevice = 'new_device';
    /** `security.failed_account_threshold` failed sign-ins for one account in `security.failed_window_minutes`. */
    case FailedAttemptsAccount = 'failed_attempts_account';
    /** `security.failed_network_threshold` failed sign-ins from one network across several accounts (admins only). */
    case FailedAttemptsNetwork = 'failed_attempts_network';
    /** A console sign-in from a new device. */
    case AdminNewDevice = 'admin_new_device';
    /** `security.two_factor_failure_threshold` wrong two-factor codes in a row. */
    case AdminTwoFactorFailures = 'admin_two_factor_failures';

    public function severity(): SecurityAlertSeverity
    {
        return match ($this) {
            self::NewDevice, self::FailedAttemptsAccount => SecurityAlertSeverity::Medium,
            self::FailedAttemptsNetwork, self::AdminNewDevice, self::AdminTwoFactorFailures => SecurityAlertSeverity::High,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
