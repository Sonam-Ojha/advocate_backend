<?php

namespace App\Http\Middleware;

use App\Services\Admin\AdminAccess;
use App\Services\Platform\AppSettings;
use App\Support\Api\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Maintenance mode and the minimum app version (Phase 18, docs/PHASE_18_PLAN.md D4, D5). Appended to the `api` group.
 *
 * Always open: `config`, `health`, every `auth.*` route (so people can sign in and out and see the notice), public CMS pages,
 * crash reports (`client-errors`, Phase 19: a crash during maintenance is still worth knowing), broadcasting auth and the whole admin API (`admin.*`, `account.admin-invitations.*`: the console keeps working). While maintenance
 * is on, an active console admin may also use the rest of the API (to check the platform). Below the minimum version an app gets 426
 * `update_required`. Both answers carry the message in the request language and what the client needs to show its screen.
 */
class EnsurePlatformAvailable
{
    private const OPEN_NAMES = ['config', 'health', 'pages.index', 'pages.show', 'client-errors'];

    private const OPEN_PREFIXES = ['auth.', 'admin.', 'account.admin-invitations.'];

    public function __construct(private readonly AppSettings $settings, private readonly AdminAccess $admins) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->open($request)) {
            return $next($request);
        }

        if ($this->settings->maintenanceOn() && $this->admins->for($request->user('sanctum')) === null) {
            return ApiResponse::error($this->settings->maintenanceMessage(), 'maintenance', 503, meta: [
                'ends_at' => $this->settings->get('maintenance.ends_at'),
            ], headers: ['Retry-After' => '300']);
        }

        $platform = strtolower((string) $request->header('X-App-Platform'));
        $version = (string) $request->header('X-App-Version');
        if (in_array($platform, AppSettings::PLATFORMS, true) && preg_match('/^\d{1,4}(\.\d{1,4}){0,3}$/', $version) === 1) {
            $policy = $this->settings->versionPolicy($platform);
            if (is_string($policy['minimum']) && version_compare($version, $policy['minimum'], '<')) {
                return ApiResponse::error($this->settings->updateMessage(), 'update_required', 426, meta: $policy);
            }
        }

        return $next($request);
    }

    private function open(Request $request): bool
    {
        // Route names carry the version prefix (`api.v1.config`).
        $name = (string) preg_replace('/^api\.v\d+\./', '', (string) $request->route()?->getName());
        if (in_array($name, self::OPEN_NAMES, true) || str_contains($request->path(), 'broadcasting/auth')) {
            return true;
        }
        foreach (self::OPEN_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
