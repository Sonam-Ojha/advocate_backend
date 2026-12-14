<?php

namespace App\Services\Billing;

use App\Enums\BillingAuditType;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Models\Subscription;
use App\Models\SubscriptionPlanVersion;
use App\Services\Billing\Gateways\GatewayEvent;
use App\Services\Billing\Gateways\GatewayPaymentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Applies a verified gateway event to its payment (Phase 11; Phase 17 D8). The single path that marks a payment paid
 * or failed — webhooks, server-side status checks (PaymentReconciliation) and payments of 0 (Checkout) all come here.
 * Idempotent:
 *
 *  - each (gateway, event id) is stored once; a repeated delivery returns `duplicate` and changes nothing;
 *  - replay protection (Phase 17): an event whose provider time is older than the replay window (or too far in the
 *    future) is refused (`replayed`) and changes nothing;
 *  - the payment row is locked, and a payment that was already paid is never applied again, even by a different event
 *    of the same payment (`already_paid`), so a subscription is extended exactly once;
 *  - the paid amount and currency must match what checkout fixed (`amount_mismatch` otherwise: nothing is activated);
 *  - everything runs in one transaction: if any step fails nothing is kept, and the gateway's retry processes the
 *    event again.
 *
 * A successful payment activates or renews the subscription (group A's Subscriptions::activate() with the plan version
 * the payment bought; an upgrade replaces the running period at once), confirms the coupon and writes the invoice. A
 * failed payment changes no access and gives the coupon back. Refund and dispute events go to PaymentRefunds /
 * PaymentDisputes inside the same transaction.
 */
class PaymentWebhooks
{
    public const PROCESSED = 'processed';

    public const DUPLICATE = 'duplicate';

    public const UNMATCHED = 'unmatched';

    public const ALREADY_PAID = 'already_paid';

    public const AMOUNT_MISMATCH = 'amount_mismatch';

    public const REPLAYED = 'replayed';

    public const IGNORED = 'ignored';

    /** Clock difference accepted for events dated in the future. */
    private const FUTURE_TOLERANCE_SECONDS = 300;

    /** Marker on a payment taken while the subscription was suspended (`checkout_data.held`). */
    public const HELD_SUSPENDED = 'subscription_suspended';

    public function __construct(
        private readonly Subscriptions $subscriptions,
        private readonly Invoices $invoices,
        private readonly BillingAuditLog $audit,
        private readonly BillingNotices $notices,
        private readonly Money $money,
        private readonly BillingSettings $settings,
        private readonly CouponEngine $coupons,
        private readonly PaymentRefunds $refunds,
        private readonly PaymentDisputes $disputes,
    ) {}

    /** @return string one of the outcome constants */
    public function process(string $gateway, GatewayEvent $event, string $rawBody): string
    {
        return DB::transaction(function () use ($gateway, $event, $rawBody) {
            $replayed = $this->isReplay($event);
            try {
                $record = PaymentWebhookEvent::query()->create([
                    'gateway' => $gateway,
                    'event_id' => mb_substr($event->eventId, 0, 160),
                    'event_type' => mb_substr($event->type, 0, 60),
                    'outcome' => $replayed ? self::REPLAYED : self::PROCESSED,
                    'payload_hash' => hash('sha256', $rawBody),
                ]);
            } catch (UniqueConstraintViolationException) {
                return self::DUPLICATE; // this event was already handled
            }
            if ($replayed) {
                $this->audit->record(BillingAuditType::WebhookRefused, null, null, [
                    'gateway' => $gateway, 'event_type' => $event->type, 'reason' => self::REPLAYED,
                ]);

                return self::REPLAYED;
            }

            if ($event->isRefund()) {
                [$outcome, $payment] = $this->refunds->applyEvent($gateway, $event);
            } elseif ($event->type === GatewayEvent::DISPUTE) {
                [$outcome, $payment] = $this->disputes->applyEvent($gateway, $event);
            } else {
                $payment = Payment::query()
                    ->where('gateway', $gateway)->where('gateway_order_id', $event->orderId)
                    ->lockForUpdate()->first();

                $outcome = match (true) {
                    $payment === null => self::UNMATCHED,
                    $payment->status->wasPaid() => self::ALREADY_PAID,
                    $event->type === GatewayEvent::SUCCEEDED => $this->succeeded($payment, $event),
                    $payment->status === PaymentStatus::Cancelled => self::IGNORED, // cancelled by the advocate: stays cancelled
                    default => $this->failed($payment, $event),
                };
            }

            $record->forceFill(['payment_id' => $payment?->id, 'outcome' => $outcome])->save();

            return $outcome;
        });
    }

    /**
     * A server-side status check (PaymentReconciliation, the advocate's "check status") found the gateway's own record:
     * paid or failed is applied through process() with an event id made from the check, so it is applied once.
     */
    public function applyStatus(Payment $payment, GatewayPaymentStatus $status): ?string
    {
        $type = match ($status->status) {
            GatewayPaymentStatus::PAID => GatewayEvent::SUCCEEDED,
            GatewayPaymentStatus::FAILED => GatewayEvent::FAILED,
            default => null,
        };
        if ($type === null) {
            return null;
        }
        $event = new GatewayEvent(
            'status:'.$payment->uuid.':'.$status->status.':'.($status->paymentId ?? '-'),
            $type,
            (string) $payment->gateway_order_id,
            $status->paymentId,
            $status->amountMinor,
            $status->currency,
            $status->failureCode,
        );

        return $this->process($payment->gateway, $event, (string) json_encode(['status_check' => $payment->uuid, 'status' => $status->status]));
    }

    private function isReplay(GatewayEvent $event): bool
    {
        if ($event->occurredAt === null) {
            return false;
        }
        $now = CarbonImmutable::now()->getTimestamp();

        return $event->occurredAt < $now - $this->settings->webhookReplayWindowSeconds()
            || $event->occurredAt > $now + self::FUTURE_TOLERANCE_SECONDS;
    }

    private function succeeded(Payment $payment, GatewayEvent $event): string
    {
        $amountOk = $event->amountMinor === null || $event->amountMinor === $payment->amount_minor;
        $currencyOk = $event->currency === null || strtoupper($event->currency) === strtoupper($payment->currency);
        if (! $amountOk || ! $currencyOk) {
            $this->audit->record(BillingAuditType::PaymentFailed, $payment->user, null, [
                'payment' => $payment->uuid, 'failure_code' => self::AMOUNT_MISMATCH,
            ]);

            return self::AMOUNT_MISMATCH;
        }

        $payment->forceFill([
            'status' => PaymentStatus::Paid,
            'gateway_payment_id' => $event->paymentId ?? $payment->gateway_payment_id,
            'failure_code' => null,
            'failed_at' => null,
            'cancelled_at' => null,
            'paid_at' => now(),
        ])->save();
        $this->coupons->confirm($payment);

        $plan = $payment->plan;
        $version = $payment->planVersion ?? $plan->currentVersion();
        if ($payment->plan_version_id === null) {
            $payment->forceFill(['plan_version_id' => $version->id])->save();
        }

        // KNOWN_ISSUES #183: a suspended subscription cannot be activated. The money was taken, so the payment is recorded
        // as paid and held (no period, no invoice yet): SubscriptionChanges::unsuspend() applies it, or an admin refunds it.
        if (Subscription::query()->where('user_id', $payment->user_id)->where('status', SubscriptionStatus::Suspended->value)->exists()) {
            $payment->forceFill(['checkout_data' => array_merge($payment->checkout_data ?? [], ['held' => self::HELD_SUSPENDED])])->save();
            $this->audit->record(BillingAuditType::PaymentSucceeded, $payment->user, null, array_filter([
                'payment' => $payment->uuid,
                'plan' => $plan->code,
                'amount_minor' => $payment->amount_minor,
                'currency' => $payment->currency,
                'gateway' => $payment->gateway,
                'held' => self::HELD_SUSPENDED,
            ], fn ($v) => $v !== null));

            return self::PROCESSED;
        }

        return $this->apply($payment, $version);
    }

    /**
     * Applies a payment held while the subscription was suspended (called by SubscriptionChanges::unsuspend(), inside
     * its transaction). Only a paid, held payment without an invoice; anything else is left alone.
     */
    public function applyHeld(Payment $payment): bool
    {
        $payment = Payment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
        if ($payment->status !== PaymentStatus::Paid || ($payment->checkout_data['held'] ?? null) !== self::HELD_SUSPENDED
            || $payment->invoice()->exists()) {
            return false;
        }
        $data = $payment->checkout_data;
        unset($data['held']);
        $payment->forceFill(['checkout_data' => $data === [] ? null : $data])->save();
        $this->apply($payment, $payment->planVersion ?? $payment->plan->currentVersion());

        return true;
    }

    private function apply(Payment $payment, SubscriptionPlanVersion $version): string
    {
        $user = $payment->user;
        $plan = $payment->plan;
        $subscription = $this->subscriptions->activate(
            $user, $plan, SubscriptionSource::Payment, payment: $payment, version: $version, immediate: $payment->purpose === 'upgrade',
        );
        $invoice = $this->invoices->issue($payment, $subscription);

        $this->audit->record(BillingAuditType::PaymentSucceeded, $user, null, array_filter([
            'payment' => $payment->uuid,
            'invoice' => $invoice->number,
            'plan' => $plan->code,
            'plan_version' => $version->version,
            'amount_minor' => $payment->amount_minor,
            'currency' => $payment->currency,
            'gateway' => $payment->gateway,
            'coupon' => $payment->coupon_code,
        ], fn ($v) => $v !== null));
        if ($payment->amount_minor > 0) {
            $this->notices->send($user, 'payment_received', [
                'amount' => $this->money->format($payment->amount_minor, $payment->currency),
                'invoice' => $invoice->number,
            ], "payment:{$payment->id}:paid");
        }

        return self::PROCESSED;
    }

    private function failed(Payment $payment, GatewayEvent $event): string
    {
        $payment->forceFill([
            'status' => PaymentStatus::Failed,
            'gateway_payment_id' => $event->paymentId ?? $payment->gateway_payment_id,
            'failure_code' => $event->failureCode ?? 'payment_failed',
            'failed_at' => now(),
        ])->save();
        $this->coupons->release($payment, 'failed');

        $this->audit->record(BillingAuditType::PaymentFailed, $payment->user, null, [
            'payment' => $payment->uuid,
            'failure_code' => $payment->failure_code,
            'amount_minor' => $payment->amount_minor,
            'currency' => $payment->currency,
        ]);
        $this->notices->send($payment->user, 'payment_failed', [
            'plan' => (string) $payment->planName($payment->user->preferredLocale()),
        ], "payment:{$payment->id}:failed:".($event->paymentId ?? $event->eventId));

        return self::PROCESSED;
    }
}
