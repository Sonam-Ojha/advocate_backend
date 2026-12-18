<?php

namespace App\Services\Billing;

use App\Models\Payment;
use App\Models\PaymentDispute;
use App\Models\PaymentRefund;
use App\Models\PaymentWebhookEvent;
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
}
