<?php

namespace App\Http\Middleware;

use App\Support\Api\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks sign-in methods switched off in config:
 * `auth.method:email` (AUTH_EMAIL_PASSWORD_ENABLED) or `auth.method:otp` (AUTH_MOBILE_OTP_ENABLED).
 */
class EnsureAuthMethodEnabled
{
    public function handle(Request $request, Closure $next, string $method): Response
    {
        $enabled = match ($method) {
            'email' => (bool) config('legalworkspace.auth.email_password_enabled'),
            'otp' => (bool) config('legalworkspace.auth.mobile_otp_enabled'),
            default => false,
        };

        if (! $enabled) {
            return ApiResponse::error(__('auth_api.method_disabled'), 'auth_method_disabled', 403);
        }

        return $next($request);
    }
}
