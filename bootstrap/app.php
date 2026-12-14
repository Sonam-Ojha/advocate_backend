<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureAuthMethodEnabled;
use App\Http\Middleware\EnsureCourtTracker;
use App\Http\Middleware\EnsureFeature;
use App\Http\Middleware\EnsurePlatformAvailable;
use App\Http\Middleware\EnsureSubscriptionAccess;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\ForceJsonResponse;
use App\Http\Middleware\RequireAdminReauth;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\TrackUsage;
use App\Services\Auth\AuthEvents;
use App\Services\System\ErrorMonitor;
use App\Support\Api\ApiResponse;
use App\Support\RateLimits;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\UnauthorizedException as PermissionUnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api/v1', 'middleware' => ['api', 'auth:sanctum', 'active']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sanctum SPA (cookie) authentication for the web frontend.
        $middleware->statefulApi();

        // Global so that even router-level errors (404/405) are localized.
        $middleware->prepend(SetLocale::class);
        $middleware->api(prepend: [ForceJsonResponse::class]);
        // Phase 17 (D14): activity days and feature usage, after the response, cache only.
        $middleware->api(append: [TrackUsage::class]);
        // Phase 18 (D4, D5): maintenance mode and the minimum app version.
        $middleware->api(append: [EnsurePlatformAvailable::class]);

        $middleware->throttleApi('api');

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'auth.method' => EnsureAuthMethodEnabled::class,
            'active' => EnsureUserIsActive::class,
            'subscription' => EnsureSubscriptionAccess::class,
            'court.tracker' => EnsureCourtTracker::class,
            'feature' => EnsureFeature::class,
            // Phase 16: Super Admin console (docs/ADMIN_SECURITY.md).
            'admin' => EnsureAdmin::class,
            'admin.reauth' => RequireAdminReauth::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isApi = fn (Request $request): bool => $request->is('api/*') || $request->expectsJson();

        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $isApi($request));

        // Phase 19 (D9): server errors go to the error monitor as well (cleaned, grouped); normal logging continues. The monitor
        // skips validation, auth, 404, throttle and other 4xx exceptions, never throws and never captures its own failures.
        $exceptions->report(function (Throwable $e): void {
            try {
                app(ErrorMonitor::class)->capture($e);
            } catch (Throwable) {
                // Error monitoring must never break error reporting.
            }
        });

        // Render every API error with the standard envelope.
        $exceptions->render(function (Throwable $e, Request $request) use ($isApi) {
            if (! $isApi($request)) {
                return null;
            }

            // Rate-limited sign-in and code requests count as refused attempts (Super Admin analytics).
            if ($e instanceof ThrottleRequestsException) {
                app(AuthEvents::class)->throttled($request);
                // Phase 19 (D5): refusals per limiter in the last 24 hours (cache counter, no ids) for the console.
                RateLimits::recordRefusal($request);
            }

            return match (true) {
                $e instanceof ValidationException => ApiResponse::error(
                    __('api.validation_failed'), 'validation_failed', 422, $e->errors(),
                ),
                $e instanceof AuthenticationException => ApiResponse::error(
                    __('api.unauthenticated'), 'unauthenticated', 401,
                ),
                $e instanceof AuthorizationException,
                $e instanceof AccessDeniedHttpException,
                $e instanceof PermissionUnauthorizedException => ApiResponse::error(
                    __('api.forbidden'), 'forbidden', 403,
                ),
                $e instanceof ModelNotFoundException,
                $e instanceof NotFoundHttpException => ApiResponse::error(
                    __('api.not_found'), 'not_found', 404,
                ),
                $e instanceof MethodNotAllowedHttpException => ApiResponse::error(
                    __('api.method_not_allowed'), 'method_not_allowed', 405, headers: $e->getHeaders(),
                ),
                // Expired session / missing XSRF cookie: the web app refreshes the cookie and retries.
                $e instanceof TokenMismatchException,
                $e instanceof HttpExceptionInterface && $e->getStatusCode() === 419 => ApiResponse::error(
                    __('api.csrf_mismatch'), 'csrf_mismatch', 419,
                ),
                $e instanceof ThrottleRequestsException => ApiResponse::error(
                    __('api.too_many_requests'), 'too_many_requests', 429, headers: $e->getHeaders(),
                ),
                $e instanceof HttpExceptionInterface => ApiResponse::error(
                    $e->getMessage() !== '' ? $e->getMessage() : __('api.http_error'),
                    'http_error', $e->getStatusCode(), headers: $e->getHeaders(),
                ),
                default => ApiResponse::error(
                    config('app.debug') ? $e->getMessage() : __('api.server_error'),
                    'server_error', 500,
                ),
            };
        });
    })->create();
