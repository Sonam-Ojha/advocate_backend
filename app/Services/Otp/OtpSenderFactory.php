<?php

namespace App\Services\Otp;

use App\Contracts\OtpSender;

/**
 * Resolves the configured OTP delivery driver (`legalworkspace.auth.otp.driver`).
 *
 * Only the development adapter exists until an SMS/WhatsApp provider is
 * approved. To add one: implement App\Contracts\OtpSender (credentials from
 * config/services.php ← .env), register it in DRIVERS and set AUTH_OTP_DRIVER.
 */
class OtpSenderFactory
{
    /** @var array<string, class-string<OtpSender>> */
    public const DRIVERS = [
        'log' => LogOtpSender::class,
    ];

    public static function make(string $driver): OtpSender
    {
        $class = self::DRIVERS[$driver] ?? null;

        if ($class === null) {
            throw new OtpDeliveryException("OTP driver [{$driver}] is not available. Supported: ".implode(', ', array_keys(self::DRIVERS)).'.');
        }

        return app($class);
    }
}
