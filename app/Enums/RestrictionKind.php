<?php

namespace App\Enums;

/** A moderation restriction (Phase 14): no community writing, no messaging outside existing chats, or account suspension. */
enum RestrictionKind: string
{
    case Community = 'community';
    case Messaging = 'messaging';
    case Suspension = 'suspension';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
