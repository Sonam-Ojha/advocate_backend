<?php

namespace App\Enums;

/** Colour theme a user picked (Phase 15, D1). "system" follows the device setting. */
enum ThemePreference: string
{
    case System = 'system';
    case Light = 'light';
    case Dark = 'dark';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $t) => $t->value, self::cases());
    }
}
