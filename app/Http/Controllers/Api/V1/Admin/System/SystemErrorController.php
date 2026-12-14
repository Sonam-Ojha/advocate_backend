<?php

namespace App\Http\Controllers\Api\V1\Admin\System;

use App\Enums\ErrorGroupStatus;
use App\Enums\ErrorSource;
use App\Http\Controllers\Controller;
use App\Models\ErrorGroup;
use App\Models\ErrorOccurrence;
use App\Services\Admin\AdminAudit;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Error monitoring in the console (Phase 19, D9): groups with filters, a group with its recent occurrences, resolve / ignore / reopen. */
class SystemErrorController extends Controller
{
    public function __construct(private readonly AdminAudit $audit) {}

    /** GET /api/v1/admin/system/errors?status=&source=&search=&since_hours=&sort=last_seen|count|first_seen&page= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(ErrorGroupStatus::values())],
            'source' => ['nullable', Rule::in(ErrorSource::values())],
            'search' => ['nullable', 'string', 'max:100'],
            'since_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'sort' => ['nullable', Rule::in(['last_seen', 'count', 'first_seen'])],
        ]);
        $page = ErrorGroup::query()
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['source'] ?? null, fn ($q, $s) => $q->where('source', $s))
            ->when($data['since_hours'] ?? null, fn ($q, $h) => $q->where('last_seen_at', '>=', now()->subHours((int) $h)))
            ->when($data['search'] ?? null, function ($q, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn ($w) => $w->where('message', 'like', $like)->orWhere('exception_class', 'like', $like)->orWhere('route_name', 'like', $like));
            })
            ->orderByDesc(match ($data['sort'] ?? 'last_seen') {
                'count' => 'count',
                'first_seen' => 'first_seen_at',
                default => 'last_seen_at',
            })->orderByDesc('id')
            ->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (ErrorGroup $g) => $this->present($g)),
            'summary' => [
                'open' => ErrorGroup::query()->where('status', ErrorGroupStatus::Open->value)->count(),
                'new_24h' => ErrorGroup::query()->where('first_seen_at', '>=', now()->subDay())->count(),
                'occurrences_24h' => ErrorOccurrence::query()->where('occurred_at', '>=', now()->subDay())->count(),
            ],
        ]);
    }

    /** GET /api/v1/admin/system/errors/{uuid} */
    public function show(string $error): JsonResponse
    {
        $group = $this->find($error);

        return ApiResponse::success($this->detail($group));
    }

    /** POST /api/v1/admin/system/errors/{uuid}/status {status: open|resolved|ignored, note?} */
    public function status(Request $request, string $error): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(ErrorGroupStatus::values())],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $group = $this->find($error);
        $before = $group->status->value;
        $group->forceFill([
            'status' => $data['status'],
            'status_changed_at' => now(),
            'status_changed_by' => $request->user()->id,
            'status_note' => $data['note'] ?? null,
        ])->save();
        $this->audit->record('system.error.status', 'system', ['type' => 'error_group', 'uuid' => (string) $group->uuid],
            ['status' => $before], ['status' => $data['status']], $data['note'] ?? null);

        return ApiResponse::success($this->detail($group->refresh()), __('system.error_status_saved'));
    }

    private function find(string $uuid): ErrorGroup
    {
        return ErrorGroup::query()->with('statusChangedBy')->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function present(ErrorGroup $g): array
    {
        return [
            'uuid' => $g->uuid,
            'source' => $g->source->value,
            'exception_class' => $g->exception_class,
            'message' => $g->message,
            'file' => $g->file,
            'line' => $g->line,
            'route_name' => $g->route_name,
            'method' => $g->method,
            'status_code' => $g->status_code,
            'release' => $g->release,
            'count' => $g->count,
            'status' => $g->status->value,
            'first_seen_at' => $g->first_seen_at?->toIso8601String(),
            'last_seen_at' => $g->last_seen_at?->toIso8601String(),
            'regressed_at' => $g->regressed_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(ErrorGroup $g): array
    {
        $occurrences = $g->occurrences()->latest('occurred_at')->latest('id')->limit(50)->get()
            ->map(fn (ErrorOccurrence $o) => [
                'occurred_at' => $o->occurred_at?->toIso8601String(),
                'route_name' => $o->route_name,
                'method' => $o->method,
                'role' => $o->role,
                'platform' => $o->platform,
                'app_version' => $o->app_version,
            ])->all();

        return [
            ...$this->present($g),
            'status_changed_at' => $g->status_changed_at?->toIso8601String(),
            'status_changed_by' => $g->statusChangedBy === null ? null : ['uuid' => $g->statusChangedBy->uuid, 'name' => $g->statusChangedBy->name],
            'status_note' => $g->status_note,
            'occurrences' => $occurrences,
            'occurrences_24h' => $g->occurrences()->where('occurred_at', '>=', now()->subDay())->count(),
        ];
    }
}
