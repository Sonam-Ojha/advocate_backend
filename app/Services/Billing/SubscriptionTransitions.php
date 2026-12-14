<?php

namespace App\Services\Billing;

use App\Enums\BillingAuditType;
use App\Enums\PlatformRole;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\BillingSetting;
use App\Models\ComplimentaryAccess;
use App\Models\Subscription;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Time-based subscription changes (Phase 17 D4, D7), run hourly by `legalworkspace:subscription-transitions`. Writes
 * what the dates already mean (SubscriptionAccess never waits for it), so reports and every client agree:
 *
 *  - a paid period that ended: cancelled (cancellation requested), otherwise its scheduled plan change is applied
 *    (a free target starts a new free period; a paid target becomes the plan to renew — nothing is charged) and the
 *    subscription moves to grace (or expired when there are no grace days);
 *  - a grace period that ended → expired; a trial that ended → expired (cancelled when cancelled);
 *  - free launch: advance notices before the paid-mode start (stable event keys), and at the start free launch is
 *    switched off (nobody is charged; complimentary access and paid periods are untouched).
 *
 * Safe to run again: each step only matches rows still in the earlier status, and notices have stable event keys.
 */
class SubscriptionTransitions
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly Subscriptions $subscriptions,
        private readonly BillingAuditLog $audit,
        private readonly BillingNotices $notices,
    ) {}

    /** @return array{cancelled: int, changed: int, grace: int, expired: int, notices: int, paid_mode_started: bool} */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $done = ['cancelled' => 0, 'changed' => 0, 'grace' => 0, 'expired' => 0, 'notices' => 0, 'paid_mode_started' => false];

        // Paid periods that ended.
        Subscription::query()->with(['plan', 'planVersion', 'scheduledVersion.plan', 'user'])
            ->where('status', SubscriptionStatus::Active->value)->where('ends_at', '<=', $now)
            ->chunkById(200, function ($rows) use (&$done, $now) {
                foreach ($rows as $subscription) {
                    $this->endPaidPeriod($subscription, $now, $done);
                }
            });

        // Grace periods that ended.
        Subscription::query()->with(['plan', 'planVersion'])->where('status', SubscriptionStatus::Grace->value)
            ->chunkById(200, function ($rows) use (&$done, $now) {
                foreach ($rows as $subscription) {
                    if ($subscription->ends_at->copy()->addDays($this->graceDays($subscription))->lte($now)) {
                        $this->lifecycle->transition($subscription, SubscriptionStatus::Expired, SubscriptionLifecycle::GRACE_ENDED);
                        $done['expired']++;
                    }
                }
            });

        // Trials that ended.
        Subscription::query()->where('status', SubscriptionStatus::Trial->value)->where('ends_at', '<=', $now)
            ->chunkById(200, function ($rows) use (&$done, $now) {
                foreach ($rows as $subscription) {
                    if ($subscription->cancel_at_period_end) {
                        $this->lifecycle->transition($subscription, SubscriptionStatus::Cancelled, SubscriptionLifecycle::CANCELLED_AT_PERIOD_END, null, ['cancelled_at' => $now]);
                        $done['cancelled']++;
                    } else {
                        $this->lifecycle->transition($subscription, SubscriptionStatus::Expired, SubscriptionLifecycle::TRIAL_ENDED);
                        $done['expired']++;
                    }
                }
            });

        $this->freeLaunch($now, $done);

        return $done;
    }

    /** @param  array<string, int|bool>  $done */
    private function endPaidPeriod(Subscription $subscription, CarbonImmutable $now, array &$done): void
    {
        if ($subscription->cancel_at_period_end) {
            $this->lifecycle->transition($subscription, SubscriptionStatus::Cancelled, SubscriptionLifecycle::CANCELLED_AT_PERIOD_END, null, [
                'cancelled_at' => $now,
            ]);
            $done['cancelled']++;

            return;
        }

        $scheduled = $subscription->scheduledVersion;
        if ($scheduled !== null && $scheduled->plan !== null) {
            $done['changed']++;
            $this->audit->record(BillingAuditType::PlanChangeApplied, $subscription->user, null, [
                'plan' => $scheduled->plan->code, 'version' => $scheduled->version,
            ]);
            if ($scheduled->isFree()) {
                // A free plan needs no payment: its period starts where the paid one ended.
                $this->subscriptions->activate($subscription->user, $scheduled->plan, SubscriptionSource::Free, null,
                    $scheduled->periodEnd($subscription->ends_at), null, null, $scheduled, true, SubscriptionLifecycle::PLAN_CHANGED);

                return;
            }
            // A paid target becomes the plan to renew; the period that ended follows the usual grace / expiry.
            $subscription->forceFill([
                'subscription_plan_id' => $scheduled->subscription_plan_id,
                'plan_version_id' => $scheduled->id,
                'scheduled_plan_version_id' => null,
                'scheduled_change_at' => null,
            ]);
        }

        $graceEnds = $subscription->ends_at->copy()->addDays($this->graceDays($subscription));
        $reason = $scheduled !== null ? SubscriptionLifecycle::PLAN_CHANGED : SubscriptionLifecycle::PERIOD_ENDED;
        if ($graceEnds->gt($now)) {
            $this->lifecycle->transition($subscription, SubscriptionStatus::Grace, $reason);
            $done['grace']++;
        } else {
            $this->lifecycle->transition($subscription, SubscriptionStatus::Expired, $reason);
            $done['expired']++;
        }
    }

    private function graceDays(Subscription $subscription): int
    {
        $terms = $subscription->plan_version_id !== null
            ? ($subscription->relationLoaded('planVersion') ? $subscription->planVersion : SubscriptionPlanVersion::query()->find($subscription->plan_version_id))
            : $subscription->terms();

        return (int) ($terms?->grace_days ?? $this->settings->graceDays());
    }

    /** @param  array<string, int|bool>  $done */
    private function freeLaunch(CarbonImmutable $now, array &$done): void
    {
        $start = $this->settings->paidModeStartsAt();
        if (! $this->settings->freeLaunchEnabled() || $start === null) {
            return;
        }
        $key = 'free-launch:'.$start->getTimestamp();

        if ($now->gte($start)) {
            $row = BillingSetting::query()->first();
            $row?->forceFill(['free_launch_enabled' => false, 'free_launch_ended_at' => $now])->save();
            $this->audit->record(BillingAuditType::PaidModeStarted, null, null, ['paid_mode_starts_at' => $start->toIso8601String()]);
            $done['paid_mode_started'] = true;
            $done['notices'] += $this->notifyFreeLaunchUsers('free_launch_ended', [], "{$key}:ended", $now);

            return;
        }

        $daysLeft = $this->settings->daysUntil($start, $now);
        $due = array_values(array_filter($this->settings->paidModeNoticeDays(), fn (int $d) => $daysLeft <= $d));
        if ($due === []) {
            return;
        }
        // One notice per threshold reached; when several were reached at once (a close date), only the nearest is sent.
        $threshold = min($due);
        $done['notices'] += $this->notifyFreeLaunchUsers('free_launch_ending', [
            'date' => $this->settings->displayDate($start),
            'days' => (string) max(0, $daysLeft),
        ], "{$key}:notice:{$threshold}", $now);
    }

    /**
     * Advocates who rely on free launch: no current complimentary access and no running paid period.
     *
     * @param  array<string, string>  $params
     */
    private function notifyFreeLaunchUsers(string $kind, array $params, string $eventKey, CarbonImmutable $now): int
    {
        $sent = 0;
        User::query()->role(PlatformRole::Advocate->value)
            ->whereNotIn('id', ComplimentaryAccess::query()->current(Carbon::instance($now))->select('user_id'))
            ->whereNotIn('id', Subscription::query()->select('user_id')
                ->whereIn('status', [SubscriptionStatus::Active->value, SubscriptionStatus::Grace->value])
                ->where('ends_at', '>', $now))
            ->chunkById(200, function (Collection $users) use (&$sent, $kind, $params, $eventKey) {
                foreach ($users as $user) {
                    $sent += $this->notices->send($user, $kind, $params, "{$eventKey}:{$user->id}") > 0 ? 1 : 0;
                }
            });

        return $sent;
    }
}
