<?php

namespace App\Services\Billing;

use App\Enums\BillingAuditType;
use App\Enums\ComplimentaryType;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Coupon;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Billing\Gateways\GatewayEvent;
use App\Services\Billing\Gateways\PaymentGateway;
use App\Services\Billing\Gateways\PaymentGatewayException;
use App\Services\Billing\Gateways\PaymentGateways;
use App\Support\Api\ApiAbort;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Starts a payment for a plan (Phase 11; Phase 17 D8–D10, docs/PAYMENT_ARCHITECTURE.md): a `created` payment row with
 * the amounts fixed on the server at that moment, and the gateway order. Nothing is activated here: only a verified
 * webhook or a server-side status check (PaymentWebhooks) does that. The same endpoint serves a first purchase, a
 * renewal and an upgrade (immediate, with the proration credit of group A's SubscriptionChanges).
 *
 *  - `request_id` (client idempotency key, unique per advocate): the same key returns the same payment; a key reused
 *    for a different plan or coupon is refused (`request_id_reused`). A retry after a failure uses a new key.
 *  - The Android and iOS apps cannot buy (D9, `store_billing_required`); purchases follow group A's free launch settings
 *    and plan availability (PlanCatalog::purchaseRefusal()).
 *  - A coupon is checked and reserved with its row locked (CouponEngine). When nothing is left to pay (a 100 % coupon,
 *    or an upgrade covered by the credit) the payment is settled without a gateway (`coupon` / `credit`) through the
 *    same webhook path, so activation, invoice and audit are identical.
 */
class Checkout
{
    public function __construct(
        private readonly PaymentGateways $gateways,
        private readonly ComplimentaryAccessManager $complimentary,
        private readonly BillingAuditLog $audit,
        private readonly PaymentPricing $pricing,
        private readonly CouponEngine $coupons,
        private readonly PaymentWebhooks $webhooks,
    ) {}

    /**
     * @param  array{request_id?: ?string, coupon?: ?string, platform?: string}  $options
     * @return array{payment: Payment, checkout: array<string, mixed>, reused: bool}
     */
    public function start(User $user, SubscriptionPlan $plan, array $options = []): array
    {
        $requestId = isset($options['request_id']) && $options['request_id'] !== '' ? (string) $options['request_id'] : null;
        $couponCode = isset($options['coupon']) && trim((string) $options['coupon']) !== '' ? Coupon::normalize((string) $options['coupon']) : null;
        $platform = (string) ($options['platform'] ?? 'web');

        if ($requestId !== null && ($existing = $this->existing($user, $requestId)) !== null) {
            return $this->reuse($existing, $plan, $couponCode);
        }

        if (in_array($platform, PaymentGateways::STORE_PLATFORMS, true)) {
            $this->refuse('store_billing_required', 403);
        }
        if ($this->complimentary->current($user)?->type === ComplimentaryType::Lifetime) {
            ApiAbort::with(__('billing.errors.complimentary_lifetime'), 'complimentary_lifetime', 422);
        }
        if (Subscription::query()->where('user_id', $user->id)->where('status', SubscriptionStatus::Suspended->value)->exists()) {
            $this->refuse('subscription_suspended', 422);
        }

        $preview = $this->pricing->preview($user, $plan);
        if ($preview['is_free']) {
            $this->refuse('plan_is_free', 422);
        }
        if ($preview['refusal'] !== null) {
            $this->refuse($preview['refusal'], 422);
        }
        $version = $preview['version'];
        $gateway = $this->gateways->forPlatform($platform);

        // A first look without locks (fast refusal, and the gateway check before anything is written).
        $couponDiscount = 0;
        if ($couponCode !== null) {
            $couponDiscount = $this->couponDiscount($couponCode, $user, $plan, $version->currency, $this->pricing->couponBase($version), false)['discount'];
        }
        if ($this->pricing->quote($version, $preview['credit_minor'], $couponDiscount)['payable_minor'] > 0 && $gateway === null) {
            ApiAbort::with(__('billing.errors.payments_unavailable'), 'payments_unavailable', 503);
        }

        try {
            $payment = DB::transaction(function () use ($user, $plan, $version, $preview, $couponCode, $requestId, $platform, $gateway) {
                $coupon = null;
                $discount = 0;
                if ($couponCode !== null) {
                    ['coupon' => $coupon, 'discount' => $discount] = $this->couponDiscount($couponCode, $user, $plan, $version->currency, $this->pricing->couponBase($version), true);
                }
                $quote = $this->pricing->quote($version, $preview['credit_minor'], $discount);
                $free = $quote['payable_minor'] === 0;
                if (! $free && $gateway === null) {
                    ApiAbort::with(__('billing.errors.payments_unavailable'), 'payments_unavailable', 503);
                }
                $renewal = Subscription::query()->where('user_id', $user->id)->where('status', SubscriptionStatus::Active)->exists();

                $payment = Payment::query()->create([
                    'user_id' => $user->id,
                    'subscription_plan_id' => $plan->id,
                    'plan_version_id' => $version->id,
                    'request_id' => $requestId,
                    'platform' => $platform,
                    'gateway' => $free ? ($coupon !== null ? 'coupon' : 'credit') : $gateway->key(),
                    'status' => PaymentStatus::Created,
                    'purpose' => $preview['kind'] === 'upgrade' ? 'upgrade' : ($renewal ? 'renewal' : 'new'),
                    'base_minor' => $quote['base_minor'],
                    'discount_minor' => $quote['discount_minor'] + $quote['extra_discount_minor'] + $quote['credit_minor'],
                    'coupon_id' => $coupon?->id,
                    'coupon_code' => $coupon?->code,
                    'coupon_discount_minor' => $quote['extra_discount_minor'],
                    'credit_minor' => $quote['credit_minor'],
                    'tax_minor' => $quote['tax_minor'],
                    'amount_minor' => $quote['payable_minor'],
                    'currency' => $quote['currency'],
                    'plan_snapshot' => [
                        'code' => $plan->code,
                        'name' => $plan->name,
                        'name_hi' => $plan->name_hi,
                        'billing_cycle' => $version->billing_cycle->value,
                        'duration_months' => $version->duration_months,
                        'duration_unit' => $version->duration_unit->value,
                        'duration_days' => $version->duration_days,
                        'discount_percent' => $version->discount_percent,
                        'version' => $version->version,
                    ],
                ]);
                if ($coupon !== null) {
                    $this->coupons->reserve($coupon, $user, $payment, $quote['extra_discount_minor']);
                }

                return $payment;
            });
        } catch (UniqueConstraintViolationException) {
            // The same request_id arrived twice at once: the other request made the payment.
            $existing = $requestId !== null ? $this->existing($user, $requestId) : null;
            if ($existing === null) {
                throw new \RuntimeException('Payment could not be created.');
            }

            return $this->reuse($existing, $plan, $couponCode);
        }

        $this->audit->record(BillingAuditType::PaymentCreated, $user, $user, array_filter([
            'payment' => $payment->uuid,
            'plan' => $plan->code,
            'plan_version' => $version->version,
            'gateway' => $payment->gateway,
            'amount_minor' => $payment->amount_minor,
            'currency' => $payment->currency,
            'purpose' => $payment->purpose,
            'coupon' => $payment->coupon_code,
            'credit_minor' => $payment->credit_minor ?: null,
        ], fn ($v) => $v !== null));

        if ($payment->amount_minor === 0) {
            return ['payment' => $this->settleWithoutGateway($payment)->setRelation('plan', $plan), 'checkout' => ['mode' => $payment->gateway], 'reused' => false];
        }

        return ['payment' => $this->createOrder($payment, $gateway)->setRelation('plan', $plan), 'checkout' => $payment->checkout_data ?? [], 'reused' => false];
    }

    private function createOrder(Payment $payment, PaymentGateway $gateway): Payment
    {
        try {
            $order = $gateway->createOrder($payment);
        } catch (PaymentGatewayException $e) {
            Log::warning('Payment order could not be created.', ['gateway' => $gateway->key(), 'error' => $e->errorCode]);
            DB::transaction(function () use ($payment, $e) {
                $payment->forceFill(['status' => PaymentStatus::Failed, 'failure_code' => $e->errorCode, 'failed_at' => now()])->save();
                $this->coupons->release($payment, 'gateway_error');
            });
            ApiAbort::with(__('billing.errors.payments_unavailable'), 'payments_unavailable', 503);
        }

        $payment->forceFill(['gateway_order_id' => $order->orderId, 'checkout_data' => $order->checkout])->save();

        return $payment;
    }

    /** Nothing to pay: settled through the webhook path (signature-free, server-made event; same activation and invoice). */
    private function settleWithoutGateway(Payment $payment): Payment
    {
        $payment->forceFill(['gateway_order_id' => $payment->gateway.'_'.$payment->uuid, 'checkout_data' => ['mode' => $payment->gateway]])->save();
        $this->webhooks->process($payment->gateway, new GatewayEvent(
            'settle:'.$payment->uuid, GatewayEvent::SUCCEEDED, (string) $payment->gateway_order_id,
            $payment->gateway.'_'.$payment->uuid, 0, $payment->currency,
        ), (string) json_encode(['settle' => $payment->uuid]));

        return $payment->refresh()->load('invoice');
    }

    /** @return array{coupon: ?Coupon, discount: int} */
    private function couponDiscount(string $code, User $user, SubscriptionPlan $plan, string $currency, int $amount, bool $lock): array
    {
        $coupon = $this->coupons->find($code, $lock);
        if ($coupon === null) {
            $this->refuse('coupon_invalid', 422);
        }
        $result = $this->coupons->evaluate($coupon, $user, $plan, $amount, $currency);
        if ($result['refusal'] !== null) {
            $this->refuse($result['refusal'], 422);
        }

        return ['coupon' => $coupon, 'discount' => $result['discount_minor']];
    }

    private function existing(User $user, string $requestId): ?Payment
    {
        return Payment::query()->with(['plan', 'invoice'])->where('user_id', $user->id)->where('request_id', $requestId)->first();
    }

    /** @return array{payment: Payment, checkout: array<string, mixed>, reused: bool} */
    private function reuse(Payment $payment, SubscriptionPlan $plan, ?string $couponCode): array
    {
        if ($payment->subscription_plan_id !== $plan->id || $payment->coupon_code !== $couponCode) {
            $this->refuse('request_id_reused', 409);
        }

        return ['payment' => $payment, 'checkout' => $payment->status->isOpen() ? ($payment->checkout_data ?? []) : [], 'reused' => true];
    }

    private function refuse(string $code, int $status): never
    {
        ApiAbort::with(__('payments_admin.errors.'.$code), $code, $status);
    }
}
