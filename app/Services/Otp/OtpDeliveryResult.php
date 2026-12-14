<?php

namespace App\Services\Otp;

use App\Enums\SmsDeliveryStatus;

/**
 * What an OtpSender reports about one message: recorded in `sms_deliveries`
 * for provider usage and cost analytics. Never contains the code or the text.
 *
 * `costAmount` is the provider's actual charge when its response includes one;
 * leave it null otherwise (costs are never estimated).
 */
final readonly class OtpDeliveryResult
{
    public function __construct(
        public string $provider,
        public SmsDeliveryStatus $status,
        public ?string $providerMessageId = null,
        public ?int $segments = null,
        public ?string $costAmount = null,
        public ?string $costCurrency = null,
        public ?string $errorCode = null,
    ) {}
}
