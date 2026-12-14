<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes every API request negotiate JSON so validation errors, redirects and
 * exceptions are always rendered as the JSON envelope, never as HTML. A client
 * that asked for server-sent events (AI streaming, Phase 10) is remembered in
 * the `accepts_event_stream` request attribute; errors stay JSON.
 */
class ForceJsonResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('accepts_event_stream', str_contains((string) $request->headers->get('Accept'), 'text/event-stream'));
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
