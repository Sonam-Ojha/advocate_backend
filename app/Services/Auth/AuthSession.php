<?php

namespace App\Services\Auth;

use App\Enums\AuthMethod;
use App\Enums\PlatformRole;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Notifications\Account\NewDeviceSignInNotification;
use App\Support\Api\ApiAbort;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Finishes a successful sign-in for either client type:
 *
 * - Web SPA (request from a SANCTUM_STATEFUL_DOMAINS origin): a regenerated,
 *   HTTP-only session cookie. No token is ever returned to the browser.
 * - Mobile app: a Sanctum personal access token with an expiry, which the app
 *   keeps in the device's secure storage.
 *
 * Every successful sign-in, and every refusal decided here, is recorded with
 * its method (AuthEvents) for Super Admin analytics.
 */
class AuthSession
{
    public function __construct(
        private readonly AuthEvents $events,
        private readonly UserSessions $sessions,
    ) {}

    public static function isWebRequest(Request $request): bool
    {
        return EnsureFrontendRequestsAreStateful::fromFrontend($request) && $request->hasSession();
    }

    /**
     * @return array<string, mixed>
     */
    public function start(Request $request, User $user, AuthMethod $method, bool $remember = false, bool $announceNewDevice = true, bool $registration = false): array
    {
        $isAdmin = $user->hasRole(PlatformRole::SuperAdmin->value);

        if (! $user->isActive()) {
            $this->events->loginFailed($method, AuthEvents::ACCOUNT_INACTIVE, $user, admin: $isAdmin);
            ApiAbort::with(__('auth_api.account_inactive'), 'account_inactive', 403);
        }

        $isWeb = self::isWebRequest($request);

        // Super Admin uses the web panel only (never a long-lived mobile token).
        if (! $isWeb && $isAdmin) {
            $this->events->loginFailed($method, AuthEvents::ADMIN_WEB_ONLY, $user, admin: true);
            ApiAbort::with(__('auth_api.admin_web_only'), 'admin_web_only', 403);
        }

        // Clients use the mobile app only (owner rule 2026-12-14, #198): no website session for them.
        if ($isWeb && $user->hasRole(PlatformRole::Client->value)) {
            $this->events->loginFailed($method, AuthEvents::CLIENT_APP_ONLY, $user);
            ApiAbort::with(__('auth_api.client_app_only'), 'client_app_only', 403);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        if ($isWeb) {
            Auth::guard('web')->login($user, $remember);
            $request->session()->regenerate();
            // Phase 19 (D3): a row the person (and admins) can see and end from elsewhere.
            $this->sessions->start($request, $user);
            $this->events->loginSucceeded($user, $method, $isAdmin, $registration);

            return ['user' => UserResource::make($user)->resolve($request)];
        }

        $expiresAt = now()->addMinutes((int) config('legalworkspace.auth.token_ttl_minutes'));
        $deviceName = trim((string) $request->input('device_name')) ?: (string) config('legalworkspace.auth.mobile_token_name');
        $deviceName = mb_substr($deviceName, 0, 100);
        $token = $user->createToken($deviceName, ['*'], $expiresAt);

        if ($announceNewDevice) {
            $user->notify(new NewDeviceSignInNotification($deviceName));
        }
        $this->events->loginSucceeded($user, $method, $isAdmin, $registration);

        return [
            'user' => UserResource::make($user)->resolve($request),
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /** Ends the current session (web; its `user_sessions` row is marked ended with $reason) or revokes the current token (mobile). */
    public function end(Request $request, string $reason = UserSessions::SIGNED_OUT): void
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();

            return;
        }

        $this->sessions->endCurrent($request, $reason);
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
