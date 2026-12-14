<?php

namespace App\Enums;

/**
 * pending → queued (claimed by the scheduler) → sent, or skipped (no longer
 * due: hearing moved, held, cancelled or the recipient lost access),
 * cancelled (the plan changed before it was due) or failed (no channel took it).
 */
enum ReminderStatus: string
{
    case Pending = 'pending';
    case Queued = 'queued';
    case Sent = 'sent';
    case Skipped = 'skipped';
    case Cancelled = 'cancelled';
    case Failed = 'failed';

    /** A reminder that went out (or was attempted) is never planned again. */
    public function isFinal(): bool
    {
        return in_array($this, [self::Sent, self::Failed, self::Skipped], true);
    }
}
