<?php

namespace App\Enums;

/** A coupon use (Phase 17 D10): reserved with the payment, confirmed when it is paid, released when it is not. */
enum CouponRedemptionStatus: string
{
    case Reserved = 'reserved';
    case Confirmed = 'confirmed';
    case Released = 'released';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }
}
