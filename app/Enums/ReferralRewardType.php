<?php

namespace App\Enums;

/** Non-cash platform referral rewards (Phase 17 D13). There is no cash, wallet or withdrawal. */
enum ReferralRewardType: string
{
    /** A single-use subscription coupon for the beneficiary (value = percent, or minor units when fixed). */
    case DiscountCoupon = 'discount_coupon';
    /** Days added to the current trial or paid period (value = days). */
    case ExtraDays = 'extra_days';
    /** Extra AI requests for the current month (value = requests). */
    case ExtraAi = 'extra_ai';
    /** A feature switched on for the beneficiary for a number of days (value = days). */
    case FeatureAccess = 'feature_access';

    /** Rewards that only make sense for an advocate (subscriptions and the AI assistant are advocate-only). */
    public function advocateOnly(): bool
    {
        return $this !== self::FeatureAccess;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
