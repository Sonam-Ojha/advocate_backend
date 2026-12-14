<?php

namespace App\Services\Otp;

use App\Contracts\OtpSender;
use App\Enums\OtpPurpose;
use App\Enums\SmsDeliveryStatus;
use Illuminate\Support\Facades\Log;

/**
 * Development/test adapter: sends nothing. It writes a note to the
 * application log that a code was issued, never the code itself, the SMS
 * text or the full phone number. Locally the code is read from the sign-in
 * screen instead (AUTH_OTP_EXPOSE_TEST_CODE=true, local/testing only).
 * Refuses to run in production, so a misconfigured deployment can never
 * pretend to deliver codes.
 */
class LogOtpSender implements OtpSender
{
    public function send(string $phone, string $code, OtpPurpose $purpose, string $locale): OtpDeliveryResult
    {
        if (app()->isProduction()) {
            throw new OtpDeliveryException('The log OTP driver is for development only. Configure AUTH_OTP_DRIVER.', 'log_driver_in_production');
        }

        // Never the code, the message text (it contains the code) or the full number.
        Log::info('[OTP test adapter] Code issued; no SMS sent.', [
            'phone' => '••••'.substr($phone, -4),
            'purpose' => $purpose->value,
            'locale' => $locale,
        ]);

        // Nothing leaves the machine, so there is no provider id or cost.
        return new OtpDeliveryResult('log', SmsDeliveryStatus::Logged);
    }

    public function isTestAdapter(): bool
    {
        return true;
    }
}
