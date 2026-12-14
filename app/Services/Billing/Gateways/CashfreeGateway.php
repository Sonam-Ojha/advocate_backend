<?php

namespace App\Services\Billing\Gateways;

use App\Models\Payment;
use App\Models\PaymentRefund;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Cashfree Payments (Phase 17 D8, prepared server driver; docs/PAYMENT_ARCHITECTURE.md). PG API with the
 * `x-api-version` header (CASHFREE_API_VERSION, 2023-08-01 by default):
 *
 *  - order: POST /orders (our order id `lw_<payment uuid hex>`, amount in rupees, currency); the client opens the
 *    Cashfree checkout with the returned `payment_session_id` (public);
 *  - status: GET /orders/{order_id} and /orders/{order_id}/payments;
 *  - refund: POST /orders/{order_id}/refunds (our `refund_id`), GET /orders/{order_id}/refunds/{refund_id};
 *  - webhooks: `x-webhook-signature` = base64(HMAC-SHA256(`x-webhook-timestamp` . raw body, client secret)); payment,
 *    refund and dispute events; the timestamp is the event time (replay protection).
 *
 * Keys only in `.env` (CASHFREE_CLIENT_ID, CASHFREE_CLIENT_SECRET); without both the gateway is unavailable. No account
 * exists: it is never called against the real service (tests use Http::fake). Open point for go-live (owner): Cashfree's
 * order API asks for `customer_details.customer_phone`; this driver sends only an opaque customer id (no name, email or
 * phone), as every driver here does, so the owner decides what is shared before Cashfree is switched on.
 */
class CashfreeGateway implements PaymentGateway
{
    public function key(): string
    {
        return 'cashfree';
    }

    public function available(): bool
    {
        return $this->configured();
    }

    public function configured(): bool
    {
        return $this->config('client_id') !== '' && $this->config('client_secret') !== '';
    }

    public function sandbox(): bool
    {
        return false;
    }

    /** Our order id for a payment: letters, digits and `_` only, under Cashfree's 45-character limit. */
    public static function orderIdFor(Payment $payment): string
    {
        return 'lw_'.str_replace('-', '', (string) $payment->uuid);
    }

    public function createOrder(Payment $payment): GatewayOrder
    {
        if (! $this->available()) {
            throw new PaymentGatewayException('gateway_unavailable');
        }
        $orderId = self::orderIdFor($payment);
        $data = $this->send('post', '/orders', [
            'order_id' => $orderId,
            'order_amount' => self::decimal($payment->amount_minor),
            'order_currency' => $payment->currency,
            // Opaque id only: no name, email or phone (see the class note).
            'customer_details' => ['customer_id' => 'lw_'.substr(hash('sha256', (string) $payment->user_id.'|'.config('app.key')), 0, 32)],
            'order_note' => 'Subscription '.$payment->uuid,
            'order_tags' => ['payment' => (string) $payment->uuid],
        ]);
        $session = (string) ($data['payment_session_id'] ?? '');
        if ($session === '' || (string) ($data['order_id'] ?? '') !== $orderId) {
            throw new PaymentGatewayException('gateway_rejected');
        }

        return new GatewayOrder($orderId, [
            'mode' => 'cashfree',
            'order_id' => $orderId,
            // Public by design: the Cashfree checkout needs it; the client secret never leaves the server.
            'payment_session_id' => $session,
            'amount' => $payment->amount_minor,
            'currency' => $payment->currency,
        ]);
    }

    public function parseWebhook(Request $request): ?GatewayEvent
    {
        $body = (string) $request->getContent();
        $signature = (string) $request->header('x-webhook-signature', '');
        $timestamp = (string) $request->header('x-webhook-timestamp', '');
        $secret = $this->config('client_secret');

        if ($secret === '' || $signature === '' || $timestamp === ''
            || ! hash_equals(base64_encode(hash_hmac('sha256', $timestamp.$body, $secret, true)), $signature)) {
            throw new PaymentGatewayException('invalid_signature');
        }

        $data = json_decode($body, true);
        if (! is_array($data)) {
            return null;
        }
        $type = (string) ($data['type'] ?? '');
        $payload = (array) ($data['data'] ?? []);
        $eventId = 'cf_'.hash('sha256', $timestamp.$body);
        $occurredAt = ctype_digit($timestamp) ? (int) (strlen($timestamp) > 10 ? intdiv((int) $timestamp, 1000) : (int) $timestamp) : null;

        if (in_array($type, ['PAYMENT_SUCCESS_WEBHOOK', 'PAYMENT_FAILED_WEBHOOK', 'PAYMENT_USER_DROPPED_WEBHOOK'], true)) {
            $order = (array) ($payload['order'] ?? []);
            $payment = (array) ($payload['payment'] ?? []);
            if (empty($order['order_id'])) {
                return null;
            }
            $success = $type === 'PAYMENT_SUCCESS_WEBHOOK';

            return new GatewayEvent(
                $eventId,
                $success ? GatewayEvent::SUCCEEDED : GatewayEvent::FAILED,
                (string) $order['order_id'],
                isset($payment['cf_payment_id']) ? (string) $payment['cf_payment_id'] : null,
                isset($payment['payment_amount']) ? self::minor($payment['payment_amount']) : null,
                isset($payment['payment_currency']) ? strtoupper((string) $payment['payment_currency']) : null,
                $success ? null : mb_substr((string) ($payload['error_details']['error_code'] ?? ($type === 'PAYMENT_USER_DROPPED_WEBHOOK' ? 'user_dropped' : 'payment_failed')), 0, 80),
                $occurredAt,
            );
        }

        if ($type === 'REFUND_STATUS_WEBHOOK') {
            $refund = (array) ($payload['refund'] ?? []);
            $status = (string) ($refund['refund_status'] ?? '');
            $eventType = match ($status) {
                'SUCCESS' => GatewayEvent::REFUND_SUCCEEDED,
                'CANCELLED', 'FAILED' => GatewayEvent::REFUND_FAILED,
                default => null,
            };
            if ($eventType === null || empty($refund['refund_id'])) {
                return null;
            }

            return new GatewayEvent(
                $eventId, $eventType, (string) ($refund['order_id'] ?? ''),
                isset($refund['cf_payment_id']) ? (string) $refund['cf_payment_id'] : null,
                isset($refund['refund_amount']) ? self::minor($refund['refund_amount']) : null,
                isset($refund['refund_currency']) ? strtoupper((string) $refund['refund_currency']) : null,
                $eventType === GatewayEvent::REFUND_FAILED ? 'refund_'.strtolower($status) : null,
                $occurredAt,
                refundId: (string) $refund['refund_id'],
            );
        }

        if (str_starts_with($type, 'DISPUTE_')) {
            $dispute = (array) ($payload['dispute'] ?? []);
            $order = (array) ($payload['order_details'] ?? []);
            if (empty($dispute['dispute_id']) || empty($order['order_id'])) {
                return null;
            }
            $raw = strtoupper((string) ($dispute['dispute_status'] ?? ''));

            return new GatewayEvent(
                $eventId, GatewayEvent::DISPUTE, (string) $order['order_id'],
                isset($payload['payment_details']['cf_payment_id']) ? (string) $payload['payment_details']['cf_payment_id'] : null,
                isset($dispute['dispute_amount']) ? self::minor($dispute['dispute_amount']) : null,
                isset($order['order_currency']) ? strtoupper((string) $order['order_currency']) : null,
                null,
                $occurredAt,
                disputeId: (string) $dispute['dispute_id'],
                disputeStatus: match (true) {
                    str_contains($raw, 'WON') => 'won',
                    str_contains($raw, 'LOST') => 'lost',
                    str_contains($raw, 'CLOSED') || $type === 'DISPUTE_CLOSED' => 'closed',
                    str_contains($raw, 'REVIEW') || str_contains($raw, 'DOCS') => 'under_review',
                    default => 'open',
                },
                reasonCode: isset($dispute['reason_code']) ? mb_substr((string) $dispute['reason_code'], 0, 80) : null,
            );
        }

        return null;
    }

    public function fetchStatus(Payment $payment): GatewayPaymentStatus
    {
        if (! $this->available()) {
            throw new PaymentGatewayException('gateway_unavailable');
        }
        $orderId = rawurlencode((string) $payment->gateway_order_id);
        $order = $this->send('get', '/orders/'.$orderId);
        $amount = isset($order['order_amount']) ? self::minor($order['order_amount']) : null;
        $currency = isset($order['order_currency']) ? strtoupper((string) $order['order_currency']) : null;

        return match ((string) ($order['order_status'] ?? '')) {
            'PAID' => $this->paidStatus($orderId, $amount, $currency),
            'ACTIVE' => new GatewayPaymentStatus(GatewayPaymentStatus::CREATED, $amount, $currency),
            'EXPIRED', 'TERMINATED' => new GatewayPaymentStatus(GatewayPaymentStatus::FAILED, $amount, $currency, null, 'order_expired'),
            'TERMINATION_REQUESTED' => new GatewayPaymentStatus(GatewayPaymentStatus::PENDING, $amount, $currency),
            default => new GatewayPaymentStatus(GatewayPaymentStatus::UNKNOWN, $amount, $currency),
        };
    }

    private function paidStatus(string $orderId, ?int $amount, ?string $currency): GatewayPaymentStatus
    {
        $payments = $this->send('get', '/orders/'.$orderId.'/payments');
        $success = collect($payments)->first(fn ($item) => is_array($item) && ($item['payment_status'] ?? null) === 'SUCCESS');

        return new GatewayPaymentStatus(
            GatewayPaymentStatus::PAID,
            is_array($success) && isset($success['payment_amount']) ? self::minor($success['payment_amount']) : $amount,
            $currency,
            is_array($success) && isset($success['cf_payment_id']) ? (string) $success['cf_payment_id'] : null,
        );
    }

    public function refund(Payment $payment, PaymentRefund $refund): GatewayRefund
    {
        RealGatewayGuard::ensureRefundsAllowed($this->available());
        $refundId = 'lwr_'.str_replace('-', '', (string) $refund->uuid);
        $data = $this->send('post', '/orders/'.rawurlencode((string) $payment->gateway_order_id).'/refunds', [
            'refund_amount' => self::decimal($refund->amount_minor),
            'refund_id' => $refundId,
            'refund_note' => 'Refund '.Str::limit((string) $refund->uuid, 36, ''),
        ]);

        return $this->refundAnswer($data, $refundId);
    }

    public function refundStatus(Payment $payment, PaymentRefund $refund): GatewayRefund
    {
        if (! $this->available()) {
            throw new PaymentGatewayException('gateway_unavailable');
        }
        $refundId = (string) $refund->gateway_refund_id;
        if ($refundId === '') {
            throw new PaymentGatewayException('refund_reference_missing');
        }

        return $this->refundAnswer($this->send('get', '/orders/'.rawurlencode((string) $payment->gateway_order_id).'/refunds/'.rawurlencode($refundId)), $refundId);
    }

    /** @param  array<string, mixed>  $data */
    private function refundAnswer(array $data, string $refundId): GatewayRefund
    {
        return match ((string) ($data['refund_status'] ?? '')) {
            'SUCCESS' => new GatewayRefund($refundId, GatewayRefund::SUCCEEDED),
            'CANCELLED', 'FAILED' => new GatewayRefund($refundId, GatewayRefund::FAILED, 'refund_'.strtolower((string) $data['refund_status'])),
            default => new GatewayRefund($refundId, GatewayRefund::PENDING),
        };
    }

    /** Minor units → the decimal amount Cashfree expects (499.00). */
    public static function decimal(int $minor): float
    {
        return round($minor / 100, 2);
    }

    /** Cashfree's decimal amount → minor units, without accumulating float error. */
    public static function minor(mixed $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<int|string, mixed>
     */
    private function send(string $method, string $path, array $body = []): array
    {
        try {
            $request = Http::withHeaders([
                'x-client-id' => $this->config('client_id'),
                'x-client-secret' => $this->config('client_secret'),
                'x-api-version' => $this->config('api_version') ?: '2023-08-01',
            ])->acceptJson()->timeout(max(1, (int) config('legalworkspace.subscriptions.gateways.cashfree.timeout', 15)));
            $url = rtrim($this->config('base_url'), '/').$path;
            $response = $method === 'get' ? $request->get($url) : $request->post($url, $body);
        } catch (ConnectionException) {
            throw new PaymentGatewayException('gateway_unreachable');
        }
        if (! $response->successful()) {
            throw new PaymentGatewayException(match (true) {
                $response->status() === 401 => 'gateway_auth_failed',
                $response->status() === 404 => 'gateway_not_found',
                $response->status() === 429 => 'gateway_rate_limited',
                $response->serverError() => 'gateway_unreachable',
                default => 'gateway_rejected',
            });
        }

        return (array) $response->json();
    }

    private function config(string $key): string
    {
        return (string) config("legalworkspace.subscriptions.gateways.cashfree.{$key}", '');
    }
}
