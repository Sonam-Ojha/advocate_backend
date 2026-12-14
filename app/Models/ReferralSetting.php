<?php

namespace App\Models;

use App\Enums\ReferralQualificationRule;
use App\Enums\ReferralRewardType;
use Illuminate\Database\Eloquent\Model;

/**
 * The platform referral program (Phase 17 D13): one row, read and written only through App\Services\Referrals\ReferralSettings.
 */
class ReferralSetting extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'referrer_reward_type' => ReferralRewardType::class,
            'referrer_reward_value' => 'integer',
            'referee_reward_type' => ReferralRewardType::class,
            'referee_reward_value' => 'integer',
            'qualification_rule' => ReferralQualificationRule::class,
            'qualification_min_cases' => 'integer',
            'eligible_referee_roles' => 'array',
            'reward_expiry_days' => 'integer',
            'max_rewards_per_referrer' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }
}
