<?php

namespace App\Services\Billing\Gateways;

/**
 * The configured payment gateway (Phase 11): BILLING_GATEWAY = none | mock |
 * razorpay | cashfree. A new provider is a PaymentGateway class added to
 * DRIVERS with its keys in `.env`. With "none" (the default) online payment
 * is simply not offered; the Super Admin can still activate subscriptions
 * manually.
 *
 * Phase 17 (D8, D9): the gateway is chosen per platform. The website (and
 * plain API clients) use BILLING_GATEWAY; the Android and iOS apps have no
 * purchase flow until Play Billing / StoreKit are integrated, so their
 * gateway is always `none` (docs/PAYMENT_ARCHITECTURE.md). `coupon` and
 * `credit` are not drivers: they mark payments of 0 settled without a gateway.
 */
class PaymentGateways
{
    /** @var array<string, class-string<PaymentGateway>> */
    public const DRIVERS = [
        'mock' => MockGateway::class,
        'razorpay' => RazorpayGateway::class,
        'cashfree' => CashfreeGateway::class,
    ];

    /** Payments of 0 settled without a gateway (a 100 % coupon, or an upgrade fully covered by the proration credit). */
    public const NO_GATEWAY = ['coupon', 'credit'];

    /** Platforms that may never start a purchase until store billing exists (D9). */
    public const STORE_PLATFORMS = ['android', 'ios'];

    public function configuredKey(): string
    {
        return (string) config('legalworkspace.subscriptions.gateway', 'none');
    }

    /** The active gateway, or null when none is configured or it is not usable here. */
    public function active(): ?PaymentGateway
    {
        $gateway = $this->driver($this->configuredKey());

        return $gateway !== null && $gateway->available() ? $gateway : null;
    }

    /** The gateway for a platform: web / api → the configured one; android / ios → none (store billing, D9). */
    public function forPlatform(string $platform): ?PaymentGateway
    {
        return in_array($platform, self::STORE_PLATFORMS, true) ? null : $this->active();
    }

    /** @return array<string, string> platform => gateway key */
    public function platformKeys(): array
    {
        return ['web' => $this->active()?->key() ?? 'none', 'android' => 'none', 'ios' => 'none'];
    }

    public function driver(string $key): ?PaymentGateway
    {
        $class = self::DRIVERS[$key] ?? null;

        return $class !== null ? app($class) : null;
    }

    /** @return array{gateway: string, available: bool, sandbox: bool} for the clients */
    public function payload(): array
    {
        $active = $this->active();

        return [
            'gateway' => $active?->key() ?? 'none',
            'available' => $active !== null,
            'sandbox' => $active instanceof MockGateway,
        ];
    }

    /**
     * Provider status for the Super Admin: configured or not, available here, sandbox, selected. Never a key.
     *
     * @return list<array{key: string, configured: bool, available: bool, sandbox: bool, selected: bool}>
     */
    public function providers(): array
    {
        $selected = $this->configuredKey();

        return array_map(function (string $key) use ($selected) {
            $driver = $this->driver($key);

            return [
                'key' => $key,
                'configured' => $driver->configured(),
                'available' => $driver->available(),
                'sandbox' => $driver->sandbox(),
                'selected' => $key === $selected,
            ];
        }, array_keys(self::DRIVERS));
    }
}
