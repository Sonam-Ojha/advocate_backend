<?php

namespace App\Enums;

/** A member's role in a conversation (Phase 14); direct and case conversations use member only. */
enum ConversationRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Member = 'member';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
