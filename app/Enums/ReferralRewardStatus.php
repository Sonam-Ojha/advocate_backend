<?php

namespace App\Enums;

enum ReferralRewardStatus: string
{
    case Pending = 'pending';
    case Granted = 'granted';
    case Expired = 'expired';
    case Revoked = 'revoked';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
