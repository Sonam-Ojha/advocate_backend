<?php

namespace App\Http\Middleware;

use App\Services\Courts\CourtSettings;
use App\Support\Api\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Court tracker endpoints exist only while the feature is switched on (FEATURE_COURT_TRACKER). */
class EnsureCourtTracker
{
    public function __construct(private readonly CourtSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->settings->enabled($request->user())) {
            return ApiResponse::error(__('courts.disabled'), 'court_tracker_disabled', 404);
        }

        return $next($request);
    }
}
