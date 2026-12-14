<?php

namespace App\Services\Courts;

use App\Enums\CourtProviderKey;
use App\Models\CourtDataProvider;
use App\Models\CourtRequest;
use App\Models\User;
use App\Services\Courts\Drivers\AuthorizedApiDriver;
use App\Services\Courts\Drivers\MockCourtDriver;

/**
 * Court data providers (Phase 12): the Super Admin's rows, falling back to
 * .env, the driver of each provider and the one in use (the first enabled
 * and configured provider in CourtProviderKey order). With none in use court
 * data is entered by hand. Keys never leave this class except into a driver.
 */
class CourtProviders
{
    public const DRIVERS = [
        'authorized_api' => AuthorizedApiDriver::class,
        'mock' => MockCourtDriver::class,
    ];

    public function driver(CourtProviderKey $key): CourtDataDriver
    {
        return app(self::DRIVERS[$key->value]);
    }

    /** The provider's row, created on first use and switched off. */
    public function row(CourtProviderKey $key): CourtDataProvider
    {
        return CourtDataProvider::query()->firstOrCreate(['key' => $key->value], ['enabled' => false]);
    }

    /** @return array<int, CourtDataProvider> */
    public function rows(): array
    {
        return array_map(fn (CourtProviderKey $key) => $this->row($key), CourtProviderKey::available());
    }

    public function settings(CourtProviderKey $key, ?CourtDataProvider $row = null): CourtProviderSettings
    {
        $row ??= $this->row($key);
        $env = (array) config('legalworkspace.courts.providers.'.$key->value, []);

        $dbKey = $row->api_key;
        $envKey = $env['api_key'] ?? null;
        $apiKey = $dbKey !== null && $dbKey !== '' ? $dbKey : ($envKey ?: null);
        $source = $dbKey !== null && $dbKey !== '' ? 'database' : ($envKey ? 'environment' : 'none');

        return new CourtProviderSettings(
            key: $key,
            enabled: (bool) $row->enabled && ($key !== CourtProviderKey::Mock || CourtProviderKey::mockAllowed()),
            baseUrl: $key->hasBaseUrl() ? ($row->base_url ?: (($env['base_url'] ?? null) ?: null)) : null,
            apiKey: $key->needsApiKey() ? $apiKey : null,
            apiKeySource: $key->needsApiKey() ? $source : 'none',
            timeoutSeconds: max(3, min(60, (int) ($row->timeout_seconds ?: ($env['timeout'] ?? 15)))),
        );
    }

    /** The provider court data is fetched from, or null when court data is entered by hand. */
    public function active(): ?CourtProviderSettings
    {
        foreach (CourtProviderKey::available() as $key) {
            $row = CourtDataProvider::query()->where('key', $key->value)->first();
            if ($row === null) {
                continue;
            }
            $settings = $this->settings($key, $row);
            if ($settings->isUsable()) {
                return $settings;
            }
        }

        return null;
    }

    /**
     * Fetches a case from the provider and records the call (provider, result
     * and duration only: never the CNR or what came back).
     *
     * @throws CourtProviderException
     */
    public function caseByCnr(CourtProviderSettings $settings, string $cnr, ?User $user): CourtCaseData
    {
        $started = hrtime(true);
        $error = null;

        try {
            return $this->driver($settings->key)->caseByCnr($settings, $cnr);
        } catch (CourtProviderException $e) {
            $error = $e->errorCode;

            throw $e;
        } finally {
            $this->record($settings->key, CourtRequest::PURPOSE_CASE_STATUS, $error, $started, $user);
        }
    }

    public function record(CourtProviderKey $key, string $purpose, ?string $error, int $started, ?User $user): int
    {
        $latency = (int) round((hrtime(true) - $started) / 1_000_000);
        CourtRequest::query()->create([
            'user_id' => $user?->id,
            'provider' => $key->value,
            'purpose' => $purpose,
            'status' => $error === null ? 'succeeded' : 'failed',
            'error_code' => $error,
            'latency_ms' => $latency,
            'created_at' => now(),
        ]);

        return $latency;
    }
}
