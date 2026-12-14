<?php

namespace App\Http\Controllers\Api\V1\Admin\Control;

use App\Http\Controllers\Controller;
use App\Services\Platform\Integrations\Integrations;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Integration management (Phase 18, D10). Every write needs `integrations.edit` and re-auth; credentials are write-only (the
 * response says whether a field is set, never its value). The check validates the configuration and never calls a provider.
 */
class IntegrationAdminController extends Controller
{
    public function __construct(private readonly Integrations $integrations) {}

    /** GET /api/v1/admin/integrations */
    public function index(): JsonResponse
    {
        return ApiResponse::success(['items' => $this->integrations->adminPayload()]);
    }

    /** PUT /api/v1/admin/integrations/{category} {enabled?, provider?, reason} (null = back to .env) */
    public function update(Request $request, string $category): JsonResponse
    {
        $this->known($category);
        $data = $request->validate([
            'enabled' => ['sometimes', 'nullable', 'boolean'],
            'provider' => ['sometimes', 'nullable', 'string', 'max:30'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $changes = array_intersect_key($data, array_flip(['enabled', 'provider']));
        if ($changes === []) {
            throw ValidationException::withMessages(['enabled' => __('integrations.errors.nothing_to_change')]);
        }
        $this->integrations->updateCategory($category, $changes, $data['reason'], $request->user());

        return ApiResponse::success(['items' => $this->integrations->adminPayload()], __('integrations.saved'));
    }

    /** PUT /api/v1/admin/integrations/{category}/{provider} {credentials?: {field: string|null}, settings?: {field: value|null}, reason} */
    public function updateProvider(Request $request, string $category, string $provider): JsonResponse
    {
        $this->known($category);
        $data = $request->validate([
            'credentials' => ['sometimes', 'array', 'max:10'],
            'credentials.*' => ['nullable', 'string', 'max:8000'],
            'settings' => ['sometimes', 'array', 'max:10'],
            'settings.*' => ['nullable', 'max:300'],
            'settings.port' => ['sometimes', 'nullable', 'integer', 'between:1,65535'],
            'settings.from_address' => ['sometimes', 'nullable', 'email:rfc'],
            'settings.host' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.-]+$/'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        foreach ((array) ($data['settings'] ?? []) as $field => $value) {
            if ($value !== null && ! is_scalar($value)) {
                throw ValidationException::withMessages(["settings.{$field}" => __('integrations.errors.unknown_field')]);
            }
        }
        $this->integrations->updateProvider($category, $provider, (array) ($data['credentials'] ?? []), (array) ($data['settings'] ?? []),
            $data['reason'], $request->user());

        return ApiResponse::success(['items' => $this->integrations->adminPayload()], __('integrations.saved'));
    }

    /** POST /api/v1/admin/integrations/{category}/check — configuration only, no provider call. */
    public function check(Request $request, string $category): JsonResponse
    {
        $this->known($category);
        $result = $this->integrations->check($category, $request->user());

        return ApiResponse::success([...$result, 'message' => __("integrations.checks.{$result['result']}")]);
    }

    private function known(string $category): void
    {
        if (! in_array($category, $this->integrations->categories(), true)) {
            abort(404);
        }
    }
}
