<?php

namespace App\Http\Middleware;

use App\Services\Analytics\UsageTracking;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 17 (D14): after the response, records the signed-in user's activity day and the feature the call used. Cache only
 * (App\Services\Analytics\UsageBuffer): no database query is added to the request.
 */
class TrackUsage
{
    public function __construct(private readonly UsageTracking $tracking) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->tracking->track($request, $response);
    }
}
