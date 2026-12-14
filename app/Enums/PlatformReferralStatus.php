<?php

namespace App\Enums;

/** A platform growth referral (Phase 17 D13); not the Phase 13 case referral (ReferralStatus). */
enum PlatformReferralStatus: string
{
    case Registered = 'registered';
    case Qualified = 'qualified';
    case Rewarded = 'rewarded';
    case Rejected = 'rejected';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
