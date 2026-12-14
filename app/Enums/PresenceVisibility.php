<?php

namespace App\Enums;

/** Who may see a person's online / last-seen status (Phase 14). */
enum PresenceVisibility: string
{
    case Everyone = 'everyone';
    case Contacts = 'contacts';
    case Nobody = 'nobody';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
