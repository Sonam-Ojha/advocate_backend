<?php

namespace App\Enums;

/**
 * Court data providers (Phase 12, docs/COURT_TRACKER.md). A provider is only
 * ever a service the owner is authorized to use: no scraping, no CAPTCHA
 * bypass. Without one, court data is entered by hand.
 */
enum CourtProviderKey: string
{
    /** A JSON API the owner has been given access to (documented contract; never called a real service yet). */
    case AuthorizedApi = 'authorized_api';
    /** Development sandbox: made-up data that is always labelled as test data. Refused in production. */
    case Mock = 'mock';

    public function label(): string
    {
        return match ($this) {
            self::AuthorizedApi => 'Authorized court data API',
            self::Mock => 'Development sandbox',
        };
    }

    /** What data from this provider is: official court data, or sandbox test data. */
    public function source(): CourtDataSource
    {
        return $this === self::Mock ? CourtDataSource::Sandbox : CourtDataSource::Official;
    }

    public function needsApiKey(): bool
    {
        return $this === self::AuthorizedApi;
    }

    public function hasBaseUrl(): bool
    {
        return $this === self::AuthorizedApi;
    }

    public static function mockAllowed(): bool
    {
        return ! app()->environment('production');
    }

    /**
     * Providers the Super Admin can see, in the order they are tried.
     *
     * @return array<int, self>
     */
    public static function available(): array
    {
        return array_values(array_filter(self::cases(), fn (self $key) => $key !== self::Mock || self::mockAllowed()));
    }
}
