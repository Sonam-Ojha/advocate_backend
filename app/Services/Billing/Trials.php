<?php

namespace App\Services\Billing;

use App\Enums\BillingAuditType;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\TrialClaim;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Free trial rules (Phase 17 D6): the platform trial switch and length, per-plan eligibility and length, one trial per
 * account and one per verified phone number (`trial_claims`, SHA-256 of the normalised number; the number is never
 * stored), and the Super Admin's trial extension. Nothing is ever charged when a trial ends: the advocate chooses a plan.
 */
class Trials
{
    public const REFUSED_DISABLED = 'trial_disabled';

    public const REFUSED_USED = 'trial_used';

    public const REFUSED_PHONE = 'trial_phone_used';

    public const REFUSED_PLAN = 'plan_not_trial_eligible';

    public const REFUSED_SUBSCRIBED = 'already_subscribed';

    public function __construct(
        private readonly BillingSettings $settings,
        private readonly BillingAuditLog $audit,
        private readonly BillingNotices $notices,
        private readonly SubscriptionLifecycle $lifecycle,
    ) {}

    /** Why the advocate may not start this trial now, or null when they may. */
    public function refusal(User $user, ?SubscriptionPlan $plan = null): ?string
    {
        if (! $this->settings->trialSwitchOn()) {
            return self::REFUSED_DISABLED;
        }
        if ($plan !== null && (! $plan->trial_eligible || ! $plan->isAvailableNow() || $this->lengthFor($plan) < 1)) {
            return self::REFUSED_PLAN;
        }
        if ($plan === null && $this->lengthFor(null) < 1) {
            return self::REFUSED_DISABLED;
        }
        if (Subscription::query()->where('user_id', $user->id)->exists()) {
            $hadTrial = Subscription::query()->where('user_id', $user->id)->whereNotNull('trial_started_at')->exists();

            return $hadTrial ? self::REFUSED_USED : self::REFUSED_SUBSCRIBED;
        }
        if (TrialClaim::query()->where('user_id', $user->id)->exists()) {
            return self::REFUSED_USED;
        }
        $hash = $this->verifiedPhoneHash($user);
        if ($hash !== null && TrialClaim::query()->where('phone_hash', $hash)->exists()) {
            return self::REFUSED_PHONE;
        }

        return null;
    }

    public function lengthFor(?SubscriptionPlan $plan): int
    {
        return max(0, (int) ($plan?->trial_days ?? $this->settings->trialDays()));
    }

    /** Digits only, with the country code (a ten-digit Indian number gets 91). */
    public static function normalisePhone(string $phone): string
    {
        $digits = (string) preg_replace('/\D/', '', $phone);

        return strlen($digits) === 10 ? '91'.$digits : ltrim($digits, '0');
    }

    public static function phoneHash(string $phone): string
    {
        return hash('sha256', self::normalisePhone($phone));
    }

    /** Hash of the account's phone number when it is verified; an unverified number is not counted. */
    public function verifiedPhoneHash(User $user): ?string
    {
        return $user->phone !== null && $user->phone !== '' && $user->phone_verified_at !== null ? self::phoneHash($user->phone) : null;
    }

    /**
     * Super Admin: moves the end of a trial to a later day. An ended trial comes back (expired → trial). Only for a
     * trial row (never turns a paid period into a trial).
     */
    public function extend(Subscription $subscription, CarbonInterface $endsAt, User $actor, string $reason): Subscription
    {
        $isTrial = $subscription->status === SubscriptionStatus::Trial
            || ($subscription->status === SubscriptionStatus::Expired && $subscription->source === SubscriptionSource::Trial);
        if (! $isTrial) {
            throw new SubscriptionTransitionException($subscription->status->value, SubscriptionStatus::Trial->value, 'not_a_trial');
        }

        $previous = $subscription->ends_at;
        $attributes = ['ends_at' => CarbonImmutable::instance($endsAt)->utc()];
        $subscription->status === SubscriptionStatus::Trial
            ? $this->lifecycle->note($subscription, SubscriptionLifecycle::TRIAL_EXTENDED, $actor, $attributes)
            : $this->lifecycle->transition($subscription, SubscriptionStatus::Trial, SubscriptionLifecycle::TRIAL_EXTENDED, $actor, $attributes);

        $this->audit->record(BillingAuditType::TrialExtended, $subscription->user, $actor, [
            'previous_ends_at' => $previous?->toIso8601String(),
            'ends_at' => $subscription->ends_at->toIso8601String(),
            'reason' => $reason,
        ]);
        $this->notices->send($subscription->user, 'trial_extended', [
            'date' => $this->settings->displayDate($subscription->ends_at),
        ], "subscription:{$subscription->id}:trial-extended:{$subscription->ends_at->timestamp}");

        return $subscription;
    }
}
