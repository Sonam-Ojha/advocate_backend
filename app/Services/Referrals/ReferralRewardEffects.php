<?php

namespace App\Services\Referrals;

use App\Enums\AiAdjustmentPeriod;
use App\Enums\ReferralRewardType;
use App\Enums\SubscriptionStatus;
use App\Models\AiUsageAdjustment;
use App\Models\FeatureOverride;
use App\Models\ReferralReward;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Ai\AiUsage;
use App\Services\Billing\Subscriptions;
use App\Services\Features\FeatureControl;
use App\Services\Features\FeatureGate;
use Carbon\CarbonImmutable;

/**
 * What a reward does (Phase 17 D13), always through the owning module: extra days through Subscriptions::extend(), extra AI
 * requests as an AiUsageAdjustment for the current month, feature access as a time-limited user override through
 * FeatureControl, a discount coupon through ReferralCouponIssuer. Called only by ReferralRewards (inside its transaction).
 */
class ReferralRewardEffects
{
    /** Statuses whose period end can be moved (Subscriptions::extend brings grace / expired back). */
    private const EXTENDABLE = [SubscriptionStatus::Trial, SubscriptionStatus::Active, SubscriptionStatus::Grace, SubscriptionStatus::Expired];

    public function __construct(
        private readonly Subscriptions $subscriptions,
        private readonly AiUsage $aiUsage,
        private readonly FeatureControl $features,
        private readonly FeatureGate $gate,
        private readonly ReferralCouponIssuer $coupons,
    ) {}

    /**
     * @return array<string, mixed> what was applied (kept on the reward)
     *
     * @throws RewardNotApplicable
     */
    public function apply(ReferralReward $reward, User $user): array
    {
        $reason = 'Platform referral reward '.$reward->uuid;

        return match ($reward->type) {
            ReferralRewardType::ExtraDays => $this->extraDays($reward, $user, $reason),
            ReferralRewardType::ExtraAi => $this->extraAi($reward, $user, $reason),
            ReferralRewardType::FeatureAccess => $this->featureAccess($reward, $user),
            ReferralRewardType::DiscountCoupon => $this->coupons->issue($reward) ?? throw new RewardNotApplicable(ReferralCouponIssuer::UNAVAILABLE),
        };
    }

    /**
     * Takes back what a granted reward gave, where that is possible without touching other data. Extra days already added to
     * a subscription are not taken back (the period may have been paid for or renewed since); the result says so.
     *
     * @return array<string, mixed>
     */
    public function reverse(ReferralReward $reward, User $admin, string $reason): array
    {
        $applied = (array) ($reward->applied ?? []);

        switch ($reward->type) {
            case ReferralRewardType::ExtraAi:
                $n = AiUsageAdjustment::query()->where('uuid', $applied['adjustment'] ?? '')->whereNull('cancelled_at')->update([
                    'cancelled_at' => now(), 'cancelled_by' => $admin->id, 'cancel_reason' => mb_substr($reason, 0, 1000),
                ]);

                return ['reversed' => $n > 0];
            case ReferralRewardType::FeatureAccess:
                $override = FeatureOverride::query()->where('uuid', $applied['override'] ?? '')->first();
                if ($override === null || ! $this->features->isRewardOverride($override) || $override->expires_at === null) {
                    return ['reversed' => false];
                }
                $until = CarbonImmutable::instance($override->expires_at)->subDays($reward->value);
                $this->features->setRewardOverride($override->feature_key, $reward->user, $until, 'revoked: '.$reason, $admin);

                return ['reversed' => true];
            case ReferralRewardType::DiscountCoupon:
                return ['reversed' => $this->coupons->cancel($reward)];
            default:
                return ['reversed' => false];
        }
    }

    /** @return array<string, mixed> */
    private function extraDays(ReferralReward $reward, User $user, string $reason): array
    {
        $subscription = Subscription::query()->with('user')->where('user_id', $user->id)->lockForUpdate()->first();
        if ($subscription === null) {
            throw new RewardNotApplicable('no_subscription');
        }
        if (! in_array($subscription->status, self::EXTENDABLE, true)) {
            throw new RewardNotApplicable('subscription_not_extendable');
        }
        $before = $subscription->ends_at;
        $base = $before !== null && $before->isFuture() ? CarbonImmutable::instance($before) : CarbonImmutable::now();
        // No admin made this change: the beneficiary is recorded as the actor, with the reward named in the reason.
        $this->subscriptions->extend($subscription, $base->addDays($reward->value), $user, $reason);

        return ['previous_ends_at' => $before?->toIso8601String(), 'ends_at' => $subscription->ends_at?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    private function extraAi(ReferralReward $reward, User $user, string $reason): array
    {
        $month = $this->aiUsage->periodKeys()['month'];
        $row = AiUsageAdjustment::query()->create([
            'user_id' => $user->id,
            'period' => AiAdjustmentPeriod::Month,
            'period_key' => $month,
            'extra_requests' => $reward->value,
            'extra_tokens' => 0,
            'reason' => $reason,
            'created_by' => null,
        ]);

        return ['adjustment' => $row->uuid, 'month' => $month];
    }

    /** @return array<string, mixed> */
    private function featureAccess(ReferralReward $reward, User $user): array
    {
        $key = (string) $reward->feature_key;
        if (! $this->gate->controllable($key)) {
            throw new RewardNotApplicable('feature_unavailable');
        }
        $current = FeatureOverride::query()->where('feature_key', $key)->where('target_key', 'user:'.$user->id)->first();
        $base = $current !== null && $this->features->isRewardOverride($current) && $current->expires_at?->isFuture()
            ? CarbonImmutable::instance($current->expires_at) : CarbonImmutable::now();
        $override = $this->features->setRewardOverride($key, $user, $base->addDays($reward->value), $reward->uuid);
        if (! $override instanceof FeatureOverride) {
            throw new RewardNotApplicable('feature_override_exists');
        }

        return ['override' => $override->uuid, 'feature' => $key, 'until' => $override->expires_at?->toIso8601String()];
    }
}
