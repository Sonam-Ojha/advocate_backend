<?php

namespace App\Enums;

/**
 * pending: being handed to the channel; sent: the provider accepted it; logged: a development adapter wrote it to
 * the log instead of sending; delivered / failed: final provider state;
 * skipped: not attempted (no address, push token or email on the account).
 */
enum DeliveryStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Logged = 'logged';
    case Delivered = 'delivered';
    case Failed = 'failed';
    case Skipped = 'skipped';

    /** The channel took the message (or, for development adapters, logged it). */
    public function reached(): bool
    {
        return in_array($this, [self::Sent, self::Logged, self::Delivered], true);
    }
}
