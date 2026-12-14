<?php

namespace Tests\Support;

use App\Models\AiProvider;
use App\Models\AiSetting;

/**
 * Phase 09 AI test setup: provider rows and platform settings without
 * touching .env. Real providers are never called (Http::fake / mock transport).
 */
trait AiTestHelpers
{
    /** @param  array<string, mixed>  $attributes */
    protected function aiProvider(string $key, array $attributes = []): AiProvider
    {
        return AiProvider::query()->updateOrCreate(['key' => $key], ['enabled' => true, ...$attributes]);
    }

    /**
     * @param  array<int, string>  $fallbacks
     * @param  array<string, mixed>  $attributes
     */
    protected function aiSettings(?string $default, array $fallbacks = [], array $attributes = []): AiSetting
    {
        AiSetting::query()->delete();

        return AiSetting::query()->create([
            'default_provider' => $default,
            'fallback_providers' => $fallbacks,
            'fallback_enabled' => true,
            'daily_request_limit' => null,
            'monthly_request_limit' => null,
            'daily_token_limit' => null,
            'monthly_token_limit' => null,
            'max_output_tokens' => 1024,
            ...$attributes,
        ]);
    }

    protected function useMockAi(): void
    {
        $this->aiProvider('mock');
        $this->aiSettings('mock');
    }
}
