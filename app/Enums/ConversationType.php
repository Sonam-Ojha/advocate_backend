<?php

namespace App\Enums;

/** Kind of conversation (Phase 14): two people, one case's thread, or a group. */
enum ConversationType: string
{
    case Direct = 'direct';
    case Case = 'case';
    case Group = 'group';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
