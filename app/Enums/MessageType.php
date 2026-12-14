<?php

namespace App\Enums;

/** Kind of message (Phase 14). */
enum MessageType: string
{
    case Text = 'text';
    case File = 'file';
    case Voice = 'voice';
    case System = 'system';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
