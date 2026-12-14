<?php

namespace App\Services\Billing\Gateways;

use App\Models\Payment;
use App\Models\PaymentRefund;
use Illuminate\Http\Request;

/**
 * A payment gateway (Phase 11; Phase 17 D8). Drivers are registered in PaymentGateways::DRIVERS and selected with
 * BILLING_GATEWAY (website only; the apps have no purchase flow, D9); their keys live only in `.env`. A driver throws
 * only PaymentGatewayException (with a stable code) and never logs or returns secrets. Real drivers are never called
 * against the real services in development or tests (Http::fake only).
 */
interface PaymentGateway
{
    public function key(): string;

    /** Configured and allowed in this environment? */
    public function available(): bool;

    /** Keys present (whatever the environment): for the admin's provider status page. */
    public function configured(): bool;

    /** A sandbox that moves no money (the mock gateway). */
    public function sandbox(): bool;

    /**
     * Creates the gateway order for a payment. Only the amount, currency
     * and our payment uuid are sent: no name, email or phone number.
     *
     * @throws PaymentGatewayException
     */
    public function createOrder(Payment $payment): GatewayOrder;

    /**
     * Verifies the webhook signature over the raw body and returns the
     * event, or null for a verified event this app does not act on.
     *
     * @throws PaymentGatewayException code `invalid_signature`
     */
    public function parseWebhook(Request $request): ?GatewayEvent;

    /**
     * Asks the gateway what its own record says about the payment's order (status verification, reconciliation).
     *
     * @throws PaymentGatewayException
     */
    public function fetchStatus(Payment $payment): GatewayPaymentStatus;

    /**
     * Asks the gateway to refund (part of) a captured payment. The answer is usually `pending`; success comes from the
     * provider (refundStatus() or a refund webhook).
     *
     * @throws PaymentGatewayException
     */
    public function refund(Payment $payment, PaymentRefund $refund): GatewayRefund;

    /** @throws PaymentGatewayException */
    public function refundStatus(Payment $payment, PaymentRefund $refund): GatewayRefund;
}
