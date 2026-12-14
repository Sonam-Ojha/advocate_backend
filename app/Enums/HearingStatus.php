<?php

namespace App\Enums;

/**
 * A hearing is scheduled until its outcome is recorded: held, adjourned
 * (usually to a next date, which becomes a new linked hearing) or cancelled.
 */
enum HearingStatus: string
{
    case Scheduled = 'scheduled';
    case Held = 'held';
    case Adjourned = 'adjourned';
    case Cancelled = 'cancelled';

    /** Outcomes an advocate can record on a scheduled hearing. */
    public static function outcomes(): array
    {
        return [self::Held, self::Adjourned, self::Cancelled];
    }
}
