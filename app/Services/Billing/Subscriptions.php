<?php

namespace App\Services\Billing;

use App\Enums\BillingAuditType;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\TrialClaim;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Every change to an advocate's subscription row (Phase 11; Phase 17 D1, D6, D7): the one free trial, activation or
 * renewal (after a verified payment, a free plan, or manually by the Super Admin) and manual extension. Status changes
 * go through SubscriptionLifecycle (allowed transitions + history); each change is also written to the billing audit
 * log. Nothing here touches practice data.
 */
class Subscriptions
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly BillingAuditLog $audit,
        private readonly BillingNotices $notices,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly Trials $trials,
    ) {}

    /**
     * Starts the free trial for an advocate who has no subscription row yet: the platform trial (every feature, no
     * limits) or, with $plan, that plan's trial (its current version's entitlements, its trial length). Returns null
     * when the advocate may not have a trial (one per account and per verified phone number, D6).
     */
    public function startTrial(User $user, ?SubscriptionPlan $plan = null, ?User $actor = null): ?Subscription
    {
        if ($this->trials->refusal($user, $plan) !== null) {
            return null;
        }
        $now = CarbonImmutable::now();
        $days = $this->trials->lengthFor($plan);
        $version = $plan?->currentVersion();

        try {
            $subscription = DB::transaction(function () use ($user, $plan, $version, $now, $days, $actor) {
                TrialClaim::query()->create([
                    'user_id' => $user->id,
                    'phone_hash' => $this->trials->verifiedPhoneHash($user),
                    'subscription_plan_id' => $plan?->id,
                    'claimed_at' => $now,
                ]);

                return $this->lifecycle->transition(new Subscription(['user_id' => $user->id]), SubscriptionStatus::Trial, SubscriptionLifecycle::TRIAL_STARTED, $actor, [
                    'subscription_plan_id' => $plan?->id,
                    'plan_version_id' => $version?->id,
                    'source' => SubscriptionSource::Trial,
                    'started_at' => $now,
                    'current_period_start' => $now,
                    'ends_at' => $now->addDays($days),
                    'trial_started_at' => $now,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // Two requests at once (the other one created it), or the phone number already had its trial.
            return Subscription::query()->with(['plan', 'planVersion', 'scheduledVersion.plan'])->where('user_id', $user->id)->first();
        }

        $this->audit->record(BillingAuditType::TrialStarted, $user, $actor, array_filter([
            'days' => $days,
            'plan' => $plan?->code,
            'ends_at' => $subscription->ends_at->toIso8601String(),
        ], fn ($v) => $v !== null));

        return $subscription->setRelation('plan', $plan)->setRelation('planVersion', $version)->setRelation('scheduledVersion', null);
    }

    /**
     * Starts or renews a paid period (the single activation path; group B calls it after a verified payment). A
     * renewal made while the current paid period is still running is added after it; otherwise the new period starts
     * now (so access returns immediately). `$immediate` (an upgrade) replaces the running period from now. `$version`
     * defaults to the plan's current version; existing subscribers keep theirs until they renew or change plan.
     */
    public function activate(
        User $user,
        SubscriptionPlan $plan,
        SubscriptionSource $source,
        ?User $actor = null,
        ?CarbonInterface $endsAt = null,
        ?string $reason = null,
        ?Payment $payment = null,
        ?SubscriptionPlanVersion $version = null,
        bool $immediate = false,
        ?string $eventReason = null,
    ): Subscription {
        $version ??= $plan->currentVersion($actor);
        $now = CarbonImmutable::now();
        $subscription = Subscription::query()->where('user_id', $user->id)->lockForUpdate()->first()
            ?? new Subscription(['user_id' => $user->id]);
        if ($subscription->status === SubscriptionStatus::Suspended) {
            throw new SubscriptionTransitionException(SubscriptionStatus::Suspended->value, SubscriptionStatus::Active->value, 'subscription_suspended');
        }

        $running = $subscription->exists
            && $subscription->status === SubscriptionStatus::Active
            && $subscription->ends_at?->gt($now);
        $append = $running && ! $immediate;
        $base = $append ? CarbonImmutable::instance($subscription->ends_at) : $now;
        $previousEnd = $subscription->ends_at?->toIso8601String();
        $previousVersion = $subscription->plan_version_id;

        $eventReason ??= match (true) {
            $immediate && $running => SubscriptionLifecycle::UPGRADED,
            $running || ($subscription->exists && $subscription->status === SubscriptionStatus::Grace) => SubscriptionLifecycle::RENEWED,
            default => SubscriptionLifecycle::ACTIVATED,
        };

        $this->lifecycle->transition($subscription, SubscriptionStatus::Active, $eventReason, $actor ?? ($payment !== null ? $user : null), [
            'subscription_plan_id' => $plan->id,
            'plan_version_id' => $version->id,
            'source' => $source,
            'started_at' => $subscription->status === SubscriptionStatus::Active ? ($subscription->started_at ?? $now) : $now,
            'current_period_start' => $base,
            'ends_at' => $endsAt !== null ? CarbonImmutable::instance($endsAt)->utc() : $version->periodEnd($base),
            // A new period clears a scheduled change and a cancellation.
            'scheduled_plan_version_id' => null,
            'scheduled_change_at' => null,
            'cancel_at_period_end' => false,
            'cancel_requested_at' => null,
            'cancelled_at' => null,
        ]);

        $this->audit->record(BillingAuditType::SubscriptionActivated, $user, $actor, array_filter([
            'plan' => $plan->code,
            'plan_version' => $version->version,
            'source' => $source->value,
            'renewal' => $running,
            'immediate' => $immediate ?: null,
            'previous_version' => $previousVersion !== null && $previousVersion !== $version->id ? $previousVersion : null,
            'previous_ends_at' => $previousEnd,
            'period_start' => $base->toIso8601String(),
            'ends_at' => $subscription->ends_at->toIso8601String(),
            'payment' => $payment?->uuid,
            'reason' => $reason,
        ], fn ($value) => $value !== null));

        $this->notices->send($user, 'activated', [
            'plan' => $plan->localizedName($user->preferredLocale()),
            'date' => $this->settings->displayDate($subscription->ends_at),
        ], "subscription:{$subscription->id}:activated:{$subscription->ends_at->timestamp}");

        return $subscription->setRelation('plan', $plan)->setRelation('planVersion', $version);
    }

    /**
     * Moves the end of the current trial or paid period to a later date (Super Admin). A period that had already
     * ended comes back (grace / expired → active), recorded as a lifecycle transition.
     */
    public function extend(Subscription $subscription, CarbonInterface $endsAt, User $actor, string $reason): Subscription
    {
        $previous = $subscription->ends_at;
        $until = CarbonImmutable::instance($endsAt)->utc();
        $attributes = ['ends_at' => $until];

        if (in_array($subscription->status, [SubscriptionStatus::Grace, SubscriptionStatus::Expired], true) && $until->isFuture()) {
            $to = $subscription->trial_started_at !== null && $subscription->source === SubscriptionSource::Trial
                ? SubscriptionStatus::Trial : SubscriptionStatus::Active;
            $this->lifecycle->transition($subscription, $to, SubscriptionLifecycle::EXTENDED, $actor, $attributes);
        } else {
            $this->lifecycle->note($subscription, SubscriptionLifecycle::EXTENDED, $actor, $attributes);
        }

        $this->audit->record(BillingAuditType::SubscriptionExtended, $subscription->user, $actor, [
            'previous_ends_at' => $previous?->toIso8601String(),
            'ends_at' => $subscription->ends_at->toIso8601String(),
            'reason' => $reason,
        ]);

        $this->notices->send($subscription->user, 'extended', [
            'date' => $this->settings->displayDate($subscription->ends_at),
        ], "subscription:{$subscription->id}:extended:{$subscription->ends_at->timestamp}");

        return $subscription;
    }
}
