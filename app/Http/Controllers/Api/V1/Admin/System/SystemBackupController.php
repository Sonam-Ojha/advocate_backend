<?php

namespace App\Http\Controllers\Api\V1\Admin\System;

use App\Enums\BackupStatus;
use App\Http\Controllers\Controller;
use App\Models\BackupRun;
use App\Services\Admin\AdminAudit;
use App\Services\Platform\AppSettings;
use App\Services\System\Backups;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Backups in the console (Phase 19, D8): the list, "back up now" (re-authentication, route middleware) and verify. No download and
 * no restore: a backup holds every practice's data; restore is the server procedure in docs/BACKUPS.md. Paths are never returned.
 */
class SystemBackupController extends Controller
{
    public function __construct(private readonly Backups $backups, private readonly AppSettings $settings, private readonly AdminAudit $audit) {}

    /** GET /api/v1/admin/system/backups?status=&type=&page= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(BackupStatus::values())],
            'type' => ['nullable', Rule::in(['database', 'files'])],
        ]);
        $page = BackupRun::query()->with('triggeredBy')
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->latest('id')->paginate(Paginated::perPage($request));
        $last = BackupRun::query()->with('triggeredBy')->where('type', 'database')->where('status', BackupStatus::Succeeded->value)->latest('id')->first();

        return ApiResponse::success([
            ...Paginated::make($page, fn (BackupRun $r) => $this->backups->payload($r)),
            'settings' => $this->settings->group('backups'),
            'in_progress' => $this->backups->inProgress(),
            'last_success' => $last === null ? null : $this->backups->payload($last),
            'driver' => (string) config('database.connections.'.(config('legalworkspace.system.backups.connection') ?: config('database.default')).'.driver'),
        ]);
    }

    /** POST /api/v1/admin/system/backups {reason?} — re-authentication required (route). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $run = $this->backups->queue($request->user());
        $this->audit->record('system.backup.requested', 'system', ['type' => 'backup_run', 'uuid' => (string) $run->uuid],
            after: ['status' => $run->status->value, 'type' => $run->type], reason: $data['reason'] ?? null);

        return ApiResponse::success($this->backups->payload($run->load('triggeredBy')), __('system.backup_requested'), 202);
    }

    /** POST /api/v1/admin/system/backups/{uuid}/verify */
    public function verify(string $backup): JsonResponse
    {
        $run = BackupRun::query()->with('triggeredBy')->where('uuid', $backup)->firstOrFail();
        $result = $this->backups->verify($run);
        $this->audit->record('system.backup.verified', 'system', ['type' => 'backup_run', 'uuid' => (string) $run->uuid], after: ['result' => $result]);

        return ApiResponse::success($this->backups->payload($run->refresh()->load('triggeredBy')),
            $result === 'ok' ? __('system.backup_verified') : __('system.backup_verify_failed'));
    }
}
