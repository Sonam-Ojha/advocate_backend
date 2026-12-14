<?php

namespace App\Enums;

/** Where a security alert stands (Phase 19, D4): open → acknowledged → resolved (with who and a note). */
enum SecurityAlertStatus: string
{
    case Open = 'open';
    case Acknowledged = 'acknowledged';
    case Resolved = 'resolved';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
