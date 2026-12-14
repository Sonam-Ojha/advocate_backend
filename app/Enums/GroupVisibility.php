<?php

namespace App\Enums;

/** Who can find and join a group (Phase 14). */
enum GroupVisibility: string
{
    case PublicGroup = 'public';
    case PrivateGroup = 'private';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
