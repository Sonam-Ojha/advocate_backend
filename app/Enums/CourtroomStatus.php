<?php

namespace App\Enums;

/** What a court room is doing right now, as reported to the live board. */
enum CourtroomStatus: string
{
    /** An item is being heard (item number and / or case reference given). */
    case InProgress = 'in_progress';
    /** The court is on a break (lunch, short recess). */
    case OnBreak = 'break';
    /** The court has risen for the day. */
    case Risen = 'risen';
    /** The court is not sitting today. */
    case NotSitting = 'not_sitting';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
