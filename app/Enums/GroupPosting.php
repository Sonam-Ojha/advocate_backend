<?php

namespace App\Enums;

/** Who may write in a group (Phase 14): announcement groups are admins only. */
enum GroupPosting: string
{
    case Everyone = 'everyone';
    case Admins = 'admins';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
