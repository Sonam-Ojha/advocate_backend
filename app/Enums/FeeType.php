<?php

namespace App\Enums;

/** How a client fee is structured (Phase 13). The amounts are always the line items. */
enum FeeType: string
{
    case Fixed = 'fixed';
    case PerHearing = 'per_hearing';
    case Hourly = 'hourly';
    case Retainer = 'retainer';
    case Custom = 'custom';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
