<?php

namespace App\Services\Billing\Gateways;

/**
 * No real refund in development (Phase 17 §15): a real gateway driver refuses to send a refund outside production and the
 * automated tests (which use Http::fake and never reach the provider). The sandbox (mock) is the development path.
 */
final class RealGatewayGuard
{
    public static function ensureRefundsAllowed(bool $available): void
    {
        if (! $available) {
            throw new PaymentGatewayException('gateway_unavailable');
        }
        if (! app()->environment(['production', 'testing'])) {
            throw new PaymentGatewayException('refunds_disabled_in_development');
        }
    }
}
