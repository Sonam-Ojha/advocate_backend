<?php

namespace App\Http\Controllers\Api\V1\Admin\System;

use App\Http\Controllers\Controller;
use App\Models\HealthCheckRun;
use App\Services\Admin\AdminAudit;
use App\Services\System\SystemHealth;
use App\Services\System\SystemHeartbeat;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** System health in the console (Phase 19, D7): the latest run, a short history and "run now". Codes and numbers only. */
class SystemHealthController extends Controller
{
    public function __construct(private readonly SystemHealth $health, private readonly SystemHeartbeat $heartbeat, private readonly AdminAudit $audit) {}

    /** GET /api/v1/admin/system/health */
    public function index(): JsonResponse
    {
        return ApiResponse::success($this->payload());
    }

    /** POST /api/v1/admin/system/health/run */
    public function run(Request $request): JsonResponse
    {
        $run = $this->health->run('manual', $request->user());
        $this->audit->record('system.health.run', 'system', ['type' => 'health_check_run', 'uuid' => (string) $run->uuid],
            after: ['status' => $run->status->value]);

        return ApiResponse::success($this->payload(), __('system.health_run'));
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        $latest = HealthCheckRun::query()->latest('id')->first();
        $history = HealthCheckRun::query()->where('created_at', '>=', now()->subDay())->latest('id')->limit(288)
            ->get(['uuid', 'status', 'trigger', 'created_at'])
            ->map(fn (HealthCheckRun $r) => ['uuid' => $r->uuid, 'status' => $r->status->value, 'trigger' => $r->trigger, 'created_at' => $r->created_at?->toIso8601String()])
            ->all();

        return [
            'latest' => $latest === null ? null : $this->present($latest),
            'history' => $history,
            'checks' => SystemHealth::CHECKS,
            'heartbeat_at' => $this->heartbeat->last()?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function present(HealthCheckRun $run): array
    {
        return [
            'uuid' => $run->uuid,
            'status' => $run->status->value,
            'trigger' => $run->trigger,
            'checks' => $run->checks,
            'changes' => $run->changes ?? [],
            'duration_ms' => $run->duration_ms,
            'created_at' => $run->created_at?->toIso8601String(),
        ];
    }
}
