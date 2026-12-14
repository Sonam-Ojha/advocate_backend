<?php

namespace App\Http\Controllers\Api\V1\Admin\BusinessMetrics;

use App\Enums\ReportChannel;
use App\Enums\ReportFormat;
use App\Enums\ReportFrequency;
use App\Enums\ReportRunStatus;
use App\Enums\ReportType;
use App\Http\Controllers\Controller;
use App\Models\ReportRun;
use App\Models\ReportSchedule;
use App\Services\Admin\AdminAudit;
use App\Services\Analytics\UsageTracking;
use App\Services\Reports\ReportDataSources;
use App\Services\Reports\ReportRunner;
use App\Services\Reports\ReportSchedules;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Super Admin scheduled business reports (Phase 17, D18; docs/SCHEDULED_REPORTS.md). `reports.view` lists schedules and run
 * history, `reports.edit` creates, changes, archives and runs them; a download needs `reports.view`, the report type's module
 * permission and a fresh re-authentication (financial data), and streams the file from the private disk with `no-store`.
 */
class ReportScheduleController extends Controller
{
    public function __construct(private readonly ReportSchedules $schedules) {}

    /** GET /api/v1/admin/reports/types */
    public function types(ReportDataSources $sources): JsonResponse
    {
        return ApiResponse::success([
            'types' => $sources->types(),
            'frequencies' => ReportFrequency::values(),
            'formats' => ReportFormat::values(),
            'channels' => ReportChannel::values(),
            'default_timezone' => UsageTracking::timezone(),
        ]);
    }

    /** GET /api/v1/admin/reports/schedules?type=&status=active|inactive|archived|all&page=&per_page= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['nullable', Rule::in(ReportType::values())],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'archived', 'all'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $query = ReportSchedule::query()
            ->when($data['type'] ?? null, fn ($q, $t) => $q->where('type', $t));
        match ($data['status'] ?? 'current') {
            'active' => $query->whereNull('archived_at')->where('active', true),
            'inactive' => $query->whereNull('archived_at')->where('active', false),
            'archived' => $query->whereNotNull('archived_at'),
            'all' => $query,
            default => $query->whereNull('archived_at'),
        };
        $page = $query->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 25));

        return ApiResponse::success([
            'items' => collect($page->items())->map(fn (ReportSchedule $s) => $this->schedules->payload($s))->all(),
            'pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** GET /api/v1/admin/reports/schedules/{schedule} */
    public function show(string $schedule): JsonResponse
    {
        return ApiResponse::success($this->schedules->payload($this->find($schedule), detail: true));
    }

    /** POST /api/v1/admin/reports/schedules */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules($request, true));

        return ApiResponse::success($this->schedules->payload($this->schedules->create($data, $request->user()), detail: true), status: 201);
    }

    /** PATCH /api/v1/admin/reports/schedules/{schedule} */
    public function update(Request $request, string $schedule): JsonResponse
    {
        $model = $this->find($schedule);
        $data = $request->validate($this->rules($request, false));

        return ApiResponse::success($this->schedules->payload($this->schedules->update($model, $data, $request->user()), detail: true));
    }

    /** DELETE /api/v1/admin/reports/schedules/{schedule} — archives (runs and files stay). */
    public function destroy(Request $request, string $schedule): JsonResponse
    {
        return ApiResponse::success($this->schedules->payload($this->schedules->archive($this->find($schedule), $request->user())));
    }

    /** POST /api/v1/admin/reports/schedules/{schedule}/run  {from?, to?} */
    public function run(Request $request, string $schedule, ReportRunner $runner): JsonResponse
    {
        $model = $this->find($schedule);
        $data = $request->validate([
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        if (isset($data['to'])) {
            $today = CarbonImmutable::now($model->timezone)->toDateString();
            $max = max(1, (int) config('legalworkspace.analytics.max_range_days', 400));
            if ($data['to'] > $today) {
                throw ValidationException::withMessages(['to' => __('business_reports.errors.future_period')]);
            }
            if (CarbonImmutable::parse($data['from'])->diffInDays(CarbonImmutable::parse($data['to'])) + 1 > $max) {
                throw ValidationException::withMessages(['from' => __('business_reports.errors.period_too_long', ['days' => $max])]);
            }
        }
        $run = $runner->runNow($model, $request->user(), $data['from'] ?? null, $data['to'] ?? null);

        return ApiResponse::success($this->schedules->runPayload($run, $model), status: 202);
    }

    /** GET /api/v1/admin/reports/runs?schedule=&status=&page=&per_page= */
    public function runs(Request $request): JsonResponse
    {
        $data = $request->validate([
            'schedule' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(array_map(fn ($s) => $s->value, ReportRunStatus::cases()))],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $query = ReportRun::query()->with('schedule')
            ->when($data['schedule'] ?? null, fn ($q, $uuid) => $q->whereHas('schedule', fn ($s) => $s->where('uuid', $uuid)))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status));
        $page = $query->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 25));

        return ApiResponse::success([
            'items' => collect($page->items())->map(fn (ReportRun $r) => $this->schedules->runPayload($r))->all(),
            'pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** GET /api/v1/admin/reports/runs/{run}/download (re-auth; the type's permission is checked here) */
    public function download(Request $request, string $run, ReportRunner $runner, AdminAudit $audit): StreamedResponse
    {
        $model = ReportRun::query()->with('schedule')->where('uuid', $run)->firstOrFail();
        $schedule = $model->schedule;
        $this->schedules->ensureActorMay($request->user(), $schedule->type);
        if ($model->status !== ReportRunStatus::Completed || $model->file_path === null || ! Storage::disk($runner->disk())->exists($model->file_path)) {
            ApiAbort::with(__('business_reports.errors.file_not_ready'), 'report_file_not_ready', 409);
        }
        $audit->record('reports.download', 'reports', ['type' => 'report_run', 'uuid' => $model->uuid],
            after: ['schedule' => $schedule->uuid, 'type' => $schedule->type->value, 'period_start' => $model->periodStart(), 'period_end' => $model->periodEnd()]);

        $name = "{$schedule->type->value}-{$model->periodStart()}-{$model->periodEnd()}.{$model->format->value}";

        return Storage::disk($runner->disk())->download($model->file_path, $name, [
            'Content-Type' => $model->format->mime(),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function find(string $uuid): ReportSchedule
    {
        return ReportSchedule::query()->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function rules(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';
        $type = $creating ? ReportType::tryFrom((string) $request->input('type')) : null;
        $metricKeys = $type !== null ? ReportDataSources::COLUMNS[$type->value] : array_unique(array_merge(...array_values(ReportDataSources::COLUMNS)));

        return [
            'name' => [$required, 'string', 'min:2', 'max:120'],
            'type' => $creating ? ['required', Rule::in(ReportType::values())] : ['prohibited'],
            'frequency' => [$required, Rule::in(ReportFrequency::values())],
            'days_of_week' => ['nullable', 'array', 'max:7'],
            'days_of_week.*' => ['integer', 'between:1,7'],
            'days_of_month' => ['nullable', 'array', 'max:31'],
            'days_of_month.*' => ['integer', 'between:1,31'],
            'run_time' => ['nullable', 'date_format:H:i'],
            'timezone' => ['nullable', 'timezone:all'],
            'recipients' => [$required, 'array', 'min:1', 'max:'.max(1, (int) config('legalworkspace.reports.max_recipients', 20))],
            'recipients.*' => ['uuid'],
            'format' => [$required, Rule::in(ReportFormat::values())],
            'metrics' => ['nullable', 'array'],
            'metrics.*' => ['string', Rule::in($metricKeys)],
            'filters' => ['nullable', 'array'],
            'filters.plan' => ['nullable', 'string', 'max:60'],
            'filters.days_ahead' => ['nullable', 'integer', 'between:1,366'],
            'channel' => ['nullable', Rule::in(ReportChannel::values())],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
