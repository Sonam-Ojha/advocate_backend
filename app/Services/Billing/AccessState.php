<?php

namespace App\Services\Billing;

use App\Enums\AccessStatus;
use App\Enums\PlanFeature;
use App\Enums\PlanLimit;
use App\Models\ComplimentaryAccess;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonInterface;

/**
 * What one advocate may do right now (Phase 11), computed by
 * SubscriptionAccess. `readOnly` is the only thing the server enforces
 * writes with; `features` and `limits` gate premium features and usage.
 */
final class AccessState
{
    /**
     * @param  array<int, string>  $features  PlanFeature values available now
     * @param  array<string, ?int>  $limits  PlanLimit value => number (null = no limit)
     */
    public function __construct(
        public readonly bool $enforced,
        public readonly AccessStatus $status,
        public readonly bool $readOnly,
        public readonly array $features,
        public readonly array $limits,
        public readonly ?SubscriptionPlan $plan = null,
        public readonly ?Subscription $subscription = null,
        public readonly ?ComplimentaryAccess $complimentary = null,
        public readonly ?CarbonInterface $endsAt = null,
        public readonly ?CarbonInterface $graceEndsAt = null,
        public readonly ?int $daysLeft = null,
        public readonly bool $renewalDue = false,
        // Phase 17: the plan version the entitlements come from, and the free launch details while it applies.
        public readonly ?SubscriptionPlanVersion $version = null,
        public readonly ?array $freeLaunch = null,
    ) {}

    public function has(PlanFeature $feature): bool
    {
        return in_array($feature->value, $this->features, true);
    }

    public function limit(PlanLimit $limit): ?int
    {
        return $this->limits[$limit->value] ?? null;
    }

    /** Valid complimentary access: no payment reminders are sent. */
    public function isComplimentary(): bool
    {
        return $this->status === AccessStatus::Complimentary;
    }

    /**
     * The summary both apps read (auth/me and billing/subscription).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'enforced' => $this->enforced,
            'mode' => $this->readOnly ? 'read_only' : 'full',
            'status' => $this->status->value,
            'plan' => $this->plan === null ? null : [
                'uuid' => $this->plan->uuid,
                'code' => $this->plan->code,
                'name' => $this->plan->localizedName(),
                'billing_cycle' => $this->plan->billing_cycle->value,
            ],
            'features' => $this->features,
            'limits' => $this->limits,
            'ends_at' => $this->endsAt?->toIso8601String(),
            'grace_ends_at' => $this->graceEndsAt?->toIso8601String(),
            'days_left' => $this->daysLeft,
            'renewal_due' => $this->renewalDue,
            'complimentary' => $this->complimentary === null ? null : [
                'type' => $this->complimentary->type->value,
                'expires_at' => $this->complimentary->expires_at?->toIso8601String(),
                'plan' => $this->complimentary->plan === null ? null : [
                    'uuid' => $this->complimentary->plan->uuid,
                    'code' => $this->complimentary->plan->code,
                    'name' => $this->complimentary->plan->localizedName(),
                ],
            ],
            // Phase 17 (docs/SUBSCRIPTION_MANAGEMENT.md).
            'plan_version' => $this->version === null || ! $this->version->exists ? null : [
                'uuid' => $this->version->uuid,
                'version' => $this->version->version,
            ],
            'subscription_status' => $this->subscription?->status->value,
            'cancel_at_period_end' => (bool) ($this->subscription?->cancel_at_period_end ?? false),
            'scheduled_change' => $this->subscription?->scheduled_plan_version_id === null ? null : [
                'plan' => $this->subscription->scheduledVersion?->plan === null ? null : [
                    'uuid' => $this->subscription->scheduledVersion->plan->uuid,
                    'code' => $this->subscription->scheduledVersion->plan->code,
                    'name' => $this->subscription->scheduledVersion->plan->localizedName(),
                ],
                'at' => $this->subscription->scheduled_change_at?->toIso8601String(),
            ],
            'free_launch' => $this->freeLaunch,
        ];
    }
}
