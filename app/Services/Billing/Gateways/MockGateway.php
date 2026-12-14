<?php

namespace App\Services\Billing\Gateways;

use App\Models\Payment;
use App\Models\PaymentRefund;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Development sandbox gateway (Phase 11): no money moves and no external
 * service is called. Orders are local ids, and events are JSON bodies
 * signed with HMAC-SHA256 exactly like a real gateway's webhooks, so the
 * whole payment path (signature check, idempotency, activation, invoice)
 * is exercised. Refused in production.
 *
 * Phase 17 (D8): a small sandbox ledger (cache) plays the gateway's own
 * record, so status checks, reconciliation and refunds can be simulated:
 * a sandbox event writes the order's outcome; refunds are accepted as
 * `pending` and reported `succeeded` on the next status check unless the
 * ledger was set otherwise (`setSandboxRefund()`, tests).
 */
class MockGateway implements PaymentGateway
{
    public const SIGNATURE_HEADER = 'X-Mock-Signature';

    private const LEDGER = 'billing:mock-gateway:';

    public function key(): string
    {
        return 'mock';
    }

    public function available(): bool
    {
        return ! app()->environment('production');
    }

    public function configured(): bool
    {
        return true;
    }

    public function sandbox(): bool
    {
        return true;
    }

    public function createOrder(Payment $payment): GatewayOrder
    {
        if (! $this->available()) {
            throw new PaymentGatewayException('gateway_unavailable');
        }

        return new GatewayOrder('mock_order_'.Str::lower(Str::random(20)), ['mode' => 'mock']);
    }

    public function parseWebhook(Request $request): ?GatewayEvent
    {
        $body = (string) $request->getContent();
        $signature = (string) $request->header(self::SIGNATURE_HEADER, '');

        if (! $this->available() || $signature === '' || ! hash_equals($this->sign($body), $signature)) {
            throw new PaymentGatewayException('invalid_signature');
        }

        $data = json_decode($body, true);
        $type = is_array($data) ? ($data['type'] ?? null) : null;
        $known = [GatewayEvent::SUCCEEDED, GatewayEvent::FAILED, GatewayEvent::REFUND_SUCCEEDED, GatewayEvent::REFUND_FAILED, GatewayEvent::DISPUTE];
        if (! in_array($type, $known, true) || empty($data['id']) || empty($data['order_id'])) {
            return null;
        }
        $string = fn (string $key) => isset($data[$key]) ? (string) $data[$key] : null;

        return new GatewayEvent(
            (string) $data['id'],
            $type,
            (string) $data['order_id'],
            $string('payment_id'),
            isset($data['amount']) ? (int) $data['amount'] : null,
            $string('currency'),
            $string('failure_code'),
            isset($data['created_at']) ? (int) $data['created_at'] : null,
            $string('refund_id'),
            $string('dispute_id'),
            $string('dispute_status'),
            $string('reason_code'),
        );
    }

    /** The JSON body of a sandbox event for a payment (development endpoint and tests). Records the outcome in the ledger. */
    public function eventBody(Payment $payment, bool $success, ?string $eventId = null, ?int $createdAt = null): string
    {
        $paymentId = 'mock_pay_'.Str::lower(Str::random(16));
        $this->setSandboxOrder((string) $payment->gateway_order_id, $success ? GatewayPaymentStatus::PAID : GatewayPaymentStatus::FAILED,
            $payment->amount_minor, $payment->currency, $paymentId);

        return (string) json_encode(array_filter([
            'id' => $eventId ?? 'mock_evt_'.Str::lower(Str::random(20)),
            'type' => $success ? GatewayEvent::SUCCEEDED : GatewayEvent::FAILED,
            'order_id' => $payment->gateway_order_id,
            'payment_id' => $paymentId,
            'amount' => $payment->amount_minor,
            'currency' => $payment->currency,
            'failure_code' => $success ? null : 'payment_declined',
            'created_at' => $createdAt ?? now()->getTimestamp(),
        ], fn ($value) => $value !== null));
    }

    /** The JSON body of a sandbox refund event (tests and the development flow). */
    public function refundEventBody(PaymentRefund $refund, bool $success, ?string $eventId = null): string
    {
        $payment = $refund->payment;

        return (string) json_encode(array_filter([
            'id' => $eventId ?? 'mock_evt_'.Str::lower(Str::random(20)),
            'type' => $success ? GatewayEvent::REFUND_SUCCEEDED : GatewayEvent::REFUND_FAILED,
            'order_id' => $payment->gateway_order_id,
            'payment_id' => $payment->gateway_payment_id,
            'refund_id' => $refund->gateway_refund_id,
            'amount' => $refund->amount_minor,
            'currency' => $refund->currency,
            'failure_code' => $success ? null : 'refund_declined',
            'created_at' => now()->getTimestamp(),
        ], fn ($value) => $value !== null));
    }

    /** The JSON body of a sandbox dispute event. */
    public function disputeEventBody(Payment $payment, string $disputeId, string $status, ?int $amountMinor = null, ?string $eventId = null): string
    {
        return (string) json_encode([
            'id' => $eventId ?? 'mock_evt_'.Str::lower(Str::random(20)),
            'type' => GatewayEvent::DISPUTE,
            'order_id' => $payment->gateway_order_id,
            'payment_id' => $payment->gateway_payment_id,
            'dispute_id' => $disputeId,
            'dispute_status' => $status,
            'reason_code' => 'sandbox_chargeback',
            'amount' => $amountMinor ?? $payment->amount_minor,
            'currency' => $payment->currency,
            'created_at' => now()->getTimestamp(),
        ]);
    }

    public function sign(string $body): string
    {
        return hash_hmac('sha256', $body, $this->secret());
    }

    public function fetchStatus(Payment $payment): GatewayPaymentStatus
    {
        $this->ensureAvailable();
        $entry = Cache::get(self::LEDGER.'order:'.$payment->gateway_order_id);
        if (! is_array($entry)) {
            return new GatewayPaymentStatus(GatewayPaymentStatus::CREATED);
        }

        return new GatewayPaymentStatus($entry['status'], $entry['amount'] ?? null, $entry['currency'] ?? null, $entry['payment_id'] ?? null,
            $entry['status'] === GatewayPaymentStatus::FAILED ? 'payment_declined' : null);
    }

    public function refund(Payment $payment, PaymentRefund $refund): GatewayRefund
    {
        $this->ensureAvailable();
        $id = 'mock_rfnd_'.Str::lower(Str::random(16));
        $outcome = Cache::get(self::LEDGER.'next-refund');
        Cache::forget(self::LEDGER.'next-refund');
        if ($outcome === GatewayRefund::FAILED) {
            return new GatewayRefund(null, GatewayRefund::FAILED, 'refund_declined');
        }
        Cache::put(self::LEDGER.'refund:'.$id, GatewayRefund::SUCCEEDED, now()->addDays(30));

        return new GatewayRefund($id, GatewayRefund::PENDING);
    }

    public function refundStatus(Payment $payment, PaymentRefund $refund): GatewayRefund
    {
        $this->ensureAvailable();
        $status = Cache::get(self::LEDGER.'refund:'.$refund->gateway_refund_id, GatewayRefund::PENDING);

        return new GatewayRefund($refund->gateway_refund_id, (string) $status, $status === GatewayRefund::FAILED ? 'refund_declined' : null);
    }

    /** Sandbox: what the "gateway" says about an order (tests simulate missed webhooks and mismatches with this). */
    public function setSandboxOrder(string $orderId, string $status, ?int $amountMinor = null, ?string $currency = null, ?string $paymentId = null): void
    {
        Cache::put(self::LEDGER.'order:'.$orderId, [
            'status' => $status, 'amount' => $amountMinor, 'currency' => $currency, 'payment_id' => $paymentId,
        ], now()->addDays(30));
    }

    /** Sandbox: the outcome the next status check reports for a refund (succeeded | failed | pending). */
    public function setSandboxRefund(string $gatewayRefundId, string $status): void
    {
        Cache::put(self::LEDGER.'refund:'.$gatewayRefundId, $status, now()->addDays(30));
    }

    /** Sandbox: the next refund request is declined straight away. */
    public function declineNextRefund(): void
    {
        Cache::put(self::LEDGER.'next-refund', GatewayRefund::FAILED, now()->addHour());
    }

    private function ensureAvailable(): void
    {
        if (! $this->available()) {
            throw new PaymentGatewayException('gateway_unavailable');
        }
    }

    private function secret(): string
    {
        $configured = (string) config('legalworkspace.subscriptions.gateways.mock.webhook_secret', '');

        return $configured !== '' ? $configured : hash_hmac('sha256', 'billing-mock-gateway', (string) config('app.key'));
    }
}
