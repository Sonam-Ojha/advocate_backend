<?php

namespace App\Services\Notifications;

use App\Enums\DeliveryStatus;

/** What a channel driver did with one message. */
final class ChannelResult
{
    public function __construct(
        public readonly DeliveryStatus $status,
        public readonly ?string $errorCode = null,
        public readonly ?string $providerMessageId = null,
    ) {}

    public static function skipped(string $reason): self
    {
        return new self(DeliveryStatus::Skipped, $reason);
    }

    public static function failed(string $errorCode): self
    {
        return new self(DeliveryStatus::Failed, mb_substr($errorCode, 0, 60));
    }
}
