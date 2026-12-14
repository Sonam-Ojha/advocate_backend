<?php

namespace App\Enums;

/** Unit of a plan's period (Phase 17 D2): `duration_months` or `duration_days`. */
enum DurationUnit: string
{
    case Months = 'months';
    case Days = 'days';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
