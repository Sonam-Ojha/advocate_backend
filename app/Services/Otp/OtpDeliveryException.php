<?php

namespace App\Services\Otp;

use RuntimeException;
use Throwable;

/**
 * An OTP could not be handed to the provider. `errorCode` is the provider's
 * code (or a short internal one) and is recorded in `sms_deliveries`.
 */
class OtpDeliveryException extends RuntimeException
{
    public function __construct(string $message = '', public readonly ?string $errorCode = null, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
