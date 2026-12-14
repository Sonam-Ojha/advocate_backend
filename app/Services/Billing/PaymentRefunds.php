<?php

namespace App\Services\Billing;

use App\Enums\BillingAuditType;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\Gateways\GatewayEvent;
use App\Services\Billing\Gateways\GatewayRefund;
use App\Services\Billing\Gateways\PaymentGatewayException;
use App\Services\Billing\Gateways\PaymentGateways;
use App\Support\Api\ApiAbort;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Full and partial refunds (Phase 17 D8, §15; docs/PAYMENT_ARCHITECTURE.md). The admin controller checks
 * `admin:payments.refund`, re-authentication, a reason and an explicit confirmation; this service:
 *
 *  - request(): with the payment row locked, the amount must be > 0 and ≤ what is still refundable (paid amount minus
 *    refunds that are not failed); the row is `requested`, then sent to the provider: its answer makes it `pending`,
 *    `succeeded` or `failed`. A transport error keeps it `requested` (sync() resends it).
 *  - sync(): asks the provider for the refund's status (development: the mock gateway simulates it).
 *  - applyEvent(): refund webhooks (inside PaymentWebhooks::process(), after the signature and replay checks).
 *
 * A refund is successful only when the provider says so. On success the payment's refunded amount grows and its status
 * becomes `partially_refunded` or `refunded`; a credit note number is given (the invoice is never edited). Subscription
 * policy for a succeeded full refund: if the payment bought the current paid period, the subscription moves to
 * `refunded` (group A's lifecycle; read-only until a new purchase); if it bought a renewal that has not started, the
 * period end goes back to where that renewal would have started; otherwise access is unchanged. Partial refunds never
 * change access. No real refund is sent in development (RealGatewayGuard).
 */
class PaymentRefunds
{
    public function __construct(
        private readonly PaymentGateways $gateways,
        private readonly BillingSettings $settings,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly BillingAuditLog $audit,
        private readonly BillingNotices $notices,
        private readonly Money $money,
    ) {}

    /** Amount that can still be refunded (paid minus refunds that are requested, pending or succeeded). */
    public function refundable(Payment $payment): int
    {
        if (! $payment->status->wasPaid()) {
            return 0;
        }
        $held = (int) PaymentRefund::query()->where('payment_id', $payment->id)
            ->whereIn('status', [RefundStatus::Requested->value, RefundStatus::Pending->value, RefundStatus::Succeeded->value])
            ->sum('amount_minor');

        return max(0, $payment->amount_minor - $held);
    }

    public function request(Payment $payment, ?int $amountMinor, string $reason, User $actor): PaymentRefund
    {
        $refund = DB::transaction(function () use ($payment, $amountMinor, $reason, $actor) {
            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded], true)) {
                $this->refuse('payment_not_refundable');
            }
            if (in_array($locked->gateway, PaymentGateways::NO_GATEWAY, true) || $locked->amount_minor === 0) {
                $this->refuse('nothing_to_refund');
            }
            if ($this->gateways->driver($locked->gateway) === null) {
                $this->refuse('gateway_unavailable');
            }
            $refundable = $this->refundable($locked);
            $amount = $amountMinor ?? $refundable;
            if ($amount <= 0 || $amount > $refundable) {
                ApiAbort::with(__('payments_admin.errors.refund_amount_invalid'), 'refund_amount_invalid', 422, ['refundable_minor' => $refundable]);
            }

            $refund = PaymentRefund::query()->create([
                'payment_id' => $locked->id,
                'user_id' => $locked->user_id,
                'gateway' => $locked->gateway,
                'type' => $amount === $locked->amount_minor ? 'full' : 'partial',
                'amount_minor' => $amount,
                'currency' => $locked->currency,
                'status' => RefundStatus::Requested,
                'reason' => mb_substr($reason, 0, 500),
                'requested_by' => $actor->id,
                'requested_at' => now(),
            ]);
            $this->audit->record(BillingAuditType::RefundRequested, $locked->user, $actor, [
                'payment' => $locked->uuid, 'refund' => $refund->uuid, 'amount_minor' => $amount, 'currency' => $locked->currency,
                'type' => $refund->type, 'reason' => $refund->reason,
            ]);

            return $refund;
        });

        return $this->send($refund, $actor);
    }

    /** Asks the provider where the refund stands (or resends one that never reached it). */
    public function sync(PaymentRefund $refund, ?User $actor = null): PaymentRefund
    {
        if ($refund->status->isFinal()) {
            return $refund;
        }
        if ($refund->status === RefundStatus::Requested && $refund->gateway_refund_id === null) {
            return $this->send($refund, $actor);
        }
        $driver = $this->gateways->driver($refund->gateway);
        try {
            $answer = $driver?->refundStatus($refund->payment, $refund);
        } catch (PaymentGatewayException $e) {
            Log::warning('Refund status could not be read.', ['gateway' => $refund->gateway, 'error' => $e->errorCode]);
            $this->refuse('gateway_unavailable', 503);
        }
        if ($answer === null) {
            $this->refuse('gateway_unavailable', 503);
        }

        return $this->applyAnswer($refund, $answer, $actor);
    }

    /**
     * A verified refund webhook (inside PaymentWebhooks::process()'s transaction).
     *
     * @return array{0: string, 1: ?Payment} outcome and the payment
     */
    public function applyEvent(string $gateway, GatewayEvent $event): array
    {
        $refund = $event->refundId === null ? null : PaymentRefund::query()->with('payment')
            ->where('gateway', $gateway)->where('gateway_refund_id', $event->refundId)->lockForUpdate()->first();
        if ($refund === null) {
            return [PaymentWebhooks::UNMATCHED, null];
        }
        if ($refund->status->isFinal()) {
            return [PaymentWebhooks::DUPLICATE, $refund->payment];
        }
        if ($event->amountMinor !== null && $event->amountMinor !== $refund->amount_minor) {
            return [PaymentWebhooks::AMOUNT_MISMATCH, $refund->payment];
        }
        $answer = new GatewayRefund($refund->gateway_refund_id, $event->type === GatewayEvent::REFUND_SUCCEEDED ? GatewayRefund::SUCCEEDED : GatewayRefund::FAILED, $event->failureCode);
        $this->applyAnswer($refund, $answer, null);

        return [PaymentWebhooks::PROCESSED, $refund->payment];
    }

    private function send(PaymentRefund $refund, ?User $actor): PaymentRefund
    {
        $payment = $refund->payment;
        $driver = $this->gateways->driver($refund->gateway);
        try {
            if ($driver === null) {
                throw new PaymentGatewayException('gateway_unavailable');
            }
            $answer = $driver->refund($payment, $refund);
        } catch (PaymentGatewayException $e) {
            Log::warning('Refund was not sent.', ['gateway' => $refund->gateway, 'error' => $e->errorCode]);
            if ($e->errorCode === 'gateway_unreachable') {
                // Unknown at the provider: stays requested, the admin checks again later.
                $refund->forceFill(['failure_code' => $e->errorCode])->save();

                return $refund;
            }
            $answer = new GatewayRefund(null, GatewayRefund::FAILED, $e->errorCode);
        }
        $refund->forceFill(['sent_at' => now(), 'gateway_refund_id' => $answer->refundId ?? $refund->gateway_refund_id])->save();

        return $this->applyAnswer($refund, $answer, $actor);
    }

    private function applyAnswer(PaymentRefund $refund, GatewayRefund $answer, ?User $actor): PaymentRefund
    {
        return DB::transaction(function () use ($refund, $answer, $actor) {
            /** @var PaymentRefund $refund */
            $refund = PaymentRefund::query()->with(['payment.user', 'payment.invoice'])->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($refund->status->isFinal()) {
                return $refund;
            }
            match ($answer->status) {
                GatewayRefund::SUCCEEDED => $this->succeeded($refund, $actor),
                GatewayRefund::FAILED => $this->failed($refund, $answer->failureCode ?? 'refund_failed', $actor),
                default => $this->pending($refund, $actor),
            };

            return $refund;
        });
    }

    private function pending(PaymentRefund $refund, ?User $actor): void
    {
        if ($refund->status === RefundStatus::Pending) {
            return;
        }
        $refund->forceFill(['status' => RefundStatus::Pending, 'failure_code' => null])->save();
        $this->audit->record(BillingAuditType::RefundPending, $refund->payment->user, $actor, ['refund' => $refund->uuid, 'payment' => $refund->payment->uuid]);
    }

    private function failed(PaymentRefund $refund, string $code, ?User $actor): void
    {
        $refund->forceFill(['status' => RefundStatus::Failed, 'failure_code' => mb_substr($code, 0, 80), 'failed_at' => now()])->save();
        $this->audit->record(BillingAuditType::RefundFailed, $refund->payment->user, $actor, [
            'refund' => $refund->uuid, 'payment' => $refund->payment->uuid, 'failure_code' => $refund->failure_code,
        ]);
    }

    private function succeeded(PaymentRefund $refund, ?User $actor): void
    {
        /** @var Payment $payment */
        $payment = Payment::query()->with(['user', 'invoice'])->whereKey($refund->payment_id)->lockForUpdate()->firstOrFail();
        $now = CarbonImmutable::now();
        $refund->forceFill(['status' => RefundStatus::Succeeded, 'succeeded_at' => $now, 'failure_code' => null])->save();
        $refund->forceFill(['credit_note_number' => sprintf('%s-CN-%s-%06d', $this->settings->invoicePrefix(),
            $now->setTimezone($this->settings->timezone())->format('Y'), $refund->id)])->save();

        $refunded = min($payment->amount_minor, $payment->refunded_minor + $refund->amount_minor);
        $full = $refunded >= $payment->amount_minor;
        $payment->forceFill(['refunded_minor' => $refunded, 'status' => $full ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded])->save();
        $access = $full ? $this->applySubscriptionPolicy($payment, $actor) : 'unchanged';

        $this->audit->record(BillingAuditType::RefundSucceeded, $payment->user, $actor, [
            'refund' => $refund->uuid, 'payment' => $payment->uuid, 'amount_minor' => $refund->amount_minor, 'currency' => $refund->currency,
            'credit_note' => $refund->credit_note_number, 'payment_status' => $payment->status->value, 'access' => $access,
        ]);
        $this->notices->send($payment->user, 'refund_succeeded', [
            'amount' => $this->money->format($refund->amount_minor, $refund->currency),
            'reference' => (string) $refund->credit_note_number,
        ], "refund:{$refund->id}:succeeded");
        $refund->setRelation('payment', $payment);
    }

    /** @return string what happened to access: refunded | shortened | unchanged */
    private function applySubscriptionPolicy(Payment $payment, ?User $actor): string
    {
        $subscription = Subscription::query()->where('user_id', $payment->user_id)->lockForUpdate()->first();
        $invoice = $payment->invoice;
        if ($subscription === null || $invoice === null || $subscription->source !== SubscriptionSource::Payment
            || ! in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::Grace], true) || $subscription->ends_at === null) {
            return 'unchanged';
        }
        // A renewal that has not started yet: the period ends where it would have started.
        if ($invoice->period_start->isFuture() && abs($invoice->period_end->getTimestamp() - $subscription->ends_at->getTimestamp()) < 60) {
            $this->lifecycle->note($subscription, SubscriptionLifecycle::REFUNDED, $actor, ['ends_at' => $invoice->period_start]);

            return 'shortened';
        }
        // The payment bought the current period.
        if (abs($invoice->period_end->getTimestamp() - $subscription->ends_at->getTimestamp()) < 60) {
            $this->lifecycle->transition($subscription, SubscriptionStatus::Refunded, SubscriptionLifecycle::REFUNDED, $actor);

            return 'refunded';
        }

        return 'unchanged';
    }

    private function refuse(string $code, int $status = 422): never
    {
        ApiAbort::with(__('payments_admin.errors.'.$code), $code, $status);
    }
}
