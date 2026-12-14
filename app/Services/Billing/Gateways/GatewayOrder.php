<?php

namespace App\Services\Billing\Gateways;

/** A gateway order and the public values the client needs to open the gateway's checkout. */
final class GatewayOrder
{
    /**
     * @param  array<string, mixed>  $checkout  public values only (never a secret)
     */
    public function __construct(
        public readonly string $orderId,
        public readonly array $checkout = [],
    ) {}
}
