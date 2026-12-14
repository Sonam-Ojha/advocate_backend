<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminSession;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The admin session (Phase 16, D3): who am I in the console, re-authentication for sensitive actions, and leaving the console
 * without signing out of the advocate portal. The password is checked and never stored or logged.
 */
class AdminSessionController extends Controller
{
    public function __construct(
        private readonly AdminAccess $access,
        private readonly AdminSession $session,
        private readonly AdminAudit $audit,
    ) {}

    /** GET /api/v1/admin/session */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return ApiResponse::success([
            ...(array) $this->access->summary($user),
            // Phase 19 (D2): this route also answers while the two-factor step is open (`admin:pending`).
            'session_active' => $this->session->valid($request, $user, touch: false),
            'two_factor' => $this->session->twoFactorState($request, $user),
            'reauth_fresh' => $this->session->recentlyReauthenticated($request),
            'reauth_minutes' => (int) config('legalworkspace.admin.reauth_minutes', 10),
            'idle_minutes' => (int) config('legalworkspace.admin.session_idle_minutes', 30),
        ]);
    }

    /** POST /api/v1/admin/session/reauth {password} */
    public function reauth(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:255']]);
        $user = $request->user();
        if (! $this->session->reauthenticate($request, $user, $data['password'])) {
            $this->audit->record('admin.reauth', 'admins', ['type' => 'user', 'uuid' => $user->uuid], result: 'refused');

            return ApiResponse::error(__('admin.errors.reauth_failed'), 'reauth_failed', 422, ['password' => [__('admin.errors.reauth_failed')]]);
        }
        $this->audit->record('admin.reauth', 'admins', ['type' => 'user', 'uuid' => $user->uuid]);

        return ApiResponse::success(['reauth_fresh' => true], __('admin.messages.reauthenticated'));
    }

    /** POST /api/v1/admin/session/end — leave the console; the ordinary session stays. */
    public function end(Request $request): JsonResponse
    {
        $this->audit->record('admin.session_ended', 'admins', ['type' => 'user', 'uuid' => $request->user()->uuid]);
        $this->session->end($request);

        return ApiResponse::success(null, __('admin.messages.session_ended'));
    }
}
