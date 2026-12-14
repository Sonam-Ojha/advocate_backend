<?php

namespace App\Enums;

/** Text size a user picked (Phase 15; the web and app scales are in their font-size helpers). */
enum FontSizePreference: string
{
    case Small = 'small';
    case Default = 'default';
    case Large = 'large';
    case ExtraLarge = 'xlarge';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $f) => $f->value, self::cases());
    }
}
