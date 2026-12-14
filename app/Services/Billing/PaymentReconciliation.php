<?php

namespace App\Services\Billing;

use App\Enums\BillingAuditType;
use App\Enums\PaymentStatus;
use App\Enums\ReconciliationStatus;
use App\Models\Payment;
use App\Models\User;
use App\Services\Billing\Gateways\GatewayPaymentStatus;
use App\Services\Billing\Gateways\PaymentGatewayException;
use App\Services\Billing\Gateways\PaymentGateways;
use Carbon\CarbonImmutable;

/**
 * Reconciliation (Phase 17 D8): compares a payment with the gateway's own record (PaymentGateway::fetchStatus()) and
 * stores `reconciliation_status` (matched | mismatch) + `reconciled_at` + a stable code. Run daily for recent payments
 * (`legalworkspace:reconcile-payments`), by an admin for one payment or a range, and for the advocate's own "check
 * status" (status verification). Only the configured drivers are asked (the mock sandbox in development); payments of 0
 * (`coupon` / `credit`) match by definition.
 *
 * When the gateway says paid (or failed) and our row is still open, the result is applied through
 * PaymentWebhooks::applyStatus() — the single path that marks payments paid — so a missed webhook is recovered exactly
 * once. A paid row the gateway does not show as paid, or a different amount / currency, is a `mismatch` for an admin
 * (nothing is changed automatically).
 */
class PaymentReconciliation
{
    public const MATCHED = 'matched';

    public const RECOVERED = 'recovered';

    public const NOT_PAID_AT_GATEWAY = 'not_paid_at_gateway';

    public const PAID_AT_GATEWAY = 'paid_at_gateway';

    public const AMOUNT_MISMATCH = 'amount_mismatch';

    public const GATEWAY_UNAVAILABLE = 'gateway_unavailable';

    public function __construct(
        private readonly PaymentGateways $gateways,
        private readonly PaymentWebhooks $webhooks,
        private readonly BillingAuditLog $audit,
    ) {}

    /** @return string the reconciliation code */
    public function check(Payment $payment, ?User $actor = null): string
    {
        if (in_array($payment->gateway, PaymentGateways::NO_GATEWAY, true)) {
            return $this->store($payment, ReconciliationStatus::Matched, self::MATCHED, $actor);
        }
        $driver = $this->gateways->driver($payment->gateway);
        if ($driver === null || ! $driver->available() || $payment->gateway_order_id === null) {
            $payment->forceFill(['reconciliation_code' => self::GATEWAY_UNAVAILABLE])->save();

            return self::GATEWAY_UNAVAILABLE;
        }
        try {
            $remote = $driver->fetchStatus($payment);
        } catch (PaymentGatewayException $e) {
            $payment->forceFill(['reconciliation_code' => self::GATEWAY_UNAVAILABLE])->save();

            return self::GATEWAY_UNAVAILABLE;
        }

        $amountOk = $remote->amountMinor === null || $remote->amountMinor === $payment->amount_minor;
        $currencyOk = $remote->currency === null || strtoupper($remote->currency) === strtoupper($payment->currency);

        if ($payment->status->wasPaid()) {
            return match (true) {
                $remote->status !== GatewayPaymentStatus::PAID => $this->store($payment, ReconciliationStatus::Mismatch, self::NOT_PAID_AT_GATEWAY, $actor),
                ! $amountOk || ! $currencyOk => $this->store($payment, ReconciliationStatus::Mismatch, self::AMOUNT_MISMATCH, $actor),
                default => $this->store($payment, ReconciliationStatus::Matched, self::MATCHED, $actor),
            };
        }

        // Our row is not paid.
        if ($remote->status === GatewayPaymentStatus::PAID) {
            if (! $amountOk || ! $currencyOk) {
                return $this->store($payment, ReconciliationStatus::Mismatch, self::AMOUNT_MISMATCH, $actor);
            }
            $outcome = $this->webhooks->applyStatus($payment, $remote);
            $payment->refresh();

            return $payment->status->wasPaid() && in_array($outcome, [PaymentWebhooks::PROCESSED, PaymentWebhooks::DUPLICATE], true)
                ? $this->store($payment, ReconciliationStatus::Matched, self::RECOVERED, $actor)
                : $this->store($payment, ReconciliationStatus::Mismatch, self::PAID_AT_GATEWAY, $actor);
        }
        if ($remote->status === GatewayPaymentStatus::FAILED && $payment->status->isOpen()) {
            $this->webhooks->applyStatus($payment, $remote);
            $payment->refresh();
        } elseif ($remote->status === GatewayPaymentStatus::PENDING && $payment->status === PaymentStatus::Created) {
            // Conditional write: a webhook may have marked the payment paid while the gateway was being asked. Saving the
            // copy read before the call would put it back to pending, and a later "paid" status would then be applied again.
            $moved = Payment::query()->whereKey($payment->getKey())->where('status', PaymentStatus::Created->value)
                ->update(['status' => PaymentStatus::Pending->value, 'updated_at' => now()]);
            $payment->refresh();
            if ($moved === 1) {
                $this->audit->record(BillingAuditType::PaymentPending, $payment->user, null, ['payment' => $payment->uuid]);
            }
        }

        return $this->store($payment, ReconciliationStatus::Matched, self::MATCHED, $actor);
    }

    /**
     * Payments of the last $days days on gateways (not settled without one), oldest first.
     *
     * @return array{checked: int, matched: int, mismatch: int, recovered: int, unavailable: int}
     */
    public function run(int $days, ?User $actor = null): array
    {
        $totals = ['checked' => 0, 'matched' => 0, 'mismatch' => 0, 'recovered' => 0, 'unavailable' => 0];
        $since = CarbonImmutable::now()->subDays(max(1, $days));

        Payment::query()->with('user')->where('created_at', '>=', $since)
            ->whereNotIn('gateway', PaymentGateways::NO_GATEWAY)
            ->whereNotNull('gateway_order_id')
            ->orderBy('id')
            ->chunkById(200, function ($payments) use (&$totals, $actor) {
                foreach ($payments as $payment) {
                    $code = $this->check($payment, $actor);
                    $totals['checked']++;
                    match ($code) {
                        self::GATEWAY_UNAVAILABLE => $totals['unavailable']++,
                        self::RECOVERED => $totals['recovered']++,
                        self::MATCHED => $totals['matched']++,
                        default => $totals['mismatch']++,
                    };
                }
            });

        return $totals;
    }

    private function store(Payment $payment, ReconciliationStatus $status, string $code, ?User $actor): string
    {
        $changed = $payment->reconciliation_status !== $status || $payment->reconciliation_code !== $code;
        $payment->forceFill(['reconciliation_status' => $status, 'reconciliation_code' => $code, 'reconciled_at' => now()])->save();
        if ($changed) {
            $this->audit->record(BillingAuditType::PaymentReconciled, $payment->user, $actor, [
                'payment' => $payment->uuid, 'status' => $status->value, 'code' => $code,
            ]);
        }

        return $code;
    }
}
