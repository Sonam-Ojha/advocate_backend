<?php

namespace App\Services\Billing\Gateways;

/** What the gateway's own record says about a payment's order (status query, Phase 17 D8). */
final class GatewayPaymentStatus
{
    public const PAID = 'paid';

    public const PENDING = 'pending';

    public const FAILED = 'failed';

    /** The order exists and nothing was attempted yet. */
    public const CREATED = 'created';

    public const UNKNOWN = 'unknown';

    public function __construct(
        public readonly string $status,
        public readonly ?int $amountMinor = null,
        public readonly ?string $currency = null,
        public readonly ?string $paymentId = null,
        public readonly ?string $failureCode = null,
    ) {}
}
