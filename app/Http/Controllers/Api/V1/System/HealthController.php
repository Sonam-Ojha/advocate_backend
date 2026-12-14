<?php

namespace App\Http\Controllers\Api\V1\System;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

/**
 * GET /api/v1/health
 *
 * Reports real connectivity to the database, the cache store and Redis.
 * Error details are only included when APP_DEBUG is true.
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => $this->check(fn () => DB::connection()->select('select 1')),
            'cache' => $this->check(function () {
                $key = 'health:'.Str::random(8);
                Cache::put($key, 'ok', 10);
                $ok = Cache::pull($key) === 'ok';
                if (! $ok) {
                    throw new \RuntimeException('Cache round-trip failed.');
                }
            }),
            'redis' => $this->usesRedis()
                ? $this->check(fn () => Redis::connection()->ping())
                : ['status' => 'not_configured'],
        ];

        $healthy = collect($checks)->every(fn (array $c) => $c['status'] !== 'error');

        return ApiResponse::success([
            'status' => $healthy ? 'ok' : 'degraded',
            'version' => config('legalworkspace.api.current_version'),
            'checks' => $checks,
            'timestamp' => now()->toIso8601String(),
        ], status: $healthy ? 200 : 503);
    }

    /**
     * @return array{status: string, message?: string|null}
     */
    private function check(callable $probe): array
    {
        try {
            $probe();

            return ['status' => 'ok'];
        } catch (Throwable $e) {
            return [
                'status' => 'error',
                'message' => config('app.debug') ? $e->getMessage() : null,
            ];
        }
    }

    private function usesRedis(): bool
    {
        return in_array('redis', [
            config('cache.default'),
            config('queue.default'),
            config('session.driver'),
        ], true);
    }
}
