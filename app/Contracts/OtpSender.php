<?php

namespace App\Contracts;

use App\Enums\OtpPurpose;
use App\Services\Otp\OtpDeliveryResult;

/**
 * Delivers a one-time password to a phone number (SMS, WhatsApp, ...).
 *
 * Implementations must never persist or log the code anywhere except the
 * development test adapter (LogOtpSender). They return what the provider
 * reported (message id, segments, actual cost when given) so OtpService can
 * record provider usage; a refused message is reported by throwing
 * App\Services\Otp\OtpDeliveryException (with the provider's error code).
 */
interface OtpSender
{
    public function send(string $phone, string $code, OtpPurpose $purpose, string $locale): OtpDeliveryResult;

    /** True only for the development/test adapter. */
    public function isTestAdapter(): bool;
}
