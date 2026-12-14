<?php

namespace App\Enums;

/** Coupon discount kind (Phase 17 D10). */
enum CouponType: string
{
    case Percent = 'percent';
    case Fixed = 'fixed';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }
}
