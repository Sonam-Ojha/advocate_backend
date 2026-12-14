<?php

namespace App\Http\Controllers\Api\V1\Admin\System;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminSession;
use App\Services\Platform\AppSettings;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use App\Support\RateLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * System settings (Phase 19, D5, D6, D8; group `system`): rate limits, upload limits, security thresholds and the backup schedule.
 * Every change needs a reason and is audited; a critical change (sign-in, OTP, registration, password, admin and two-factor limits;
 * switching backups off) also needs a recent re-authentication, checked here because only some values of the route are critical.
 */
class SystemSettingsController extends Controller
{
    public function __construct(private readonly AppSettings $settings, private readonly AdminAudit $audit) {}

    /** GET /api/v1/admin/system/settings/{group} */
    public function show(string $group): JsonResponse
    {
        abort_unless(in_array($group, AppSettings::SYSTEM_GROUPS, true), 404);

        return ApiResponse::success($this->payload($group));
    }

    /** PUT /api/v1/admin/system/settings/{group} {values: {field: value}, reason} */
    public function update(Request $request, string $group, AdminSession $session): JsonResponse
    {
        $request->merge(['group' => $group]);
        $data = $request->validate([
            'group' => ['required', Rule::in(AppSettings::SYSTEM_GROUPS)],
            'values' => ['required', 'array'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        if ($this->settings->isCritical($group, $data['values']) && ! $session->recentlyReauthenticated($request)) {
            ApiAbort::with(__('admin.errors.reauth_required'), 'reauth_required', 403);
        }

        $change = $this->settings->update($group, $data['values'], $request->user());
        if ($change['after'] !== []) {
            $this->audit->record("system_settings.{$group}.updated", 'system', ['type' => 'app_settings', 'uuid' => null],
                $change['before'], $change['after'], $data['reason']);
        }

        return ApiResponse::success($this->payload($group), __('system.settings_saved'));
    }

    /** @return array<string, mixed> */
    private function payload(string $group): array
    {
        $fields = $this->settings->adminPayload([$group])[$group];
        if ($group === 'rate_limits') {
            $refusals = RateLimits::refusals24h();
            foreach ($fields as $field => $value) {
                $limiter = RateLimits::LIMITS[$field][3];
                $fields[$field]['limiter'] = $limiter;
                $fields[$field]['unit'] = str_ends_with($field, '_per_hour') ? 'hour' : 'minute';
                $fields[$field]['refusals_24h'] = $refusals[$limiter] ?? 0;
            }
        }

        return ['group' => $group, 'fields' => $fields];
    }
}
