<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\CourtProviderKey;
use App\Http\Controllers\Controller;
use App\Models\CourtDataProvider;
use App\Models\CourtRequest;
use App\Services\Courts\CourtProviders;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Super Admin court data providers (Phase 12): enable / disable, base URL,
 * API key (write-only, stored encrypted, never returned), timeout and a
 * connection test. A provider is only ever a service the owner is authorized
 * to use; with none enabled court data is entered by hand.
 */
class CourtProviderController extends Controller
{
    public function __construct(private readonly CourtProviders $providers) {}

    /** GET /api/v1/admin/courts/providers */
    public function index(): JsonResponse
    {
        $active = $this->providers->active();

        return ApiResponse::success([
            'active' => $active?->key->value,
            'providers' => array_map(fn (CourtDataProvider $row) => $this->payload($row), $this->providers->rows()),
        ]);
    }

    /** PATCH /api/v1/admin/courts/providers/{provider} */
    public function update(Request $request, string $provider): JsonResponse
    {
        $key = $this->key($provider);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            // https only: the key travels in a header.
            'base_url' => ['sometimes', 'nullable', 'url:https', 'max:255'],
            'api_key' => ['sometimes', 'nullable', 'string', 'min:8', 'max:500'],
            'clear_api_key' => ['sometimes', 'boolean'],
            'timeout_seconds' => ['sometimes', 'nullable', 'integer', 'min:3', 'max:60'],
        ]);

        $row = $this->providers->row($key);
        foreach (['enabled', 'timeout_seconds'] as $field) {
            if (array_key_exists($field, $data)) {
                $row->{$field} = $data[$field];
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
        if ($row->isDirty(['base_url', 'api_key'])) {
            $row->last_tested_at = null;
            $row->last_test_status = null;
            $row->last_test_error = null;
        }
        $row->updated_by = $request->user()->id;
        $row->save();

        return ApiResponse::success($this->payload($row), __('courts.provider_saved'));
    }

    /** POST /api/v1/admin/courts/providers/{provider}/test */
    public function test(Request $request, string $provider): JsonResponse
    {
        $key = $this->key($provider);
        $row = $this->providers->row($key);
        $settings = $this->providers->settings($key, $row);

        $started = hrtime(true);
        $result = $this->providers->driver($key)->test($settings);
        $latency = $this->providers->record($key, CourtRequest::PURPOSE_CONNECTION_TEST, $result->ok ? null : ($result->errorCode ?? 'provider_error'), $started, $request->user());

        $row->forceFill([
            'last_tested_at' => now(),
            'last_test_status' => $result->ok ? 'ok' : 'failed',
            'last_test_error' => $result->errorCode,
        ])->save();

        return ApiResponse::success([
            'ok' => $result->ok,
            'error_code' => $result->errorCode,
            'latency_ms' => $latency,
            'provider' => $this->payload($row),
        ], $result->ok ? __('courts.test_ok') : __('courts.test_failed'));
    }

    /** @return array<string, mixed> */
    private function payload(CourtDataProvider $row): array
    {
        $key = $row->key;
        $settings = $this->providers->settings($key, $row);
        $env = (array) config('legalworkspace.courts.providers.'.$key->value, []);

        return [
            'key' => $key->value,
            'label' => $key->label(),
            'source' => $key->source()->value,
            'sandbox' => $key === CourtProviderKey::Mock,
            'enabled' => (bool) $row->enabled,
            'configured' => $settings->isConfigured(),
            'usable' => $settings->isUsable(),
            'has_base_url' => $key->hasBaseUrl(),
            'base_url' => $key->hasBaseUrl() ? $row->base_url : null,
            'effective_base_url' => $key->hasBaseUrl() ? $settings->baseUrl : null,
            'default_base_url' => $key->hasBaseUrl() ? (($env['base_url'] ?? null) ?: null) : null,
            'needs_api_key' => $key->needsApiKey(),
            'has_api_key' => $settings->apiKey !== null,
            'api_key_source' => $settings->apiKeySource,
            'timeout_seconds' => $row->timeout_seconds,
            'effective_timeout_seconds' => $settings->timeoutSeconds,
            'last_tested_at' => $row->last_tested_at?->toIso8601String(),
            'last_test_status' => $row->last_test_status,
            'last_test_error' => $row->last_test_error,
            'updated_at' => $row->updated_at?->toIso8601String(),
        ];
    }

    private function key(string $provider): CourtProviderKey
    {
        $key = CourtProviderKey::tryFrom($provider);
        abort_unless($key !== null && in_array($key, CourtProviderKey::available(), true), 404);

        return $key;
    }
}
