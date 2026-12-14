<?php

namespace App\Http\Middleware;

use App\Services\Admin\AdminSession;
use App\Support\Api\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `admin.reauth`: sensitive admin actions (role and permission changes, suspensions, ownership transfer, bulk actions,
 * exports) need the password again within `legalworkspace.admin.reauth_minutes` (Phase 16, D3). The client answers a 403
 * `reauth_required` by asking for the password and calling POST /admin/session/reauth.
 */
class RequireAdminReauth
{
    public function __construct(private readonly AdminSession $session) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->session->recentlyReauthenticated($request)) {
            return ApiResponse::error(__('admin.errors.reauth_required'), 'reauth_required', 403);
        }

        return $next($request);
    }
}
