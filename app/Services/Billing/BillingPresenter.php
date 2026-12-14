<?php

namespace App\Services\Billing;

use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Admin\AdminSearch;

/** API shapes for billing records (Phase 11): uuids only, no internal or gateway ids. */
class BillingPresenter
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly Invoices $invoices,
    ) {}

    /** @return array<string, mixed> */
    public function plan(SubscriptionPlan $plan, bool $admin = false): array
    {
        $net = $plan->netMinor();
        $tax = (int) round($net * $this->settings->taxPercent() / 100);

        return [
            'uuid' => $plan->uuid,
            'code' => $plan->code,
            'name' => $admin ? $plan->name : $plan->localizedName(),
            'description' => $admin ? $plan->description : $plan->localizedDescription(),
            'billing_cycle' => $plan->billing_cycle->value,
            'duration_months' => $plan->duration_months,
            'price_minor' => $plan->price_minor,
            'discount_percent' => $plan->discount_percent,
            'discount_minor' => $plan->discountMinor(),
            'tax_minor' => $tax,
            'payable_minor' => $net + $tax,
            'currency' => $plan->currency,
            'features' => $plan->featureKeys(),
            'limits' => $plan->limitValues(),
            'is_active' => $plan->is_active,
            'sort_order' => $plan->sort_order,
            // Phase 17 D2 (docs/SUBSCRIPTION_MANAGEMENT.md).
            'status' => $plan->status?->value,
            'visibility' => $plan->visibility?->value,
            'is_recommended' => (bool) $plan->is_recommended,
            'is_free' => $net === 0,
            'duration_unit' => $plan->duration_unit?->value ?? 'months',
            'duration_days' => $plan->duration_days,
            'fixed_discount_minor' => (int) ($plan->discount_minor ?? 0),
            'promo_label' => $plan->promo_label,
            'available_from' => $plan->available_from?->toIso8601String(),
            'available_until' => $plan->available_until?->toIso8601String(),
            'trial_eligible' => (bool) ($plan->trial_eligible ?? true),
            'trial_days' => $plan->trial_days,
            'grace_days' => $plan->grace_days,
            'renewal_mode' => $plan->renewal_mode ?? 'manual',
            ...($admin ? [
                'name_hi' => $plan->name_hi,
                'description_hi' => $plan->description_hi,
                'subscribers' => (int) ($plan->subscribers_count ?? 0),
                'archived_at' => $plan->archived_at?->toIso8601String(),
                'created_at' => $plan->created_at?->toIso8601String(),
                'updated_at' => $plan->updated_at?->toIso8601String(),
            ] : []),
        ];
    }

    /** @return array<string, mixed> */
    public function payment(Payment $payment, bool $withUser = false): array
    {
        $invoice = $payment->relationLoaded('invoice') ? $payment->invoice : null;

        return [
            'uuid' => $payment->uuid,
            'status' => $payment->status->value,
            'purpose' => $payment->purpose,
            'gateway' => $payment->gateway,
            'plan' => [
                'code' => $payment->plan_snapshot['code'] ?? null,
                'name' => $payment->planName(),
                'billing_cycle' => $payment->plan_snapshot['billing_cycle'] ?? null,
            ],
            'base_minor' => $payment->base_minor,
            'discount_minor' => $payment->discount_minor,
            'tax_minor' => $payment->tax_minor,
            'amount_minor' => $payment->amount_minor,
            'currency' => $payment->currency,
            'failure_code' => $payment->failure_code,
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'failed_at' => $payment->failed_at?->toIso8601String(),
            'created_at' => $payment->created_at?->toIso8601String(),
            // Phase 17 group B (docs/PAYMENT_ARCHITECTURE.md).
            'coupon' => $payment->coupon_code === null ? null : ['code' => $payment->coupon_code, 'discount_minor' => (int) $payment->coupon_discount_minor],
            'credit_minor' => (int) ($payment->credit_minor ?? 0),
            'refunded_minor' => (int) ($payment->refunded_minor ?? 0),
            'refund_status' => $payment->refundState(),
            'cancelled_at' => $payment->cancelled_at?->toIso8601String(),
            'can_cancel' => $payment->status->isOpen(),
            'invoice' => $invoice === null ? null : ['uuid' => $invoice->uuid, 'number' => $invoice->number],
            ...($withUser ? ['user' => $this->person($payment->user)] : []),
        ];
    }

    /** @return array<string, mixed>|null */
    public function subscription(?Subscription $subscription): ?array
    {
        if ($subscription === null) {
            return null;
        }

        return [
            'uuid' => $subscription->uuid,
            'status' => $subscription->status->value,
            'source' => $subscription->source->value,
            'plan' => $subscription->plan === null ? null : [
                'uuid' => $subscription->plan->uuid,
                'code' => $subscription->plan->code,
                'name' => $subscription->plan->localizedName(),
                'billing_cycle' => $subscription->plan->billing_cycle->value,
            ],
            'started_at' => $subscription->started_at?->toIso8601String(),
            'current_period_start' => $subscription->current_period_start?->toIso8601String(),
            'ends_at' => $subscription->ends_at?->toIso8601String(),
            'trial_started_at' => $subscription->trial_started_at?->toIso8601String(),
            // Phase 17 D1, D7.
            'plan_version' => $subscription->plan_version_id !== null && $subscription->relationLoaded('planVersion') && $subscription->planVersion !== null
                ? ['uuid' => $subscription->planVersion->uuid, 'version' => $subscription->planVersion->version] : null,
            'cancel_at_period_end' => (bool) $subscription->cancel_at_period_end,
            'cancel_requested_at' => $subscription->cancel_requested_at?->toIso8601String(),
            'cancelled_at' => $subscription->cancelled_at?->toIso8601String(),
            'scheduled_change_at' => $subscription->scheduled_change_at?->toIso8601String(),
            'suspended_at' => $subscription->suspended_at?->toIso8601String(),
            'status_changed_at' => $subscription->status_changed_at?->toIso8601String(),
        ];
    }

    /**
     * Account-level details of an advocate for the Super Admin (never practice data).
     *
     * @return array<string, mixed>|null
     */
    public function person(?User $user): ?array
    {
        return $user === null ? null : [
            'uuid' => $user->uuid,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'status' => $user->status?->value,
        ];
    }

    /**
     * person() for lists: email and phone masked like payments, invoices and coupons (docs/ADMIN_SECURITY.md §4: full
     * contacts only on a detail page; KNOWN_ISSUES #185).
     *
     * @return array<string, mixed>|null
     */
    public function maskedPerson(?User $user): ?array
    {
        $person = $this->person($user);
        if ($person !== null) {
            $person['email'] = AdminSearch::maskEmail($user->email);
            $person['phone'] = AdminSearch::maskPhone($user->phone);
        }

        return $person;
    }
}
