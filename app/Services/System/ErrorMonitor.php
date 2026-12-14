<?php

namespace App\Services\System;

use App\Enums\ErrorGroupStatus;
use App\Enums\ErrorSource;
use App\Enums\PlatformRole;
use App\Models\ErrorGroup;
use App\Models\ErrorOccurrence;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PDOException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Error monitoring (Phase 19, D9; docs/SYSTEM_OPERATIONS.md). `capture()` is called from the exception `report` hook (normal
 * logging continues); `captureClient()` from `POST client-errors` (website and app crash reports). Errors are grouped by a
 * fingerprint; every text is cleaned (ErrorText) before it is stored; an occurrence keeps the time, route, role, platform and app
 * version only (no request body, user id or IP). A new group, or a resolved group that comes back (regression), tells the admins
 * with `system.view`, at most once an hour per group. Crash reports come from a public endpoint, so they are limited further: at
 * most `client_new_groups_per_hour` new website / app groups an hour (later new ones are dropped; known groups keep counting) and
 * at most one notice per source per `notify_every_minutes` (made-up reports cannot flood the admins). Validation, authentication, authorization, 404, throttle, CSRF and other
 * 4xx exceptions are not captured. **Never throws**, and never captures its own failures (recursion guard).
 */
class ErrorMonitor
{
    private static bool $busy = false;

    public function __construct(private readonly SystemNotices $notices) {}

    public function shouldCapture(Throwable $e): bool
    {
        if (! (bool) config('legalworkspace.system.errors.capture', true)) {
            return false;
        }

        return ! match (true) {
            $e instanceof ValidationException,
            $e instanceof AuthenticationException,
            $e instanceof AuthorizationException,
            $e instanceof ModelNotFoundException,
            $e instanceof TokenMismatchException,
            $e instanceof HttpResponseException => true,
            $e instanceof HttpExceptionInterface => $e->getStatusCode() < 500 || $e->getStatusCode() === 503,
            default => false,
        };
    }

    /** A server exception. Returns the group, or null when it was skipped or could not be stored. */
    public function capture(Throwable $e): ?ErrorGroup
    {
        if (self::$busy || ! $this->shouldCapture($e)) {
            return null;
        }
        self::$busy = true;
        try {
            $request = $this->request();
            $file = $this->relative($e->getFile());
            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
            $route = $request?->route()?->getName();
            $route = is_string($route) ? (string) preg_replace('/^api\.v\d+\./', '', $route) : null;

            return $this->record(
                fingerprint: hash('sha256', implode('|', ['server', $e::class, $file, $e->getLine()])),
                source: ErrorSource::Server,
                group: [
                    'exception_class' => mb_substr($e::class, 0, 190),
                    'message' => ErrorText::clean($this->serverMessage($e)) ?: '(no message)',
                    'file' => mb_substr($file, 0, 255),
                    'line' => $e->getLine(),
                    'route_name' => $route === null ? null : mb_substr($route, 0, 150),
                    'method' => $request?->getMethod(),
                    'status_code' => $status,
                    'release' => $this->serverRelease(),
                ],
                occurrence: [
                    'route_name' => $route === null ? null : mb_substr($route, 0, 150),
                    'method' => $request?->getMethod(),
                    'role' => $this->role($request),
                    'platform' => $this->platform($request),
                    'app_version' => $this->appVersion($request),
                ],
            );
        } catch (Throwable $inner) {
            $this->quietly($inner);

            return null;
        } finally {
            self::$busy = false;
        }
    }

    /**
     * A crash report from the website or the app (already validated by the controller).
     *
     * @param  array{source: string, message: string, name?: ?string, stack?: ?string, route?: ?string, platform?: ?string, app_version?: ?string}  $report
     */
    public function captureClient(array $report, Request $request): ?ErrorGroup
    {
        if (self::$busy) {
            return null;
        }
        self::$busy = true;
        try {
            $source = ErrorSource::from($report['source']);
            $message = ErrorText::clean($report['message']) ?: '(no message)';
            $name = isset($report['name']) && $report['name'] !== '' ? mb_substr(ErrorText::clean($report['name'], 120), 0, 120) : null;
            $frame = $this->firstFrame($report['stack'] ?? null);
            $route = ErrorText::route($report['route'] ?? null);
            $platform = $report['platform'] ?? ($source === ErrorSource::Web ? 'web' : null);
            $version = $report['app_version'] ?? null;
            $fingerprint = hash('sha256', implode('|', [$source->value, (string) $name, ErrorText::shape($message), (string) $frame]));
            if ($this->clientGroupLimitReached($fingerprint)) {
                return null;
            }

            return $this->record(
                fingerprint: $fingerprint,
                source: $source,
                group: [
                    'exception_class' => $name,
                    'message' => $message,
                    'file' => $frame,
                    'line' => null,
                    'route_name' => $route,
                    'method' => null,
                    'status_code' => null,
                    'release' => $version,
                ],
                occurrence: [
                    'route_name' => $route,
                    'method' => null,
                    'role' => $this->role($request),
                    'platform' => $platform,
                    'app_version' => $version,
                ],
            );
        } catch (Throwable $inner) {
            $this->quietly($inner);

            return null;
        } finally {
            self::$busy = false;
        }
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  array<string, mixed>  $occurrence
     */
    private function record(string $fingerprint, ErrorSource $source, array $group, array $occurrence): ErrorGroup
    {
        $now = now();
        $existing = ErrorGroup::query()->where('fingerprint', $fingerprint)->first();
        $isNew = false;
        $regression = false;
        if ($existing === null) {
            try {
                $existing = ErrorGroup::query()->create([
                    ...$group, 'fingerprint' => $fingerprint, 'source' => $source, 'count' => 1,
                    'first_seen_at' => $now, 'last_seen_at' => $now, 'status' => ErrorGroupStatus::Open,
                ]);
                $isNew = true;
            } catch (UniqueConstraintViolationException) {
                $existing = ErrorGroup::query()->where('fingerprint', $fingerprint)->firstOrFail();
            }
        }
        if (! $isNew) {
            $regression = $existing->status === ErrorGroupStatus::Resolved;
            ErrorGroup::query()->whereKey($existing->id)->increment('count', 1, ['last_seen_at' => $now, 'updated_at' => $now]);
            $existing->forceFill([
                'route_name' => $existing->route_name ?? $group['route_name'],
                'release' => $group['release'] ?? $existing->release,
            ]);
            if ($regression) {
                $existing->forceFill(['status' => ErrorGroupStatus::Open, 'regressed_at' => $now, 'status_changed_at' => $now, 'status_changed_by' => null]);
            }
            $existing->save();
            $existing->refresh();
        }

        $perHour = (int) config('legalworkspace.system.errors.occurrences_per_hour', 100);
        if ($isNew || ErrorOccurrence::query()->where('error_group_id', $existing->id)->where('occurred_at', '>=', $now->copy()->subHour())->count() < $perHour) {
            ErrorOccurrence::query()->create([...$occurrence, 'error_group_id' => $existing->id, 'occurred_at' => $now]);
        }

        $every = (int) config('legalworkspace.system.errors.notify_every_minutes', 60);
        $notify = ($isNew || $regression)
            && ($existing->last_notified_at === null || $existing->last_notified_at->lt($now->copy()->subMinutes($every)))
            && ($source === ErrorSource::Server || Cache::add('system:error-alert:'.$source->value, true, $now->copy()->addMinutes(max(1, $every))));
        if ($notify) {
            $existing->forceFill(['last_notified_at' => $now])->save();
            $this->notices->errorGroup($existing, $regression);
        }

        return $existing;
    }

    /**
     * The text kept for a server error. A database error's message carries the SQL with its values (names, case titles, notes:
     * practice data the console must never show), so only the SQLSTATE and the SQL with `?` placeholders are kept (review M3).
     */
    private function serverMessage(Throwable $e): string
    {
        if ($e instanceof QueryException) {
            return 'Database error SQLSTATE['.$e->getCode().'] in: '.$e->getSql();
        }
        if ($e instanceof PDOException) {
            return 'Database error SQLSTATE['.$e->getCode().']';
        }

        return $e->getMessage();
    }

    /** A new crash-report group while `client_new_groups_per_hour` new website / app groups were already made this hour. */
    private function clientGroupLimitReached(string $fingerprint): bool
    {
        if (ErrorGroup::query()->where('fingerprint', $fingerprint)->exists()) {
            return false;
        }
        $limit = max(1, (int) config('legalworkspace.system.errors.client_new_groups_per_hour', 100));

        return ErrorGroup::query()->whereIn('source', [ErrorSource::Web->value, ErrorSource::App->value])
            ->where('first_seen_at', '>=', now()->subHour())->count() >= $limit;
    }

    private function request(): ?Request
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return null;
        }

        return app()->bound('request') ? app('request') : null;
    }

    private function role(?Request $request): string
    {
        try {
            $user = $request?->user();
            if (! $user instanceof User) {
                $user = $request?->user('sanctum');
            }
        } catch (Throwable) {
            $user = null;
        }
        if (! $user instanceof User) {
            return $request === null ? 'system' : 'guest';
        }
        try {
            return match (true) {
                $user->hasRole(PlatformRole::Advocate->value) => 'advocate',
                $user->hasRole(PlatformRole::Client->value) => 'client',
                default => 'admin',
            };
        } catch (Throwable) {
            return 'guest';
        }
    }

    private function platform(?Request $request): string
    {
        if ($request === null) {
            return 'server';
        }
        $header = strtolower((string) $request->header('X-App-Platform'));

        return in_array($header, ['android', 'ios'], true) ? $header : ($request->bearerToken() !== null ? 'app' : 'web');
    }

    private function appVersion(?Request $request): ?string
    {
        $version = (string) $request?->header('X-App-Version');

        return preg_match('/^\d{1,4}(\.\d{1,4}){0,3}$/', $version) === 1 ? $version : null;
    }

    private function serverRelease(): ?string
    {
        $release = (string) config('legalworkspace.api.current_version', '');

        return $release === '' ? null : mb_substr($release, 0, 40);
    }

    private function relative(string $file): string
    {
        $file = str_replace('\\', '/', $file);
        $base = str_replace('\\', '/', base_path()).'/';

        return str_starts_with($file, $base) ? substr($file, strlen($base)) : basename($file);
    }

    /** The first line of a stack that names a location, cleaned (no query strings or host details beyond the file name). */
    private function firstFrame(?string $stack): ?string
    {
        if ($stack === null || trim($stack) === '') {
            return null;
        }
        foreach (preg_split('/\R/', $stack) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && preg_match('/(at |@|\.(js|ts|tsx|jsx|bundle|mjs)\b|:\d+)/', $line) === 1) {
                // Keep the path only (no origin), so the same code on another host groups together.
                $line = (string) preg_replace('~[a-z][a-z0-9+.-]*://[^/\s)]+~i', '', $line);

                return mb_substr(ErrorText::clean($line, 255), 0, 255) ?: null;
            }
        }

        return null;
    }

    private function quietly(Throwable $inner): void
    {
        try {
            Log::warning('Error monitor could not store an error.', ['error' => class_basename($inner)]);
        } catch (Throwable) {
            // Nothing more to do.
        }
    }
}
