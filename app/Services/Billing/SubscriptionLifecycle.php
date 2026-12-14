<?php

namespace App\Services\Billing;

use App\Enums\SubscriptionStatus as S;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of `subscriptions.status` (Phase 17 D7, docs/SUBSCRIPTION_MANAGEMENT.md). Every change is checked
 * against an explicit allowed-transition table and written with one `subscription_events` row (from / to status, a
 * stable reason code, who did it, the plan version; never text). Access is still computed per request from dates and
 * status by SubscriptionAccess; this class keeps the stored status (reports, all clients) in step.
 */
class SubscriptionLifecycle
{
    // Reason codes (stable; clients translate them).
    public const TRIAL_STARTED = 'trial_started';

    public const TRIAL_ENDED = 'trial_ended';

    public const TRIAL_EXTENDED = 'trial_extended';

    public const ACTIVATED = 'activated';

    public const RENEWED = 'renewed';

    public const UPGRADED = 'upgraded';

    public const PLAN_CHANGED = 'plan_changed';

    public const FREE_PLAN = 'free_plan';

    public const EXTENDED = 'extended';

    public const PERIOD_ENDED = 'period_ended';

    public const GRACE_ENDED = 'grace_ended';

    public const CANCELLED_AT_PERIOD_END = 'cancelled_at_period_end';

    public const CANCEL_REQUESTED = 'cancel_requested';

    public const CANCEL_UNDONE = 'cancel_undone';

    public const CHANGE_SCHEDULED = 'change_scheduled';

    public const CHANGE_CANCELLED = 'change_cancelled';

    public const SUSPENDED = 'suspended';

    public const UNSUSPENDED = 'unsuspended';

    public const PAYMENT_STARTED = 'payment_started';

    public const PAYMENT_ABANDONED = 'payment_abandoned';

    public const REFUNDED = 'refunded';

    /**
     * from status ('' = no row yet) => statuses it may move to.
     *
     * @var array<string, list<S>>
     */
    public const ALLOWED = [
        '' => [S::Trial, S::Active, S::PendingPayment],
        'trial' => [S::Active, S::PendingPayment, S::Expired, S::Cancelled, S::Suspended],
        'pending_payment' => [S::Active, S::Expired, S::Cancelled, S::Suspended],
        'active' => [S::Active, S::Grace, S::Expired, S::Cancelled, S::Suspended, S::Refunded],
        'grace' => [S::Active, S::Expired, S::Cancelled, S::Suspended, S::Refunded],
        'expired' => [S::Active, S::Trial, S::PendingPayment, S::Suspended],
        'cancelled' => [S::Active, S::PendingPayment, S::Suspended],
        'refunded' => [S::Active, S::PendingPayment, S::Suspended],
        // Unsuspend only: back to where the dates put the subscription.
        'suspended' => [S::Trial, S::Active, S::Grace, S::Expired, S::Cancelled, S::Refunded],
    ];

    public static function allowed(?S $from, S $to): bool
    {
        return in_array($to, self::ALLOWED[$from?->value ?? ''] ?? [], true);
    }

    /**
     * Moves the subscription to $to (saving $attributes in the same write) and records the event. A new, unsaved row
     * counts as "no row yet". Throws SubscriptionTransitionException when the table does not allow it.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function transition(Subscription $subscription, S $to, string $reason, ?User $actor = null, array $attributes = []): Subscription
    {
        $from = $subscription->exists ? $subscription->status : null;
        if (! self::allowed($from, $to)) {
            throw new SubscriptionTransitionException($from?->value, $to->value);
        }

        return DB::transaction(function () use ($subscription, $from, $to, $reason, $actor, $attributes) {
            $subscription->forceFill([...$attributes, 'status' => $to, 'status_changed_at' => now()])->save();
            $this->record($subscription, $from, $to, $reason, $actor);

            return $subscription;
        });
    }

    /**
     * An event that does not change the status (a cancellation request, a scheduled change, an extension), saving
     * $attributes with it.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function note(Subscription $subscription, string $reason, ?User $actor = null, array $attributes = []): Subscription
    {
        return DB::transaction(function () use ($subscription, $reason, $actor, $attributes) {
            if ($attributes !== []) {
                $subscription->forceFill($attributes)->save();
            }
            $this->record($subscription, $subscription->status, $subscription->status, $reason, $actor);

            return $subscription;
        });
    }

    private function record(Subscription $subscription, ?S $from, S $to, string $reason, ?User $actor): void
    {
        SubscriptionEvent::query()->create([
            'subscription_id' => $subscription->id,
            'user_id' => $subscription->user_id,
            'from_status' => $from,
            'to_status' => $to,
            'reason' => $reason,
            'actor_type' => $actor === null ? 'system' : ($actor->id === $subscription->user_id ? 'user' : 'admin'),
            'actor_id' => $actor?->id,
            'plan_version_id' => $subscription->plan_version_id,
            'created_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    public static function present(SubscriptionEvent $event): array
    {
        return [
            'uuid' => $event->uuid,
            'from_status' => $event->from_status?->value,
            'to_status' => $event->to_status->value,
            'reason' => $event->reason,
            'actor_type' => $event->actor_type,
            'actor' => $event->actor === null ? null : ['uuid' => $event->actor->uuid, 'name' => $event->actor->name],
            'plan_version' => $event->planVersion === null ? null : ['uuid' => $event->planVersion->uuid, 'version' => $event->planVersion->version],
            'created_at' => $event->created_at?->toIso8601String(),
        ];
    }
}
