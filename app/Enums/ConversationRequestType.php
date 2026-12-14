<?php

namespace App\Enums;

/** A group invitation (admin asks a person) or join request (person asks the group), Phase 14. */
enum ConversationRequestType: string
{
    case Invite = 'invite';
    case Join = 'join';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
