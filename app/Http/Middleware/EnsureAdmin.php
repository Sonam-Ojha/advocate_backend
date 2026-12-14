<?php

namespace App\Http\Middleware;

use App\Enums\AdminPermission;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminSession;
use App\Services\Admin\TwoFactor\TwoFactor;
use App\Services\Auth\AuthSession;
use App\Support\Api\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * `admin:<permission>` on every Super Admin console route (Phase 16, D3; SUPER_ADMIN_REQUIREMENTS §9):
 *  - `admin:<module>.<action>` checks that AdminPermission; `admin:<module>` checks `<module>.view` for reads and
 *    `<module>.edit` for writes; `admin:any` only needs admin access (own session, re-authentication). Anything else is a
 *    programming error (deny by default).
 *  - web cookie session only: a mobile token is refused (403 admin_web_only) — Super Admin is web only;
 *  - an active `platform_admins` row (403 admin_access_required);
 *  - accounts that are also advocates / clients need the admin session from /auth/admin/login (403 admin_session_required);
 *  - Phase 19 (D2): the console opens only after the two-factor code. After the password the routes answer 403
 *    `two_factor_setup_required` (no confirmed secret) or `two_factor_required`; `admin:pending` (the two-factor routes and
 *    `GET admin/session`) admits that state;
 *  - every successful write is written to the admin audit log (unless the service already described it).
 */
class EnsureAdmin
{
    public function __construct(
        private readonly AdminAccess $access,
        private readonly AdminSession $session,
        private readonly AdminAudit $audit,
        private readonly TwoFactor $twoFactor,
    ) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $key = $this->resolve($request, $permission);
        $user = $request->user();
        if ($user === null) {
            return ApiResponse::error(__('api.unauthenticated'), 'unauthenticated', 401);
        }
        if (! AuthSession::isWebRequest($request)) {
            return ApiResponse::error(__('admin.errors.web_only'), 'admin_web_only', 403);
        }
        if ($this->access->for($user) === null) {
            return ApiResponse::error(__('admin.errors.access_required'), 'admin_access_required', 403);
        }
        if ($key === 'pending') {
            // Phase 19 (D2): the two-factor step and `GET admin/session` — the password was checked, the code not yet.
            if (! $this->session->valid($request, $user) && ! $this->session->isPending($request, $user)) {
                return ApiResponse::error(__('admin.errors.session_required'), 'admin_session_required', 403);
            }
        } elseif (! $this->session->valid($request, $user)) {
            // Phase 19 (D2): after the password, the console stays closed until the two-factor code.
            if ($this->twoFactor->appliesTo($user) && $this->session->isPending($request, $user)) {
                $admin = $this->access->for($user);

                return $admin?->hasTwoFactor()
                    ? ApiResponse::error(__('security.errors.two_factor_required'), 'two_factor_required', 403)
                    : ApiResponse::error(__('security.errors.two_factor_setup_required'), 'two_factor_setup_required', 403);
            }

            return ApiResponse::error(__('admin.errors.session_required'), 'admin_session_required', 403);
        }
        if (! in_array($key, ['any', 'pending'], true) && ! $this->access->can($user, $key)) {
            // A refused request by an admin is evidence too (D4): who tried what, without the request data.
            $this->audit->record($this->action($request), explode('.', $key)[0], $this->target($request), after: ['permission' => $key], result: 'refused');

            return ApiResponse::error(__('admin.errors.permission_denied'), 'permission_denied', 403, null, [], ['permission' => $key]);
        }

        $response = $next($request);

        if (! $request->isMethodSafe() && ! $this->audit->recordedThisRequest($request)) {
            $status = $response->getStatusCode();
            // Successful writes and server failures are recorded here; refusals by a service (4xx) are ordinary validation.
            if ($status < 400 || $status >= 500) {
                $reason = $request->input('reason');
                $this->audit->record(
                    $this->action($request),
                    in_array($key, ['any', 'pending'], true) ? 'admins' : explode('.', $key)[0],
                    $this->target($request),
                    reason: is_string($reason) ? $reason : null,
                    result: $status >= 500 ? 'failed' : 'succeeded',
                );
            }
        }

        return $response;
    }

    private function action(Request $request): string
    {
        return (string) ($request->route()?->getName() ?? $request->method().' '.$request->path());
    }

    /** @return array{type?: ?string, uuid?: string} The first route parameter that is (or has) a uuid. */
    private function target(Request $request): array
    {
        foreach ((array) $request->route()?->parameters() as $name => $value) {
            $candidate = is_object($value) && isset($value->uuid) ? (string) $value->uuid : (is_string($value) ? $value : null);
            if ($candidate !== null) {
                return ['type' => (string) $name, 'uuid' => $candidate];
            }
        }

        return [];
    }

    private function resolve(Request $request, string $permission): string
    {
        if ($permission === 'any' || $permission === 'pending') {
            return $permission;
        }
        if (! str_contains($permission, '.')) {
            $permission .= $request->isMethodSafe() ? '.view' : '.edit';
        }
        if (AdminPermission::tryFrom($permission) === null) {
            throw new InvalidArgumentException("Unknown admin permission [{$permission}].");
        }

        return $permission;
    }
}
