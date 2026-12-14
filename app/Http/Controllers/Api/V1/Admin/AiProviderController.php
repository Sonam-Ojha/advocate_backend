<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\AiProviderKey;
use App\Http\Controllers\Controller;
use App\Models\AiProvider;
use App\Models\AiRequest;
use App\Services\Ai\AiEndpointGuard;
use App\Services\Ai\AiProviders;
use App\Support\Api\ApiResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Super Admin AI provider settings (Phase 09): enable / disable, model, base
 * URL, API key (write-only, stored encrypted, never returned), timeout and
 * prices for cost estimates, plus a connection test that spends no tokens.
 */
class AiProviderController extends Controller
{
    public function __construct(private readonly AiProviders $providers) {}

    /** GET /api/v1/admin/ai/providers */
    public function index(): JsonResponse
    {
        return ApiResponse::success([
            'providers' => array_map(fn (AiProvider $row) => $this->payload($row), $this->providers->rows()),
        ]);
    }

    /** PATCH /api/v1/admin/ai/providers/{provider} */
    public function update(Request $request, string $provider): JsonResponse
    {
        $key = $this->key($provider);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'model' => ['sometimes', 'nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9._:\/@-]+$/'],
            // Phase 16: no private, local or metadata addresses (SSRF), except the configured local Ollama address.
            'base_url' => ['sometimes', 'nullable', 'url:http,https', 'max:255', function (string $attribute, mixed $value, Closure $fail) use ($key) {
                $problem = is_string($value) ? app(AiEndpointGuard::class)->problem($key, $value) : null;
                if ($problem !== null) {
                    $fail(__('admin_platform.ai.endpoint_refused.'.$problem));
                }
            }],
            'api_key' => ['sometimes', 'nullable', 'string', 'min:8', 'max:500'],
            'clear_api_key' => ['sometimes', 'boolean'],
            'timeout_seconds' => ['sometimes', 'nullable', 'integer', 'min:5', 'max:600'],
            'input_price_per_million' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'output_price_per_million' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
        ]);

        $row = $this->providers->row($key);
        foreach (['enabled', 'model', 'timeout_seconds', 'input_price_per_million', 'output_price_per_million'] as $field) {
            if (array_key_exists($field, $data)) {
                $row->{$field} = is_string($data[$field]) ? (trim($data[$field]) ?: null) : $data[$field];
            }
        }
        if ($key->hasBaseUrl() && array_key_exists('base_url', $data)) {
            $row->base_url = $data['base_url'] ? rtrim(trim($data['base_url']), '/') : null;
        }
        if ($key->needsApiKey()) {
            if (! empty($data['clear_api_key'])) {
                $row->api_key = null;
            } elseif (isset($data['api_key']) && trim($data['api_key']) !== '') {
                $row->api_key = trim($data['api_key']);
            }
        }
        if ($row->isDirty(['model', 'base_url', 'api_key'])) {
            $row->last_tested_at = null;
            $row->last_test_status = null;
            $row->last_test_error = null;
        }
        $row->updated_by = $request->user()->id;
        $row->save();

        return ApiResponse::success($this->payload($row), __('ai.provider_saved'));
    }

    /** POST /api/v1/admin/ai/providers/{provider}/test */
    public function test(Request $request, string $provider): JsonResponse
    {
        $key = $this->key($provider);
        $row = $this->providers->row($key);
        $settings = $this->providers->settings($key, $row);

        $started = hrtime(true);
        $result = $this->providers->driver($key)->test($settings);
        $latency = (int) round((hrtime(true) - $started) / 1_000_000);

        $row->forceFill([
            'last_tested_at' => now(),
            'last_test_status' => $result->ok ? 'ok' : 'failed',
            'last_test_error' => $result->errorCode,
        ])->save();

        AiRequest::query()->create([
            'user_id' => $request->user()->id,
            'purpose' => AiRequest::PURPOSE_CONNECTION_TEST,
            'provider' => $key->value,
            'model' => $result->model ?? $settings->model,
            'status' => $result->ok ? 'succeeded' : 'failed',
            'error_code' => $result->errorCode,
            'latency_ms' => $latency,
            'created_at' => now(),
        ]);

        return ApiResponse::success([
            'ok' => $result->ok,
            'error_code' => $result->errorCode,
            'model' => $result->model,
            'latency_ms' => $latency,
            'provider' => $this->payload($row),
        ], $result->ok ? __('ai.test_ok') : __('ai.test_failed'));
    }

    /** @return array<string, mixed> */
    private function payload(AiProvider $row): array
    {
        $key = $row->key;
        $settings = $this->providers->settings($key, $row);
        $env = (array) config('legalworkspace.ai.providers.'.$key->value, []);

        return [
            'key' => $key->value,
            'label' => $key->label(),
            'enabled' => (bool) $row->enabled,
            'configured' => $settings->isConfigured(),
            'usable' => $settings->isUsable(),
            'external' => $settings->isExternal(),
            'model' => $row->model,
            'effective_model' => $settings->model,
            'default_model' => $env['model'] ?? null,
            'base_url' => $key->hasBaseUrl() ? $row->base_url : null,
            'effective_base_url' => $key->hasBaseUrl() ? $settings->baseUrl : null,
            'default_base_url' => $key->hasBaseUrl() ? ($env['base_url'] ?? null) : null,
            'needs_api_key' => $key->needsApiKey(),
            'has_api_key' => $settings->apiKey !== null,
            'api_key_source' => $settings->apiKeySource,
            'timeout_seconds' => $row->timeout_seconds,
            'effective_timeout_seconds' => $settings->timeoutSeconds,
            'input_price_per_million' => $row->input_price_per_million,
            'output_price_per_million' => $row->output_price_per_million,
            'cost_tracking' => match (true) {
                $key === AiProviderKey::Ollama => 'local',
                $key === AiProviderKey::Mock => 'none',
                $row->input_price_per_million !== null && $row->output_price_per_million !== null => 'estimate',
                default => 'none',
            },
            'last_tested_at' => $row->last_tested_at?->toIso8601String(),
            'last_test_status' => $row->last_test_status,
            'last_test_error' => $row->last_test_error,
            'updated_at' => $row->updated_at?->toIso8601String(),
        ];
    }

    private function key(string $provider): AiProviderKey
    {
        $key = AiProviderKey::tryFrom($provider);
        abort_unless($key !== null && in_array($key, AiProviderKey::available(), true), 404);

        return $key;
    }
}
