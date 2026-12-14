<?php

namespace App\Enums;

/** Status of an error group (Phase 19, D9). A resolved group that occurs again is open again (a regression). */
enum ErrorGroupStatus: string
{
    case Open = 'open';
    case Resolved = 'resolved';
    case Ignored = 'ignored';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
