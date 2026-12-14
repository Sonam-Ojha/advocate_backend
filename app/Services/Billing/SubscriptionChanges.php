<?php

namespace App\Services\Billing;

use App\Enums\AccessStatus;
use App\Enums\BillingAuditType;
use App\Enums\PaymentStatus;
use App\Enums\ProrationPolicy;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use App\Support\Api\ApiAbort;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Plan changes, cancellation, free plans and suspension (Phase 17 D2, D7; docs/SUBSCRIPTION_MANAGEMENT.md):
 *
 *  - upgrade (a higher price per day than the running paid period): immediate, paid through group B's checkout, with
 *    the proration credit of `prorationCredit()` (setting `proration_policy`); B activates with
 *    `Subscriptions::activate(..., version: $version, immediate: true)`;
 *  - downgrade / other plan change: scheduled for the period end (`scheduled_plan_version_id`), applied by the hourly
 *    transitions command; nothing is charged;
 *  - cancel: access until the period end, then `cancelled`; can be undone until then;
 *  - free plan (price 0): activated directly, no payment;
 *  - suspend / unsuspend: Super Admin only, read-only while suspended.
 */
class SubscriptionChanges
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly SubscriptionAccess $access,
        private readonly Subscriptions $subscriptions,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly PlanCatalog $catalog,
        private readonly BillingAuditLog $audit,
        private readonly BillingNotices $notices,
    ) {}

    /**
     * What choosing $plan would do now. `kind`: new (no running paid period) | renewal (same version) | upgrade
     * (immediate) | downgrade (scheduled for the period end). `quote` is PlanCatalog::quote() with the proration credit
     * of an upgrade. `refusal` is PlanCatalog::purchaseRefusal() (a free plan only needs plans to be visible).
     *
     * @return array{kind: string, effective: string, effective_at: ?string, plan: SubscriptionPlan, version: SubscriptionPlanVersion, credit_minor: int, quote: array<string, mixed>, refusal: ?string, is_free: bool}
     */
    public function preview(User $user, SubscriptionPlan $plan): array
    {
        $version = $plan->currentVersion();
        $state = $this->access->for($user, false);
        $subscription = $state?->subscription;
        $running = $state !== null && in_array($state->status, [AccessStatus::Active, AccessStatus::Grace], true)
            && $subscription !== null && $subscription->ends_at?->isFuture();
        $current = $running ? $subscription->terms() : null;

        $kind = match (true) {
            $current === null => 'new',
            $current->exists && $current->id === $version->id => 'renewal',
            $this->perDay($version) > $this->perDay($current) => 'upgrade',
            default => 'downgrade',
        };
        $credit = $kind === 'upgrade' ? $this->prorationCredit($subscription) : 0;
        $refusal = $this->catalog->purchaseRefusal($user, $plan, $version->isFree());

        return [
            'kind' => $kind,
            'effective' => $kind === 'downgrade' ? 'period_end' : 'immediate',
            'effective_at' => $kind === 'downgrade' ? $subscription->ends_at->toIso8601String() : null,
            'plan' => $plan,
            'version' => $version,
            'credit_minor' => $credit,
            'quote' => $this->catalog->quote($version, $credit),
            'refusal' => $refusal,
            'is_free' => $version->isFree(),
        ];
    }

    /**
     * Unused part of the running paid period (minor units), when `proration_policy` is `credit_unused`: what was actually
     * paid for the period (the latest settled payment of the subscription's plan version: amount − tax − refunds, at most
     * the version's net price) × remaining time / period length. Only for a paid period bought with a payment (never for a
     * manual, free or trial period, nor for a coupon- or credit-settled ₹0 period); 0 otherwise. Group B uses it as a
     * discount on the upgrade payment. Audit 2026-12-13 (KNOWN_ISSUES #181): it used to be the list price, so a 100 %
     * coupon became full-price credit on another plan.
     */
    public function prorationCredit(?Subscription $subscription, ?CarbonInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        if ($subscription === null || $this->settings->prorationPolicy() !== ProrationPolicy::CreditUnused
            || $subscription->status !== SubscriptionStatus::Active || $subscription->source !== SubscriptionSource::Payment
            || $subscription->ends_at === null || $subscription->current_period_start === null || $subscription->ends_at->lte($now)) {
            return 0;
        }
        $terms = $subscription->terms();
        $settled = Payment::query()->where('user_id', $subscription->user_id)->where('plan_version_id', $subscription->plan_version_id)
            ->whereIn('status', [PaymentStatus::Paid->value, PaymentStatus::PartiallyRefunded->value])
            ->orderByDesc('paid_at')->orderByDesc('id')->first();
        $paidNet = $settled === null ? 0 : max(0, $settled->amount_minor - $settled->tax_minor - $settled->refunded_minor);
        $basis = min($terms?->netMinor() ?? 0, $paidNet);
        if ($basis <= 0) {
            return 0;
        }
        $start = CarbonImmutable::instance($subscription->current_period_start);
        // A renewal appended after the running period starts later: nothing of it is used yet.
        $length = max(1, $subscription->ends_at->getTimestamp() - min($start->getTimestamp(), $now->getTimestamp()));
        $left = $subscription->ends_at->getTimestamp() - $now->getTimestamp();

        return (int) floor($basis * min(1, $left / $length));
    }

    /** Downgrade or plan change at the period end. */
    public function schedule(User $user, SubscriptionPlan $plan): Subscription
    {
        $preview = $this->preview($user, $plan);
        $this->refuseIf($preview['refusal']);
        if ($preview['kind'] !== 'downgrade') {
            ApiAbort::with(__('subscriptions_admin.errors.change_'.$preview['kind']), 'change_'.$preview['kind'], 422, ['kind' => $preview['kind']]);
        }
        $subscription = $this->current($user);

        $this->lifecycle->note($subscription, SubscriptionLifecycle::CHANGE_SCHEDULED, $user, [
            'scheduled_plan_version_id' => $preview['version']->id,
            'scheduled_change_at' => $subscription->ends_at,
        ]);
        $this->audit->record(BillingAuditType::PlanChangeScheduled, $user, $user, [
            'plan' => $plan->code, 'version' => $preview['version']->version, 'at' => $subscription->ends_at->toIso8601String(),
        ]);

        return $subscription;
    }

    public function cancelScheduled(User $user, ?User $actor = null): Subscription
    {
        $subscription = $this->current($user);
        if ($subscription->scheduled_plan_version_id === null) {
            ApiAbort::with(__('subscriptions_admin.errors.no_scheduled_change'), 'no_scheduled_change', 422);
        }
        $this->lifecycle->note($subscription, SubscriptionLifecycle::CHANGE_CANCELLED, $actor ?? $user, [
            'scheduled_plan_version_id' => null, 'scheduled_change_at' => null,
        ]);
        $this->audit->record(BillingAuditType::PlanChangeCancelled, $user, $actor ?? $user);

        return $subscription;
    }

    /** Stops renewal: access continues until the period end, then the subscription is `cancelled`. */
    public function cancel(User $user, ?User $actor = null): Subscription
    {
        $subscription = $this->current($user);
        $running = in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::Trial], true) && $subscription->ends_at?->isFuture();
        if (! $running || $subscription->cancel_at_period_end) {
            ApiAbort::with(__('subscriptions_admin.errors.cannot_cancel'), 'cannot_cancel', 422);
        }
        $this->lifecycle->note($subscription, SubscriptionLifecycle::CANCEL_REQUESTED, $actor ?? $user, [
            'cancel_at_period_end' => true, 'cancel_requested_at' => now(),
            'scheduled_plan_version_id' => null, 'scheduled_change_at' => null,
        ]);
        $this->audit->record(BillingAuditType::CancelRequested, $user, $actor ?? $user, ['ends_at' => $subscription->ends_at->toIso8601String()]);
        $this->notices->send($user, 'cancel_requested', ['date' => $this->settings->displayDate($subscription->ends_at)],
            "subscription:{$subscription->id}:cancel:{$subscription->cancel_requested_at->format('Uu')}");

        return $subscription;
    }

    public function undoCancel(User $user, ?User $actor = null): Subscription
    {
        $subscription = $this->current($user);
        if (! $subscription->cancel_at_period_end || ! $subscription->ends_at?->isFuture()) {
            ApiAbort::with(__('subscriptions_admin.errors.not_cancelled'), 'not_cancelled', 422);
        }
        $this->lifecycle->note($subscription, SubscriptionLifecycle::CANCEL_UNDONE, $actor ?? $user, [
            'cancel_at_period_end' => false, 'cancel_requested_at' => null,
        ]);
        $this->audit->record(BillingAuditType::CancelUndone, $user, $actor ?? $user);

        return $subscription;
    }

    /** A free plan (price 0): starts now without a payment, or is scheduled when a paid period is running. */
    public function takeFreePlan(User $user, SubscriptionPlan $plan): Subscription
    {
        $preview = $this->preview($user, $plan);
        if (! $preview['is_free']) {
            ApiAbort::with(__('subscriptions_admin.errors.plan_not_free'), 'plan_not_free', 422);
        }
        $this->refuseIf($preview['refusal']);
        if ($preview['kind'] === 'downgrade') {
            return $this->schedule($user, $plan);
        }

        $subscription = DB::transaction(fn () => $this->subscriptions->activate(
            $user, $plan, SubscriptionSource::Free, $user, version: $preview['version'], immediate: true,
            eventReason: SubscriptionLifecycle::FREE_PLAN,
        ));
        $this->audit->record(BillingAuditType::FreePlanActivated, $user, $user, ['plan' => $plan->code, 'version' => $preview['version']->version]);

        return $subscription;
    }

    public function suspend(Subscription $subscription, User $actor, string $reason): Subscription
    {
        $from = $subscription->status;
        $this->lifecycle->transition($subscription, SubscriptionStatus::Suspended, SubscriptionLifecycle::SUSPENDED, $actor, [
            'suspended_at' => now(), 'suspended_from' => $from,
        ]);
        $this->audit->record(BillingAuditType::SubscriptionSuspended, $subscription->user, $actor, ['from' => $from->value, 'reason' => $reason]);
        $this->notices->send($subscription->user, 'suspended', [], "subscription:{$subscription->id}:suspended:{$subscription->suspended_at->format('Uu')}");

        return $subscription;
    }

    /** Back to where the dates put the subscription (a cancelled or refunded one stays so). */
    public function unsuspend(Subscription $subscription, User $actor, string $reason): Subscription
    {
        if ($subscription->status !== SubscriptionStatus::Suspended) {
            throw new SubscriptionTransitionException($subscription->status->value, 'active', 'not_suspended');
        }
        $now = now();
        $from = $subscription->suspended_from;
        $trial = $subscription->source === SubscriptionSource::Trial;
        $graceDays = $subscription->terms()?->grace_days ?? $this->settings->graceDays();
        $to = match (true) {
            in_array($from, [SubscriptionStatus::Cancelled, SubscriptionStatus::Refunded], true) => $from,
            $subscription->ends_at === null => SubscriptionStatus::Expired,
            $subscription->ends_at->gt($now) => $trial ? SubscriptionStatus::Trial : SubscriptionStatus::Active,
            ! $trial && ! $subscription->cancel_at_period_end && $subscription->ends_at->copy()->addDays($graceDays)->gt($now) => SubscriptionStatus::Grace,
            $subscription->cancel_at_period_end => SubscriptionStatus::Cancelled,
            default => SubscriptionStatus::Expired,
        };
        $this->lifecycle->transition($subscription, $to, SubscriptionLifecycle::UNSUSPENDED, $actor, ['suspended_at' => null, 'suspended_from' => null]);
        $this->audit->record(BillingAuditType::SubscriptionUnsuspended, $subscription->user, $actor, ['to' => $to->value, 'reason' => $reason]);

        // Payments taken while suspended (KNOWN_ISSUES #183) now buy their period, oldest first; refunded ones are skipped.
        $held = Payment::query()->where('user_id', $subscription->user_id)->where('status', PaymentStatus::Paid->value)
            ->whereDoesntHave('invoice')->orderBy('paid_at')->orderBy('id')->get()
            ->filter(fn (Payment $p) => ($p->checkout_data['held'] ?? null) === PaymentWebhooks::HELD_SUSPENDED);
        foreach ($held as $payment) {
            app(PaymentWebhooks::class)->applyHeld($payment);
        }
        if ($held->isNotEmpty()) {
            $subscription->refresh();
        }
        $this->notices->send($subscription->user, 'unsuspended', [], "subscription:{$subscription->id}:unsuspended:{$now->format('Uu')}");

        return $subscription;
    }

    private function current(User $user): Subscription
    {
        $subscription = Subscription::query()->with(['plan', 'planVersion'])->where('user_id', $user->id)->first();
        if ($subscription === null) {
            ApiAbort::with(__('subscriptions_admin.errors.no_subscription'), 'no_subscription', 422);
        }

        return $subscription;
    }

    private function refuseIf(?string $refusal): void
    {
        if ($refusal !== null) {
            ApiAbort::with(__('subscriptions_admin.errors.'.$refusal), $refusal, 422);
        }
    }

    /** Net price per day of one period (for comparing plans). */
    private function perDay(SubscriptionPlanVersion $version): float
    {
        return $version->netMinor() / $version->periodDays();
    }
}
