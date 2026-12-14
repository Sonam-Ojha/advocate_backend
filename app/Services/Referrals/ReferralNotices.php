<?php

namespace App\Services\Referrals;

use App\Enums\NotificationCategory;
use App\Models\ReferralReward;
use App\Services\Notifications\NotificationMessage;
use App\Services\Notifications\Notifier;

/** "Your referral reward was added" (Phase 17 D13): category `account_updates`, kinds `referrals.reward_<type>` (lang notifications). */
class ReferralNotices
{
    public function __construct(private readonly Notifier $notifier) {}

    public function rewardGranted(ReferralReward $reward): void
    {
        $this->notifier->send($reward->user, new NotificationMessage(
            NotificationCategory::AccountUpdates,
            'referrals.reward_'.$reward->type->value,
            ['count' => (string) $reward->value],
            "referral_reward:{$reward->id}:granted",
        ));
    }
}
