<?php

namespace App\Enums;

/** Which purchases a coupon applies to (Phase 17 D10): any, an advocate's first paid purchase, or a renewal. */
enum CouponPurchaseType: string
{
    case Any = 'any';
    case FirstPurchase = 'first_purchase';
    case Renewal = 'renewal';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }
}
