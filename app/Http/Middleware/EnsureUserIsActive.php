<?php

namespace App\Http\Middleware;

use App\Enums\PlatformRole;
use App\Services\Auth\AuthSession;
use App\Services\Auth\UserSessions;
use App\Support\Api\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out suspended or deactivated accounts on their next request, ends a client's website session (clients use the mobile
 * app only, #198; the app signs in with a token, the website with a session cookie), and (Phase 19, D3) ends a website
 * session that was ended elsewhere — "sign out everywhere", a password change or reset, the account's devices page or an
 * admin — with 401 `session_ended`. A website session without a `user_sessions` row gets one here (never a sign-out).
 */
class EnsureUserIsActive
{
    public function __construct(
        private readonly AuthSession $session,
        private readonly UserSessions $sessions,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $web = $user !== null && ! ($user->currentAccessToken() instanceof PersonalAccessToken);

        if ($user && ! $user->isActive()) {
            $this->session->end($request, UserSessions::ACCOUNT_INACTIVE);

            return ApiResponse::error(__('auth_api.account_inactive'), 'account_inactive', 403);
        }

        if ($web && $user->hasRole(PlatformRole::Client->value)) {
            $this->session->end($request);

            return ApiResponse::error(__('auth_api.client_app_only'), 'client_app_only', 403);
        }

        if ($web && $request->hasSession() && $this->sessions->check($request, $user) === UserSessions::CHECK_ENDED) {
            $this->session->end($request, UserSessions::SIGNED_OUT_ELSEWHERE);

            return ApiResponse::error(__('security.errors.session_ended'), 'session_ended', 401);
        }

        return $next($request);
    }
}
