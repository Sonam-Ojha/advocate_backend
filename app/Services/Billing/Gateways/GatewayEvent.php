<?php

namespace App\Services\Billing\Gateways;

/**
 * A verified webhook event (or a server-side status check, PaymentReconciliation), reduced to what payment processing
 * needs. Phase 17 adds refund and dispute events, the event time (replay protection) and their references.
 */
final class GatewayEvent
{
    public const SUCCEEDED = 'payment.succeeded';

    public const FAILED = 'payment.failed';

    // Phase 17 group B.
    public const REFUND_SUCCEEDED = 'refund.succeeded';

    public const REFUND_FAILED = 'refund.failed';

    /** A dispute was opened or changed; `disputeStatus` says where it stands (App\Enums\DisputeStatus value). */
    public const DISPUTE = 'payment.dispute';

    public function __construct(
        public readonly string $eventId,
        public readonly string $type,
        public readonly string $orderId,
        public readonly ?string $paymentId = null,
        public readonly ?int $amountMinor = null,
        public readonly ?string $currency = null,
        public readonly ?string $failureCode = null,
        /** Unix time the provider created the event (null = not given; then only the event id protects against replays). */
        public readonly ?int $occurredAt = null,
        public readonly ?string $refundId = null,
        public readonly ?string $disputeId = null,
        public readonly ?string $disputeStatus = null,
        public readonly ?string $reasonCode = null,
    ) {}

    public function isPayment(): bool
    {
        return in_array($this->type, [self::SUCCEEDED, self::FAILED], true);
    }

    public function isRefund(): bool
    {
        return in_array($this->type, [self::REFUND_SUCCEEDED, self::REFUND_FAILED], true);
    }
}
