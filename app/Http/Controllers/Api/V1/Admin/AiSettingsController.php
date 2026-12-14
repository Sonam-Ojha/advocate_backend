<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\AiProviderKey;
use App\Http\Controllers\Controller;
use App\Models\AiSetting;
use App\Services\Ai\AiProviders;
use App\Services\Ai\AiProviderSettings;
use App\Services\Features\FeatureGate;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Platform AI settings (Phase 09): default provider (provider switching),
 * ordered fallback providers, fallback on / off, default per-user daily and
 * monthly limits (empty = no limit) and the answer length.
 */
class AiSettingsController extends Controller
{
    public function __construct(private readonly AiProviders $providers) {}

    /** GET /api/v1/admin/ai/settings */
    public function show(): JsonResponse
    {
        return ApiResponse::success($this->payload());
    }

    /** PUT /api/v1/admin/ai/settings */
    public function update(Request $request): JsonResponse
    {
        $keys = array_map(fn (AiProviderKey $k) => $k->value, AiProviderKey::available());
        $data = $request->validate([
            'default_provider' => ['present', 'nullable', Rule::in($keys)],
            'fallback_providers' => ['present', 'array', 'max:'.count($keys)],
            'fallback_providers.*' => ['distinct', Rule::in($keys)],
            'fallback_enabled' => ['required', 'boolean'],
            'daily_request_limit' => ['present', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'monthly_request_limit' => ['present', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'daily_token_limit' => ['present', 'nullable', 'integer', 'min:0', 'max:1000000000'],
            'monthly_token_limit' => ['present', 'nullable', 'integer', 'min:0', 'max:10000000000'],
            'max_output_tokens' => ['required', 'integer', 'min:64', 'max:64000'],
        ]);

        $data['fallback_providers'] = array_values(array_filter(
            $data['fallback_providers'],
            fn ($key) => $key !== $data['default_provider'],
        ));

        $setting = AiSetting::query()->first() ?? new AiSetting;
        $setting->fill([...$data, 'updated_by' => $request->user()->id])->save();

        return ApiResponse::success($this->payload(), __('ai.settings_saved'));
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        $setting = $this->providers->platform();

        return [
            'saved' => $setting->exists,
            'default_provider' => $this->providers->defaultProvider()?->value,
            'fallback_providers' => array_map(fn (AiProviderKey $k) => $k->value, $this->providers->fallbackProviders()),
            'fallback_enabled' => (bool) $setting->fallback_enabled,
            'daily_request_limit' => $setting->daily_request_limit,
            'monthly_request_limit' => $setting->monthly_request_limit,
            'daily_token_limit' => $setting->daily_token_limit,
            'monthly_token_limit' => $setting->monthly_token_limit,
            'max_output_tokens' => $this->providers->maxOutputTokens(),
            'chain' => array_map(fn (AiProviderSettings $s) => $s->key->value, $this->providers->chain()),
            'timezone' => (string) config('legalworkspace.ai.timezone'),
            'feature_enabled' => app(FeatureGate::class)->globallyEnabled('ai_assistant'),
            'updated_at' => $setting->updated_at?->toIso8601String(),
        ];
    }
}
