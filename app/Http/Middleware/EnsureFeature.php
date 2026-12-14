<?php

namespace App\Http\Middleware;

use App\Services\Features\FeatureGate;
use App\Support\Api\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `feature:<key>`: the endpoints of a module answer 404 `feature_disabled` when the feature is off for the caller
 * (Phase 13 flags; since Phase 16 through FeatureGate: global setting, user / role / plan overrides) and 403
 * `verification_required` when it needs advocate verification the caller does not have yet.
 */
class EnsureFeature
{
    public function __construct(private readonly FeatureGate $features) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        $state = $this->features->state($feature, $request->user());
        if ($state['reason'] === FeatureGate::REASON_VERIFICATION) {
            return ApiResponse::error(__('admin_platform.verification_required'), 'verification_required', 403, null, [], ['feature' => $feature]);
        }
        if (! $state['enabled']) {
            return ApiResponse::error(__('api.feature_disabled'), 'feature_disabled', 404, null, [], ['feature' => $feature]);
        }

        return $next($request);
    }
}
