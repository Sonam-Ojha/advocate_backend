<?php

namespace App\Http\Controllers\Api\V1\Admin\Control;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminSession;
use App\Services\Platform\AppSettings;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * App control (Phase 18, docs/PHASE_18_PLAN.md D3–D6): maintenance mode, app versions, registration switches and support details.
 * Every change needs a reason and is written to the admin audit log; critical changes (maintenance on / off, minimum version,
 * registration off) also need a recent re-authentication, checked here because only some values of the same route are critical.
 */
class AppSettingsController extends Controller
{
    public function __construct(private readonly AppSettings $settings, private readonly AdminAudit $audit) {}

    /** GET /api/v1/admin/app-settings */
    public function index(): JsonResponse
    {
        return ApiResponse::success(['groups' => $this->settings->adminPayload(), 'public' => $this->settings->publicPayload()]);
    }

    /** PUT /api/v1/admin/app-settings/{group} {values: {field: value}, reason} */
    public function update(Request $request, string $group, AdminSession $session): JsonResponse
    {
        $request->merge(['group' => $group]);
        $data = $request->validate([
            'group' => ['required', Rule::in(AppSettings::GROUPS)],
            'values' => ['required', 'array'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        if ($this->settings->isCritical($group, $data['values']) && ! $session->recentlyReauthenticated($request)) {
            ApiAbort::with(__('admin.errors.reauth_required'), 'reauth_required', 403);
        }

        $change = $this->settings->update($group, $data['values'], $request->user());
        if ($change['after'] !== []) {
            $this->audit->record("app_settings.{$group}.updated", 'app_control', ['type' => 'app_settings', 'uuid' => null],
                $change['before'], $change['after'], $data['reason']);
        }

        return ApiResponse::success(['groups' => $this->settings->adminPayload(), 'public' => $this->settings->publicPayload()],
            __('platform.settings_saved'));
    }
}
