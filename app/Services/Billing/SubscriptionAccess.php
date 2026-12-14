<?php

namespace App\Services\Billing;

use App\Enums\AccessStatus;
use App\Enums\PlanFeature;
use App\Enums\PlanLimit;
use App\Enums\PlatformRole;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\ComplimentaryAccess;
use App\Models\Subscription;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * The single place that decides an advocate's access (Phase 11; Phase 17 D3–D7, docs/SUBSCRIPTION_MANAGEMENT.md).
 * Resolution order:
 *
 *  1. valid complimentary access → full; every feature and no limits, or (Phase 17 D5) the entitlements of the plan
 *     the grant names (its current terms);
 *  2. a suspended subscription (Super Admin) → read-only;
 *  3. a running paid period (active, or grace: ended less than the version's / platform's grace days ago) → the
 *     entitlements of the plan version the subscription bought (existing subscribers keep their terms);
 *  4. free launch mode (D4) → full, with the free-launch entitlements;
 *  5. a running trial → every feature (platform trial) or the trial plan's version entitlements;
 *  6. otherwise read-only: expired, cancelled (period ended after a cancellation), refunded, pending payment, or none
 *     (no subscription: a free trial starts once when enabled and allowed, D6).
 *
 * While enforcement is off the status is still reported, but nobody is read-only and nothing is gated. Nothing is
 * cached: every change takes effect on the very next request. The stored status is kept in step by
 * SubscriptionLifecycle and the hourly `legalworkspace:subscription-transitions`; access never waits for that job.
 * Only advocates have a subscription; for every other account `for()` returns null.
 */
class SubscriptionAccess
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly Subscriptions $subscriptions,
    ) {}

    public function applies(User $user): bool
    {
        return $user->hasRole(PlatformRole::Advocate->value);
    }

    /**
     * @param  bool  $startTrial  false when someone else (the Super Admin, the scheduler) looks at the
     *                            advocate: only the advocate's own activity starts their trial
     */
    public function for(User $user, bool $startTrial = true): ?AccessState
    {
        if (! $this->applies($user)) {
            return null;
        }

        $enforced = $this->settings->enforcement();
        $now = CarbonImmutable::now();
        $freeLaunch = $this->settings->freeLaunchActive($now);

        $subscription = Subscription::query()->with(['plan', 'planVersion', 'scheduledVersion.plan'])->where('user_id', $user->id)->first();
        $complimentary = ComplimentaryAccess::query()->with('plan')->where('user_id', $user->id)->current()
            ->orderByRaw('CASE WHEN expires_at IS NULL THEN 0 ELSE 1 END')->orderByDesc('expires_at')->first();

        // A trial is given once, when subscriptions are enforced and the advocate has nothing else (not during free launch).
        if ($startTrial && $subscription === null && $complimentary === null && $enforced && ! $freeLaunch && $this->settings->trialEnabled()) {
            $subscription = $this->subscriptions->startTrial($user);
        }

        $all = PlanFeature::values();
        $noLimits = array_fill_keys(PlanLimit::values(), null);
        $base = ['freeLaunch' => $freeLaunch ? ['paid_mode_starts_at' => $this->settings->paidModeStartsAt()?->toIso8601String()] : null];

        if ($complimentary !== null) {
            $terms = $complimentary->plan?->unsavedVersion();

            return new AccessState(
                $enforced, AccessStatus::Complimentary, false,
                $enforced && $terms !== null ? $terms->featureKeys() : $all,
                $enforced && $terms !== null ? $terms->limitValues() : $noLimits,
                $complimentary->plan ?? $subscription?->plan, $subscription, $complimentary,
                $complimentary->expires_at,
                null,
                $complimentary->expires_at ? $this->settings->daysUntil($complimentary->expires_at, $now) : null,
                version: $terms, freeLaunch: $base['freeLaunch'],
            );
        }

        $status = $subscription === null || $subscription->ends_at === null ? AccessStatus::None : null;
        $terms = $subscription?->terms();
        $endsAt = $subscription?->ends_at;
        $graceEndsAt = null;

        if ($status === null) {
            $isTrial = $subscription->status === SubscriptionStatus::Trial
                || ($subscription->status === SubscriptionStatus::Expired && $subscription->source === SubscriptionSource::Trial);
            $graceDays = $terms?->grace_days ?? $this->settings->graceDays();
            $graceEndsAt = $isTrial || $subscription->cancel_at_period_end ? null : $endsAt->copy()->addDays($graceDays);

            $status = match ($subscription->status) {
                SubscriptionStatus::Suspended => AccessStatus::Suspended,
                SubscriptionStatus::Cancelled => AccessStatus::Cancelled,
                SubscriptionStatus::Refunded => AccessStatus::Refunded,
                SubscriptionStatus::PendingPayment => AccessStatus::PendingPayment,
                default => match (true) {
                    $endsAt->gt($now) => $isTrial ? AccessStatus::Trial : AccessStatus::Active,
                    $subscription->cancel_at_period_end => AccessStatus::Cancelled,
                    $graceEndsAt !== null && $graceEndsAt->gt($now) => AccessStatus::Grace,
                    default => AccessStatus::Expired,
                },
            };
        }

        $paid = in_array($status, [AccessStatus::Active, AccessStatus::Grace], true);
        // Free launch gives full access to everyone without complimentary access or a running paid period (never to a suspended account).
        if ($freeLaunch && ! $paid && $status !== AccessStatus::Suspended) {
            $entitlements = $this->settings->freeLaunchEntitlements();
            $start = $this->settings->paidModeStartsAt();

            return new AccessState(
                $enforced, AccessStatus::FreeLaunch, false,
                $enforced ? $entitlements['features'] : $all,
                $enforced ? $entitlements['limits'] : $noLimits,
                null, $subscription, null,
                $start, null, $start !== null ? $this->settings->daysUntil($start, $now) : null,
                $start !== null && $this->settings->daysUntil($start, $now) <= max([0, ...$this->settings->paidModeNoticeDays()]),
                freeLaunch: $base['freeLaunch'],
            );
        }

        if ($status === AccessStatus::None) {
            return new AccessState($enforced, AccessStatus::None, $enforced, $enforced ? [] : $all, $noLimits, renewalDue: true,
                subscription: $subscription, freeLaunch: $base['freeLaunch']);
        }

        $readOnly = $enforced && ! $status->grantsAccess();
        $plan = $subscription->plan;
        $fromTerms = $terms !== null && in_array($status, [AccessStatus::Active, AccessStatus::Grace, AccessStatus::Trial], true);

        $features = match (true) {
            ! $enforced => $all,
            $readOnly => [],
            $fromTerms => $terms->featureKeys(),
            default => $all, // platform trial: every premium feature
        };
        $limits = $enforced && $fromTerms ? $terms->limitValues() : $noLimits;

        $daysLeft = match ($status) {
            AccessStatus::Grace => $this->settings->daysUntil($graceEndsAt, $now),
            AccessStatus::Trial, AccessStatus::Active => $this->settings->daysUntil($endsAt, $now),
            default => null,
        };
        $window = max([0, ...$this->settings->reminderDays()]);
        $renewalDue = ! $status->grantsAccess() || $status === AccessStatus::Grace
            || ($daysLeft !== null && $daysLeft <= $window && ! $subscription->cancel_at_period_end);

        return new AccessState(
            $enforced, $status, $readOnly, $features, $limits,
            $plan, $subscription, null, $endsAt, $graceEndsAt, $daysLeft, $renewalDue,
            version: $terms, freeLaunch: $base['freeLaunch'],
        );
    }
}
