<?php

namespace App\Enums;

/** State of one SMS in `sms_deliveries`. */
enum SmsDeliveryStatus: string
{
    /** Development test adapter: written to the log, nothing was sent. */
    case Logged = 'logged';
    /** Accepted by the provider. */
    case Sent = 'sent';
    /** Delivery confirmed by the provider's report. */
    case Delivered = 'delivered';
    /** The provider refused it, or reported it undeliverable. */
    case Failed = 'failed';

    /** Counts as an SMS that left the platform (provider usage). */
    public function reachedProvider(): bool
    {
        return $this === self::Sent || $this === self::Delivered;
    }
}
