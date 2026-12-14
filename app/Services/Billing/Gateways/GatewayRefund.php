<?php

namespace App\Services\Billing\Gateways;

/** The provider's answer about a refund (Phase 17 D8): pending | succeeded | failed. */
final class GatewayRefund
{
    public const PENDING = 'pending';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public function __construct(
        public readonly ?string $refundId,
        public readonly string $status,
        public readonly ?string $failureCode = null,
    ) {}
}
