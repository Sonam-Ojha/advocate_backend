<?php

namespace App\Enums;

/** State of a moderation appeal (Phase 16). */
enum AppealStatus: string
{
    case Pending = 'pending';
    case Upheld = 'upheld';
    case Overturned = 'overturned';
    case Withdrawn = 'withdrawn';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
