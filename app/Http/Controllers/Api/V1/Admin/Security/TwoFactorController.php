<?php

namespace App\Http\Controllers\Api\V1\Admin\Security;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\PlatformAdmin;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminSession;
use App\Services\Admin\TwoFactor\TwoFactor;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Two-factor authentication of console admins (Phase 19, D1, D2). `show`, `setup`, `confirm` and `verify` run in the
 * pending state after the password (`admin:pending`); the console opens (AdminSession::start) only after `confirm` or
 * `verify`. Codes, secrets and recovery codes are never logged or audited.
 */
class TwoFactorController extends Controller
{
    public function __construct(
        private readonly TwoFactor $twoFactor,
        private readonly AdminAccess $access,
        private readonly AdminSession $session,
        private readonly AdminAudit $audit,
    ) {}

    /** GET /api/v1/admin/two-factor */
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->session->twoFactorState($request, $request->user()));
    }

    /** POST /api/v1/admin/two-factor/setup — a new secret (unconfirmed) and its otpauth:// URI for the QR code. */
    public function setup(Request $request): JsonResponse
    {
        $user = $request->user();
        $result = $this->twoFactor->beginSetup($this->admin($request), $user);
        $this->audit->record('admin.two_factor.setup_started', 'admins', ['type' => 'user', 'uuid' => $user->uuid], actor: $user);

        return ApiResponse::success($result);
    }

    /** POST /api/v1/admin/two-factor/confirm {code} — turns two-factor on, opens the console, returns the recovery codes once. */
    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:16']]);
        $user = $request->user();
        $codes = $this->twoFactor->confirm($this->admin($request), $user, $data['code'], $request);
        $this->open($request);

        return ApiResponse::success([
            'recovery_codes' => $codes,
            'user' => UserResource::make($user->fresh())->resolve($request),
        ], __('security.messages.two_factor_enabled'));
    }

    /** POST /api/v1/admin/two-factor/verify {code} | {recovery_code} — the code step after the password; opens the console. */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'required_without:recovery_code', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ]);
        $user = $request->user();
        $admin = $this->admin($request);
        $method = $this->twoFactor->verify($admin, $user, $data['code'] ?? null, $data['recovery_code'] ?? null, $request);
        $this->open($request);
        $this->audit->record('admin.two_factor.verified', 'admins', ['type' => 'user', 'uuid' => $user->uuid], after: ['method' => $method], actor: $user);

        return ApiResponse::success([
            'method' => $method,
            'recovery_codes_left' => count((array) $admin->refresh()->two_factor_recovery_codes),
            'user' => UserResource::make($user->fresh())->resolve($request),
        ], __('auth_api.signed_in'));
    }

    /** POST /api/v1/admin/two-factor/recovery-codes (re-auth) — new recovery codes, shown once; the old ones stop working. */
    public function recoveryCodes(Request $request): JsonResponse
    {
        $codes = $this->twoFactor->regenerateRecoveryCodes($this->admin($request), $request->user());

        return ApiResponse::success(['recovery_codes' => $codes], __('security.messages.recovery_codes_regenerated'));
    }

    /** POST /api/v1/admin/admins/{admin}/reset-two-factor {reason} (re-auth) — Owner Admin only, never their own. */
    public function reset(Request $request, string $admin): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $actor = $request->user();
        if (! (bool) $this->access->for($actor)?->isOwner()) {
            ApiAbort::with(__('security.errors.owner_only'), 'owner_only', 403);
        }
        $target = PlatformAdmin::query()->with('user')->where('uuid', $admin)->first()
            ?? ApiAbort::with(__('security.errors.admin_not_found'), 'not_found', 404);
        if ($target->user_id === $actor->id) {
            ApiAbort::with(__('security.errors.not_yourself'), 'not_yourself', 403);
        }
        $this->twoFactor->reset($target, $actor, $data['reason']);

        return ApiResponse::success(null, __('security.messages.two_factor_reset'));
    }

    private function admin(Request $request): PlatformAdmin
    {
        return $this->access->for($request->user()) ?? ApiAbort::with(__('admin.errors.access_required'), 'admin_access_required', 403);
    }

    /** The console opens: a new session id (the privilege changed), then the admin flag. */
    private function open(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }
        $this->session->start($request, $request->user());
    }
}
