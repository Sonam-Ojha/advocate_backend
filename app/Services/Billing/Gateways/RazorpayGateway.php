<?php

namespace App\Services\Billing\Gateways;

use App\Models\Payment;
use App\Models\PaymentRefund;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Razorpay (Phase 11, prepared for a later go-live): Orders API for the
 * order and signed webhooks for the outcome. Keys come only from `.env`
 * (RAZORPAY_KEY_ID, RAZORPAY_KEY_SECRET, RAZORPAY_WEBHOOK_SECRET); without
 * all three the gateway is unavailable. No account has been opened and no
 * key exists yet: tests use Http::fake() and never call Razorpay. The
 * client-side checkout (Razorpay Checkout on web, the native SDK in the
 * app) is added together with the keys (see KNOWN_ISSUES).
 *
 * Webhook: `X-Razorpay-Signature` is HMAC-SHA256 of the raw body with the
 * webhook secret; `X-Razorpay-Event-Id` identifies the event (idempotency).
 *
 * Phase 17 (D8): status query (GET /orders/{id} + /orders/{id}/payments),
 * refunds (POST /payments/{id}/refund, GET /refunds/{id}), refund and dispute
 * webhooks (`refund.processed`, `refund.failed`, `payment.dispute.*`) and the
 * event time (`created_at`) for replay protection. Never called for real:
 * refunds are refused outside production and testing (Http::fake).
 */
class RazorpayGateway implements PaymentGateway
{
    public function key(): string
    {
        return 'razorpay';
    }

    public function available(): bool
    {
        return $this->configured();
    }

    public function configured(): bool
    {
        return $this->config('key_id') !== '' && $this->config('key_secret') !== '' && $this->config('webhook_secret') !== '';
    }

    public function sandbox(): bool
    {
        return false;
    }

    public function createOrder(Payment $payment): GatewayOrder
    {
        if (! $this->available()) {
            throw new PaymentGatewayException('gateway_unavailable');
        }

        try {
            $response = Http::withBasicAuth($this->config('key_id'), $this->config('key_secret'))
                ->acceptJson()
                ->timeout(max(1, (int) config('legalworkspace.subscriptions.gateways.razorpay.timeout', 15)))
                ->post(rtrim($this->config('base_url'), '/').'/orders', [
                    'amount' => $payment->amount_minor,
                    'currency' => $payment->currency,
                    'receipt' => $payment->uuid,
                    'notes' => ['payment' => $payment->uuid],
                ]);
        } catch (ConnectionException) {
            throw new PaymentGatewayException('gateway_unreachable');
        }

        $orderId = (string) $response->json('id', '');
        if (! $response->successful() || $orderId === '') {
            throw new PaymentGatewayException(match (true) {
                $response->status() === 401 => 'gateway_auth_failed',
                $response->status() === 429 => 'gateway_rate_limited',
                $response->serverError() => 'gateway_unreachable',
                default => 'gateway_rejected',
            });
        }

        return new GatewayOrder($orderId, [
            'mode' => 'razorpay',
            // The key id is public by design (the checkout needs it); the secret never leaves the server.
            'key_id' => $this->config('key_id'),
            'order_id' => $orderId,
            'amount' => $payment->amount_minor,
            'currency' => $payment->currency,
        ]);
    }

    public function parseWebhook(Request $request): ?GatewayEvent
    {
        $body = (string) $request->getContent();
        $signature = (string) $request->header('X-Razorpay-Signature', '');
        $secret = $this->config('webhook_secret');

        if ($secret === '' || $signature === '' || ! hash_equals(hash_hmac('sha256', $body, $secret), $signature)) {
            throw new PaymentGatewayException('invalid_signature');
        }

        $data = json_decode($body, true);
        if (! is_array($data)) {
            return null;
        }
        $event = (string) ($data['event'] ?? '');
        $entity = $data['payload']['payment']['entity'] ?? null;
        $eventId = (string) $request->header('X-Razorpay-Event-Id', '');
        $eventId = $eventId !== '' ? $eventId : hash('sha256', $body);
        $occurredAt = isset($data['created_at']) ? (int) $data['created_at'] : null;

        if (str_starts_with($event, 'refund.')) {
            return $this->refundEvent($event, $eventId, $occurredAt, $data['payload']['refund']['entity'] ?? null, is_array($entity) ? $entity : []);
        }
        if (str_starts_with($event, 'payment.dispute.')) {
            return $this->disputeEvent($event, $eventId, $occurredAt, $data['payload']['dispute']['entity'] ?? null, is_array($entity) ? $entity : []);
        }

        $type = match ($event) {
            'payment.captured', 'order.paid' => GatewayEvent::SUCCEEDED,
            'payment.failed' => GatewayEvent::FAILED,
            default => null,
        };
        if ($type === null || ! is_array($entity) || empty($entity['order_id'])) {
            return null;
        }

        // "payment.captured" and "order.paid" of one payment are one outcome: the payment id keeps them idempotent.
        return new GatewayEvent(
            $eventId,
            $type,
            (string) $entity['order_id'],
            isset($entity['id']) ? (string) $entity['id'] : null,
            isset($entity['amount']) ? (int) $entity['amount'] : null,
            isset($entity['currency']) ? strtoupper((string) $entity['currency']) : null,
            isset($entity['error_code']) ? mb_substr((string) $entity['error_code'], 0, 80) : null,
            $occurredAt,
        );
    }

    /** @param  array<string, mixed>  $payment */
    private function refundEvent(string $event, string $eventId, ?int $occurredAt, mixed $refund, array $payment): ?GatewayEvent
    {
        $type = match ($event) {
            'refund.processed' => GatewayEvent::REFUND_SUCCEEDED,
            'refund.failed' => GatewayEvent::REFUND_FAILED,
            default => null, // refund.created: the refund was already recorded as pending when it was requested
        };
        if ($type === null || ! is_array($refund) || empty($refund['id'])) {
            return null;
        }

        return new GatewayEvent(
            $eventId, $type, (string) ($payment['order_id'] ?? ''),
            isset($refund['payment_id']) ? (string) $refund['payment_id'] : null,
            isset($refund['amount']) ? (int) $refund['amount'] : null,
            isset($refund['currency']) ? strtoupper((string) $refund['currency']) : null,
            $type === GatewayEvent::REFUND_FAILED ? 'refund_failed' : null,
            $occurredAt,
            refundId: (string) $refund['id'],
        );
    }

    /** @param  array<string, mixed>  $payment */
    private function disputeEvent(string $event, string $eventId, ?int $occurredAt, mixed $dispute, array $payment): ?GatewayEvent
    {
        if (! is_array($dispute) || empty($dispute['id'])) {
            return null;
        }
        $status = match ($event) {
            'payment.dispute.created', 'payment.dispute.action_required' => 'open',
            'payment.dispute.under_review' => 'under_review',
            'payment.dispute.won' => 'won',
            'payment.dispute.lost' => 'lost',
            'payment.dispute.closed' => 'closed',
            default => null,
        };
        if ($status === null) {
            return null;
        }

        return new GatewayEvent(
            $eventId, GatewayEvent::DISPUTE, (string) ($payment['order_id'] ?? ''),
            isset($dispute['payment_id']) ? (string) $dispute['payment_id'] : (isset($payment['id']) ? (string) $payment['id'] : null),
            isset($dispute['amount']) ? (int) $dispute['amount'] : null,
            isset($dispute['currency']) ? strtoupper((string) $dispute['currency']) : null,
            null,
            $occurredAt,
            disputeId: (string) $dispute['id'],
            disputeStatus: $status,
            reasonCode: isset($dispute['reason_code']) ? mb_substr((string) $dispute['reason_code'], 0, 80) : null,
        );
    }

    public function fetchStatus(Payment $payment): GatewayPaymentStatus
    {
        if (! $this->available()) {
            throw new PaymentGatewayException('gateway_unavailable');
        }
        $order = $this->get('/orders/'.rawurlencode((string) $payment->gateway_order_id));
        $status = (string) ($order['status'] ?? '');
        if ($status !== 'paid') {
            return new GatewayPaymentStatus(match ($status) {
                'attempted' => GatewayPaymentStatus::PENDING,
                'created' => GatewayPaymentStatus::CREATED,
                default => GatewayPaymentStatus::UNKNOWN,
            }, isset($order['amount']) ? (int) $order['amount'] : null, isset($order['currency']) ? strtoupper((string) $order['currency']) : null);
        }

        // The captured payment of the order gives the payment id and the amount actually paid.
        $items = (array) ($this->get('/orders/'.rawurlencode((string) $payment->gateway_order_id).'/payments')['items'] ?? []);
        $captured = collect($items)->first(fn ($item) => is_array($item) && ($item['status'] ?? null) === 'captured');

        return new GatewayPaymentStatus(
            GatewayPaymentStatus::PAID,
            isset($order['amount_paid']) ? (int) $order['amount_paid'] : (isset($order['amount']) ? (int) $order['amount'] : null),
            isset($order['currency']) ? strtoupper((string) $order['currency']) : null,
            is_array($captured) && isset($captured['id']) ? (string) $captured['id'] : null,
        );
    }

    public function refund(Payment $payment, PaymentRefund $refund): GatewayRefund
    {
        RealGatewayGuard::ensureRefundsAllowed($this->available());
        if ((string) $payment->gateway_payment_id === '') {
            throw new PaymentGatewayException('payment_reference_missing');
        }
        $path = '/payments/'.rawurlencode((string) $payment->gateway_payment_id);
        // Idempotent (KNOWN_ISSUES #182): Razorpay does not de-duplicate on the receipt, and a request that timed out may have
        // been processed. Before sending, look for a refund of this payment that already carries our refund's uuid.
        $existing = $this->get($path.'/refunds?count=100');
        foreach ((array) ($existing['items'] ?? []) as $item) {
            if (is_array($item) && (($item['receipt'] ?? null) === $refund->uuid || (($item['notes']['refund'] ?? null) === $refund->uuid))) {
                return $this->refundAnswer($item);
            }
        }
        $response = $this->send('post', $path.'/refund', [
            'amount' => $refund->amount_minor,
            'speed' => 'normal',
            'receipt' => $refund->uuid,
            'notes' => ['refund' => $refund->uuid],
        ]);

        return $this->refundAnswer($response);
    }

    public function refundStatus(Payment $payment, PaymentRefund $refund): GatewayRefund
    {
        if (! $this->available()) {
            throw new PaymentGatewayException('gateway_unavailable');
        }
        if ((string) $refund->gateway_refund_id === '') {
            throw new PaymentGatewayException('refund_reference_missing');
        }

        return $this->refundAnswer($this->get('/refunds/'.rawurlencode((string) $refund->gateway_refund_id)));
    }

    /** @param  array<string, mixed>  $data */
    private function refundAnswer(array $data): GatewayRefund
    {
        $id = isset($data['id']) ? (string) $data['id'] : null;

        return match ((string) ($data['status'] ?? '')) {
            'processed' => new GatewayRefund($id, GatewayRefund::SUCCEEDED),
            'failed' => new GatewayRefund($id, GatewayRefund::FAILED, 'refund_failed'),
            default => new GatewayRefund($id, GatewayRefund::PENDING),
        };
    }

    /** @return array<string, mixed> */
    private function get(string $path): array
    {
        return $this->send('get', $path);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $body = []): array
    {
        try {
            $request = Http::withBasicAuth($this->config('key_id'), $this->config('key_secret'))->acceptJson()
                ->timeout(max(1, (int) config('legalworkspace.subscriptions.gateways.razorpay.timeout', 15)));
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
        return (string) config("legalworkspace.subscriptions.gateways.razorpay.{$key}", '');
    }
}
