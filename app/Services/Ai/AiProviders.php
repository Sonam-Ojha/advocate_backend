<?php

namespace App\Services\Ai;

use App\Enums\AiProviderKey;
use App\Models\AiProvider;
use App\Models\AiSetting;
use App\Services\Ai\Drivers\ClaudeDriver;
use App\Services\Ai\Drivers\MockDriver;
use App\Services\Ai\Drivers\OllamaDriver;
use App\Services\Ai\Drivers\OpenAiDriver;

/**
 * Provider settings (Phase 09): the Super Admin's database rows, falling back
 * to .env, the default provider, the ordered fallback list and the driver of
 * each provider. Keys never leave this class except into a driver.
 */
class AiProviders
{
    public const DRIVERS = [
        'claude' => ClaudeDriver::class,
        'openai' => OpenAiDriver::class,
        'ollama' => OllamaDriver::class,
        'mock' => MockDriver::class,
    ];

    public function driver(AiProviderKey $key): AiDriver
    {
        return app(self::DRIVERS[$key->value]);
    }

    /** The provider's row, created on first use with .env-based defaults. */
    public function row(AiProviderKey $key): AiProvider
    {
        return AiProvider::query()->firstOrCreate(['key' => $key->value], [
            'enabled' => $key->value === config('legalworkspace.ai.driver')
                || in_array($key->value, (array) config('legalworkspace.ai.fallback_providers'), true),
        ]);
    }

    /** @return array<int, AiProvider> */
    public function rows(): array
    {
        return array_map(fn (AiProviderKey $key) => $this->row($key), AiProviderKey::available());
    }

    public function settings(AiProviderKey $key, ?AiProvider $row = null): AiProviderSettings
    {
        $row ??= $this->row($key);
        $env = (array) config('legalworkspace.ai.providers.'.$key->value, []);

        $dbKey = $row->api_key;
        $envKey = $env['api_key'] ?? null;
        $apiKey = $dbKey !== null && $dbKey !== '' ? $dbKey : ($envKey ?: null);
        $source = $dbKey !== null && $dbKey !== '' ? 'database' : ($envKey ? 'environment' : 'none');

        return new AiProviderSettings(
            key: $key,
            enabled: (bool) $row->enabled && ($key !== AiProviderKey::Mock || AiProviderKey::mockAllowed()),
            model: $row->model ?: ($env['model'] ?? null),
            baseUrl: $key->hasBaseUrl() ? ($row->base_url ?: ($env['base_url'] ?? null)) : 'mock://local',
            apiKey: $key->needsApiKey() ? $apiKey : null,
            apiKeySource: $key->needsApiKey() ? $source : 'none',
            timeoutSeconds: max(5, (int) ($row->timeout_seconds ?: config('legalworkspace.ai.timeout_seconds', 60))),
            connectTimeoutSeconds: max(1, (int) config('legalworkspace.ai.connect_timeout_seconds', 10)),
            inputPricePerMillion: $row->input_price_per_million,
            outputPricePerMillion: $row->output_price_per_million,
        );
    }

    /** Saved platform settings, or an unsaved row built from config. */
    public function platform(): AiSetting
    {
        // Read once per web request (a queue worker's request lives as long as the worker, so it never memoizes).
        $request = app()->bound('request') && (! app()->runningInConsole() || app()->runningUnitTests()) ? app('request') : null;
        $memo = $request?->attributes->get(AiSetting::MEMO);
        if ($memo instanceof AiSetting) {
            return $memo;
        }
        $row = $this->loadPlatform();
        $request?->attributes->set(AiSetting::MEMO, $row);

        return $row;
    }

    private function loadPlatform(): AiSetting
    {
        return AiSetting::query()->first() ?? new AiSetting([
            'default_provider' => config('legalworkspace.ai.driver'),
            'fallback_providers' => (array) config('legalworkspace.ai.fallback_providers'),
            'fallback_enabled' => true,
            'daily_request_limit' => self::limit(config('legalworkspace.ai.limits.daily_requests')),
            'monthly_request_limit' => self::limit(config('legalworkspace.ai.limits.monthly_requests')),
            'daily_token_limit' => self::limit(config('legalworkspace.ai.limits.daily_tokens')),
            'monthly_token_limit' => self::limit(config('legalworkspace.ai.limits.monthly_tokens')),
            'max_output_tokens' => (int) config('legalworkspace.ai.max_output_tokens', 2048),
        ]);
    }

    public function defaultProvider(): ?AiProviderKey
    {
        return $this->keyOrNull($this->platform()->default_provider);
    }

    /** @return array<int, AiProviderKey> */
    public function fallbackProviders(): array
    {
        $keys = array_map(fn ($value) => $this->keyOrNull($value), (array) $this->platform()->fallback_providers);

        return array_values(array_filter($keys));
    }

    /**
     * Providers to try for a chat, in order: the default, then the fallback
     * list (when fallback is on). Only enabled, fully configured providers.
     *
     * @return array<int, AiProviderSettings>
     */
    public function chain(): array
    {
        $order = array_filter([$this->defaultProvider()]);
        if ($this->platform()->fallback_enabled) {
            $order = [...$order, ...$this->fallbackProviders()];
        }

        $chain = [];
        foreach ($order as $key) {
            if (isset($chain[$key->value])) {
                continue;
            }
            $settings = $this->settings($key);
            if ($settings->isUsable()) {
                $chain[$key->value] = $settings;
            }
        }

        return array_values($chain);
    }

    public function maxOutputTokens(): int
    {
        return max(64, (int) ($this->platform()->max_output_tokens ?: config('legalworkspace.ai.max_output_tokens', 2048)));
    }

    private function keyOrNull(mixed $value): ?AiProviderKey
    {
        $key = is_string($value) ? AiProviderKey::tryFrom($value) : null;

        return $key !== null && in_array($key, AiProviderKey::available(), true) ? $key : null;
    }

    /** Config limit: empty = no limit (null), otherwise a non-negative integer. */
    public static function limit(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }

        return max(0, (int) $value);
    }
}
