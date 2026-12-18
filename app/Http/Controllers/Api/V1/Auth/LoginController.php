<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\AuthMethod;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminSession;
use App\Services\Auth\AuthEvents;
use App\Services\Auth\AuthSession;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    public function __construct(
        private readonly AuthSession $session,
        private readonly AuthEvents $events,
        private readonly AdminAccess $admins,
        private readonly AdminSession $adminSession,
        private readonly AdminAudit $audit,
    ) {}

    /**
     * POST /api/v1/auth/login — advocates and clients (web session or mobile token).
     * Super Admins must use the admin sign-in.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $user = $this->attempt($request, admin: false);

        if ($user->hasRole(PlatformRole::SuperAdmin->value)) {
            $this->events->loginFailed(AuthMethod::Password, AuthEvents::ADMIN_SIGN_IN_REQUIRED, $user);
            ApiAbort::with(__('auth_api.admin_sign_in_required'), 'admin_sign_in_required', 403);
        }

        return ApiResponse::success($this->session->start($request, $user, AuthMethod::Password, $request->boolean('remember')), __('auth_api.signed_in'));
    }

    /**
     * POST /api/v1/auth/admin/login — Super Admin, web session only, stricter
     * rate limit, never "remember me", every attempt recorded (auth_events, portal "admin").
     */
    public function admin(LoginRequest $request): JsonResponse
    {
        if (! AuthSession::isWebRequest($request)) {
            $this->events->loginFailed(AuthMethod::Password, AuthEvents::ADMIN_WEB_ONLY, identifier: $request->validated('email'), admin: true);
            ApiAbort::with(__('auth_api.admin_web_only'), 'admin_web_only', 403);
        }

        $user = $this->attempt($request, admin: true);

        // Phase 16: console access is an active platform_admins row (bootstrap Super Admins get theirs on first use).
        if ($this->admins->for($user) === null) {
            // Same answer as wrong credentials: the admin sign-in never reveals other accounts.
            $this->events->loginFailed(AuthMethod::Password, AuthEvents::NOT_ADMIN, $user, admin: true);
            $this->fail();
        }

        $payload = $this->session->start($request, $user, AuthMethod::Password, false);
        $this->adminSession->start($request, $user);
        $this->audit->record('admin.sign_in', 'admins', ['type' => 'user', 'uuid' => $user->uuid], actor: $user);
        // The user payload was built before the admin state existed: rebuild it (`admin.session_active`).
        $payload['user'] = UserResource::make($user->fresh())->resolve($request);

        return ApiResponse::success($payload, __('auth_api.signed_in'));
    }

    private function attempt(LoginRequest $request, bool $admin): User
    {
        $user = User::query()->where('email', $request->validated('email'))->first();

        // Always run a hash check (dummy hash for unknown emails or OTP-only
        // accounts) so response timing does not reveal which emails exist.
        $hash = $user?->getAuthPassword() ?: '$2y$12$'.str_repeat('a', 53);
        $valid = Hash::check($request->validated('password'), $hash) && $user?->hasPassword();

        if (! $valid || ! $user) {
            // The account (if any) is linked so per-account failures can be counted; the hash covers unknown emails.
            $this->events->loginFailed(AuthMethod::Password, AuthEvents::INVALID_CREDENTIALS, $user, $request->validated('email'), $admin);
            $this->fail();
        }

        return $user;
    }

    private function fail(): never
    {
        throw ValidationException::withMessages(['email' => [__('auth.failed')]]);
    }
}
