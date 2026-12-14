<?php

namespace App\Services\Billing;

use App\Enums\BillingAuditType;
use App\Enums\DisputeStatus;
use App\Models\Payment;
use App\Models\PaymentDispute;
use App\Models\User;
use App\Services\Billing\Gateways\GatewayEvent;
use App\Support\Api\ApiAbort;
use Illuminate\Support\Facades\DB;

/**
 * Payment disputes / chargebacks (Phase 17 §15): recorded from a verified gateway webhook (one row per provider dispute
 * id, updated as it moves) or by an admin (with a reason). Recording a dispute changes no access and no payment status:
 * a lost dispute is money taken back by the provider, which the admin reconciles (refund row or note). Audited.
 */
class PaymentDisputes
{
    public function __construct(private readonly BillingAuditLog $audit) {}

    /**
     * Inside PaymentWebhooks::process()'s transaction.
     *
     * @return array{0: string, 1: ?Payment}
     */
    public function applyEvent(string $gateway, GatewayEvent $event): array
    {
        $payment = Payment::query()->where('gateway', $gateway)
            ->where(fn ($q) => $q->where('gateway_order_id', $event->orderId)
                ->when($event->paymentId !== null, fn ($w) => $w->orWhere('gateway_payment_id', $event->paymentId)))
            ->first();
        $status = DisputeStatus::tryFrom((string) $event->disputeStatus);
        if ($payment === null || $event->disputeId === null || $status === null) {
            return [PaymentWebhooks::UNMATCHED, $payment];
        }

        $dispute = PaymentDispute::query()->where('gateway', $gateway)->where('gateway_dispute_id', $event->disputeId)->lockForUpdate()->first();
        $before = $dispute?->status?->value;
        if ($dispute === null) {
            $dispute = PaymentDispute::query()->create([
                'payment_id' => $payment->id,
                'user_id' => $payment->user_id,
                'gateway' => $gateway,
                'gateway_dispute_id' => $event->disputeId,
                'amount_minor' => $event->amountMinor ?? $payment->amount_minor,
                'currency' => $event->currency ?? $payment->currency,
                'reason_code' => $event->reasonCode,
                'status' => $status,
                'source' => 'webhook',
                'opened_at' => now(),
                'resolved_at' => $status->isResolved() ? now() : null,
            ]);
        } else {
            $dispute->forceFill(['status' => $status, 'resolved_at' => $status->isResolved() ? ($dispute->resolved_at ?? now()) : null])->save();
        }
        $this->audit->record($before === null ? BillingAuditType::DisputeRecorded : BillingAuditType::DisputeUpdated, $payment->user, null, [
            'dispute' => $dispute->uuid, 'payment' => $payment->uuid, 'from' => $before, 'to' => $status->value, 'source' => 'webhook',
        ]);

        return [PaymentWebhooks::PROCESSED, $payment];
    }

    public function record(Payment $payment, ?int $amountMinor, ?string $reasonCode, string $notes, User $actor): PaymentDispute
    {
        if (! $payment->status->wasPaid()) {
            ApiAbort::with(__('payments_admin.errors.payment_not_paid'), 'payment_not_paid', 422);
        }
        $amount = $amountMinor ?? $payment->amount_minor;
        if ($amount <= 0 || $amount > $payment->amount_minor) {
            ApiAbort::with(__('payments_admin.errors.dispute_amount_invalid'), 'dispute_amount_invalid', 422);
        }

        return DB::transaction(function () use ($payment, $amount, $reasonCode, $notes, $actor) {
            $dispute = PaymentDispute::query()->create([
                'payment_id' => $payment->id,
                'user_id' => $payment->user_id,
                'gateway' => $payment->gateway,
                'amount_minor' => $amount,
                'currency' => $payment->currency,
                'reason_code' => $reasonCode,
                'status' => DisputeStatus::Open,
                'source' => 'admin',
                'notes' => mb_substr($notes, 0, 1000),
                'recorded_by' => $actor->id,
                'opened_at' => now(),
            ]);
            $this->audit->record(BillingAuditType::DisputeRecorded, $payment->user, $actor, [
                'dispute' => $dispute->uuid, 'payment' => $payment->uuid, 'amount_minor' => $amount, 'source' => 'admin', 'reason' => $notes,
            ]);

            return $dispute;
        });
    }

    public function update(PaymentDispute $dispute, DisputeStatus $status, string $reason, User $actor): PaymentDispute
    {
        return DB::transaction(function () use ($dispute, $status, $reason, $actor) {
            $before = $dispute->status->value;
            $dispute->forceFill([
                'status' => $status,
                'resolved_at' => $status->isResolved() ? ($dispute->resolved_at ?? now()) : null,
                'notes' => mb_substr(trim(($dispute->notes ? $dispute->notes."\n" : '').$reason), -1000),
            ])->save();
            $this->audit->record(BillingAuditType::DisputeUpdated, $dispute->user, $actor, [
                'dispute' => $dispute->uuid, 'from' => $before, 'to' => $status->value, 'reason' => $reason,
            ]);

            return $dispute;
        });
    }
}
