<?php

namespace App\Services\Billing;

use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Payment;
use App\Models\PaymentDispute;
use App\Models\PaymentRefund;
use App\Models\PaymentWebhookEvent;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Admin\AdminSearch;

/**
 * Admin payloads of the payments module (Phase 17 group B): account-level data only, contacts masked, never gateway
 * secrets, order ids or webhook payloads. The transaction reference (gateway payment id) is shown: it is what an admin
 * needs to find the payment at the provider.
 */
class PaymentPayloads
{
    /** @return array<string, string|null>|null */
    public function person(?User $user): ?array
    {
        return $user === null ? null : [
            'uuid' => $user->uuid,
            'name' => $user->name,
            'email' => AdminSearch::maskEmail($user->email),
            'phone' => AdminSearch::maskPhone($user->phone),
        ];
    }

    /** @return array<string, mixed> */
    public function payment(Payment $payment): array
    {
        $invoice = $payment->relationLoaded('invoice') ? $payment->invoice : null;

        return [
            'uuid' => $payment->uuid,
            'status' => $payment->status->value,
            'purpose' => $payment->purpose,
            'gateway' => $payment->gateway,
            'platform' => $payment->platform,
            'sandbox' => $payment->gateway === 'mock',
            'transaction_reference' => $payment->gateway_payment_id,
            'customer' => $payment->relationLoaded('user') ? $this->person($payment->user) : null,
            'plan' => [
                'code' => $payment->plan_snapshot['code'] ?? null,
                'name' => $payment->planName(),
                'billing_cycle' => $payment->plan_snapshot['billing_cycle'] ?? null,
                'version' => $payment->plan_snapshot['version'] ?? null,
            ],
            'base_minor' => $payment->base_minor,
            'discount_minor' => $payment->discount_minor,
            'coupon' => $payment->coupon_code === null ? null : ['code' => $payment->coupon_code, 'discount_minor' => (int) $payment->coupon_discount_minor],
            'credit_minor' => (int) $payment->credit_minor,
            'tax_minor' => $payment->tax_minor,
            'amount_minor' => $payment->amount_minor,
            'refunded_minor' => (int) $payment->refunded_minor,
            'currency' => $payment->currency,
            'refund_status' => $payment->refundState(),
            'reconciliation' => [
                'status' => $payment->reconciliation_status?->value ?? 'unchecked',
                'code' => $payment->reconciliation_code,
                'checked_at' => $payment->reconciled_at?->toIso8601String(),
            ],
            'failure_code' => $payment->failure_code,
            'created_at' => $payment->created_at?->toIso8601String(),
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'failed_at' => $payment->failed_at?->toIso8601String(),
            'cancelled_at' => $payment->cancelled_at?->toIso8601String(),
            'invoice' => $invoice === null ? null : ['uuid' => $invoice->uuid, 'number' => $invoice->number],
        ];
    }

    /** @return array<string, mixed> */
    public function refund(PaymentRefund $refund, bool $withPayment = true): array
    {
        return [
            'uuid' => $refund->uuid,
            'type' => $refund->type,
            'status' => $refund->status->value,
            'amount_minor' => $refund->amount_minor,
            'currency' => $refund->currency,
            'gateway' => $refund->gateway,
            'provider_reference' => $refund->gateway_refund_id,
            'reason' => $refund->reason,
            'failure_code' => $refund->failure_code,
            'credit_note_number' => $refund->credit_note_number,
            'requested_by' => $refund->relationLoaded('requester') && $refund->requester !== null
                ? ['uuid' => $refund->requester->uuid, 'name' => $refund->requester->name] : null,
            'requested_at' => $refund->requested_at?->toIso8601String(),
            'sent_at' => $refund->sent_at?->toIso8601String(),
            'succeeded_at' => $refund->succeeded_at?->toIso8601String(),
            'failed_at' => $refund->failed_at?->toIso8601String(),
            ...($withPayment && $refund->relationLoaded('payment') ? ['payment' => [
                'uuid' => $refund->payment->uuid,
                'amount_minor' => $refund->payment->amount_minor,
                'status' => $refund->payment->status->value,
                'customer' => $refund->payment->relationLoaded('user') ? $this->person($refund->payment->user) : null,
            ]] : []),
        ];
    }

    /** @return array<string, mixed> */
    public function dispute(PaymentDispute $dispute, bool $withPayment = true): array
    {
        return [
            'uuid' => $dispute->uuid,
            'status' => $dispute->status->value,
            'source' => $dispute->source,
            'gateway' => $dispute->gateway,
            'provider_reference' => $dispute->gateway_dispute_id,
            'amount_minor' => $dispute->amount_minor,
            'currency' => $dispute->currency,
            'reason_code' => $dispute->reason_code,
            'notes' => $dispute->notes,
            'opened_at' => $dispute->opened_at?->toIso8601String(),
            'resolved_at' => $dispute->resolved_at?->toIso8601String(),
            ...($withPayment && $dispute->relationLoaded('payment') ? ['payment' => [
                'uuid' => $dispute->payment->uuid,
                'amount_minor' => $dispute->payment->amount_minor,
                'status' => $dispute->payment->status->value,
                'customer' => $dispute->payment->relationLoaded('user') ? $this->person($dispute->payment->user) : null,
            ]] : []),
        ];
    }

    /** @return array<string, mixed> type, outcome and time only (never the payload) */
    public function webhookEvent(PaymentWebhookEvent $event): array
    {
        return [
            'type' => $event->event_type,
            'outcome' => $event->outcome,
            'received_at' => $event->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<int, string>  $planCodes  id => code of the coupon's plans
     * @param  array{used?: int, confirmed?: int, reserved?: int, discount_total_minor?: int}  $usage
     * @return array<string, mixed>
     */
    public function coupon(Coupon $coupon, array $planCodes = [], array $usage = []): array
    {
        return [
            'uuid' => $coupon->uuid,
            'code' => $coupon->code,
            'name' => $coupon->name,
            'type' => $coupon->type->value,
            'value' => $coupon->value,
            'currency' => $coupon->currency,
            'plans' => array_values(array_map(fn ($id) => $planCodes[(int) $id] ?? null, (array) ($coupon->plan_ids ?? []))),
            'user' => $coupon->relationLoaded('user') ? $this->person($coupon->user) : null,
            'purchase_type' => $coupon->purchase_type->value,
            'min_amount_minor' => $coupon->min_amount_minor,
            'max_discount_minor' => $coupon->max_discount_minor,
            'starts_at' => $coupon->starts_at?->toIso8601String(),
            'ends_at' => $coupon->ends_at?->toIso8601String(),
            'max_redemptions' => $coupon->max_redemptions,
            'max_per_user' => $coupon->max_per_user,
            'is_active' => $coupon->is_active,
            'usage' => [
                'confirmed' => (int) ($usage['confirmed'] ?? 0),
                'reserved' => (int) ($usage['reserved'] ?? 0),
                'discount_total_minor' => (int) ($usage['discount_total_minor'] ?? 0),
            ],
            'created_at' => $coupon->created_at?->toIso8601String(),
            'updated_at' => $coupon->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function redemption(CouponRedemption $redemption): array
    {
        return [
            'uuid' => $redemption->uuid,
            'status' => $redemption->status->value,
            'discount_minor' => $redemption->discount_minor,
            'currency' => $redemption->currency,
            'customer' => $redemption->relationLoaded('user') ? $this->person($redemption->user) : null,
            'payment' => $redemption->relationLoaded('payment') && $redemption->payment !== null
                ? ['uuid' => $redemption->payment->uuid, 'status' => $redemption->payment->status->value, 'amount_minor' => $redemption->payment->amount_minor] : null,
            'reserved_at' => $redemption->reserved_at?->toIso8601String(),
            'confirmed_at' => $redemption->confirmed_at?->toIso8601String(),
            'released_at' => $redemption->released_at?->toIso8601String(),
            'release_reason' => $redemption->release_reason,
        ];
    }

    /** @return array<int, string> plan id => code for a set of coupons (one query) */
    public static function planCodes(iterable $coupons): array
    {
        $ids = [];
        foreach ($coupons as $coupon) {
            foreach ((array) ($coupon->plan_ids ?? []) as $id) {
                $ids[(int) $id] = true;
            }
        }

        return $ids === [] ? [] : SubscriptionPlan::query()->whereIn('id', array_keys($ids))->pluck('code', 'id')->all();
    }
}
