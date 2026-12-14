<?php

namespace App\Services\Reports;

use App\Enums\AdminPermission;
use App\Enums\ReportChannel;
use App\Enums\ReportFormat;
use App\Enums\ReportFrequency;
use App\Enums\ReportType;
use App\Models\ReportRun;
use App\Models\ReportSchedule;
use App\Models\User;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminAudit;
use App\Services\Analytics\UsageTracking;
use App\Support\Api\ApiAbort;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Scheduled business report settings (Phase 17, D18; docs/SCHEDULED_REPORTS.md). Recipients are admin accounts (user uuids)
 * that hold `reports.view` and the type's module permission — checked when the schedule is saved and again at every delivery.
 * The person who saves a schedule must hold the type's permission too (no reports of data they cannot see). Schedules are
 * archived, never deleted, so their run history stays. Every change is in the admin audit log.
 */
class ReportSchedules
{
    public function __construct(
        private readonly AdminAccess $access,
        private readonly AdminAudit $audit,
        private readonly ReportCalendar $calendar,
    ) {}

    /** @param array<string, mixed> $data validated input */
    public function create(array $data, User $actor): ReportSchedule
    {
        $type = ReportType::from((string) $data['type']);
        $this->ensureActorMay($actor, $type);
        $schedule = new ReportSchedule([
            'type' => $type,
            'active' => (bool) ($data['active'] ?? true),
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
        $this->fill($schedule, $data);
        $schedule->save();
        $this->audit->record('reports.schedule_create', 'reports', ['type' => 'report_schedule', 'uuid' => $schedule->uuid], after: $this->auditable($schedule));

        return $schedule;
    }

    /** @param array<string, mixed> $data validated input (partial) */
    public function update(ReportSchedule $schedule, array $data, User $actor): ReportSchedule
    {
        $this->ensureActorMay($actor, $schedule->type);
        if ($schedule->archived_at !== null) {
            ApiAbort::with(__('business_reports.errors.archived'), 'report_schedule_archived', 409);
        }
        $before = $this->auditable($schedule);
        if (array_key_exists('active', $data)) {
            $schedule->active = (bool) $data['active'];
        }
        $this->fill($schedule, $data);
        $schedule->updated_by = $actor->id;
        $schedule->save();
        $this->audit->record('reports.schedule_update', 'reports', ['type' => 'report_schedule', 'uuid' => $schedule->uuid], $before, $this->auditable($schedule));

        return $schedule;
    }

    public function archive(ReportSchedule $schedule, User $actor): ReportSchedule
    {
        $this->ensureActorMay($actor, $schedule->type);
        if ($schedule->archived_at === null) {
            $schedule->forceFill(['archived_at' => now(), 'active' => false, 'next_run_at' => null, 'updated_by' => $actor->id])->save();
            $this->audit->record('reports.schedule_archive', 'reports', ['type' => 'report_schedule', 'uuid' => $schedule->uuid]);
        }

        return $schedule;
    }

    /**
     * Recipients who may receive this type now, and the uuids that may not (missing account, not an active admin, or without
     * `reports.view` + the type's permission).
     *
     * @param  list<string>  $uuids
     * @return array{allowed: list<User>, refused: list<string>}
     */
    public function recipients(ReportType $type, array $uuids, bool $fresh = false): array
    {
        if ($fresh) {
            $this->access->forget();
        }
        $users = User::query()->whereIn('uuid', $uuids)->whereNull('deleted_at')->get()->keyBy('uuid');
        $allowed = [];
        $refused = [];
        foreach (array_values(array_unique($uuids)) as $uuid) {
            $user = $users->get($uuid);
            if ($user !== null && $this->mayReceive($user, $type)) {
                $allowed[] = $user;
            } else {
                $refused[] = $uuid;
            }
        }

        return ['allowed' => $allowed, 'refused' => $refused];
    }

    public function mayReceive(User $user, ReportType $type): bool
    {
        return $this->access->can($user, AdminPermission::ReportsView) && $this->access->can($user, $type->permission());
    }

    public function ensureActorMay(User $actor, ReportType $type): void
    {
        if (! $this->access->can($actor, $type->permission())) {
            ApiAbort::with(__('business_reports.errors.permission_not_held'), 'permission_not_held', 403, ['permission' => $type->permission()->value]);
        }
    }

    /** @return array<string, mixed> */
    public function payload(ReportSchedule $schedule, bool $detail = false): array
    {
        $out = [
            'uuid' => $schedule->uuid,
            'name' => $schedule->name,
            'type' => $schedule->type->value,
            'permission' => $schedule->type->permission()->value,
            'frequency' => $schedule->frequency->value,
            'days_of_week' => $schedule->days_of_week ?? [],
            'days_of_month' => $schedule->days_of_month ?? [],
            'run_time' => $schedule->run_time,
            'timezone' => $schedule->timezone,
            'format' => $schedule->format->value,
            'channel' => $schedule->channel->value,
            'metrics' => $schedule->metrics,
            'filters' => $schedule->filters ?? (object) [],
            'active' => $schedule->active,
            'archived' => $schedule->archived_at !== null,
            'recipient_count' => count($schedule->recipients ?? []),
            'last_run_at' => $schedule->last_run_at?->toIso8601String(),
            'next_run_at' => $schedule->next_run_at?->toIso8601String(),
            'created_at' => $schedule->created_at?->toIso8601String(),
        ];
        if ($detail) {
            $check = $this->recipients($schedule->type, $schedule->recipients ?? []);
            $names = User::query()->whereIn('uuid', $schedule->recipients ?? [])->pluck('name', 'uuid');
            $allowed = array_map(fn (User $u) => $u->uuid, $check['allowed']);
            $out['recipients'] = array_map(fn (string $uuid) => [
                'uuid' => $uuid,
                'name' => $names[$uuid] ?? null,
                'allowed' => in_array($uuid, $allowed, true),
            ], $schedule->recipients ?? []);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function runPayload(ReportRun $run, ?ReportSchedule $schedule = null): array
    {
        $schedule ??= $run->schedule;

        return [
            'uuid' => $run->uuid,
            'schedule' => $schedule === null ? null : ['uuid' => $schedule->uuid, 'name' => $schedule->name, 'type' => $schedule->type->value],
            'period_start' => $run->periodStart(),
            'period_end' => $run->periodEnd(),
            'trigger' => $run->trigger,
            'status' => $run->status->value,
            'format' => $run->format->value,
            'downloadable' => $run->file_path !== null && $run->status->value === 'completed',
            'file_size' => $run->file_size,
            'row_count' => $run->row_count,
            'error_code' => $run->error_code,
            'recipients_notified' => $run->recipients_notified,
            'recipients_skipped' => $run->recipients_skipped,
            'started_at' => $run->started_at?->toIso8601String(),
            'completed_at' => $run->completed_at?->toIso8601String(),
            'created_at' => $run->created_at?->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $data */
    private function fill(ReportSchedule $schedule, array $data): void
    {
        foreach (['name', 'run_time', 'timezone'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null) {
                $schedule->{$key} = $data[$key];
            }
        }
        $schedule->run_time ??= (string) config('legalworkspace.reports.default_time', '07:00');
        $schedule->timezone ??= UsageTracking::timezone();
        if (array_key_exists('frequency', $data)) {
            $schedule->frequency = ReportFrequency::from((string) $data['frequency']);
        }
        if (array_key_exists('format', $data)) {
            $schedule->format = ReportFormat::from((string) $data['format']);
        }
        if (array_key_exists('channel', $data) || $schedule->channel === null) {
            $schedule->channel = ReportChannel::from((string) ($data['channel'] ?? ReportChannel::InApp->value));
        }
        foreach (['days_of_week', 'days_of_month'] as $key) {
            if (array_key_exists($key, $data)) {
                $values = array_values(array_unique(array_map('intval', (array) ($data[$key] ?? []))));
                sort($values);
                $schedule->{$key} = $values === [] ? null : $values;
            }
        }
        if (array_key_exists('metrics', $data)) {
            $metrics = array_values(array_unique((array) ($data['metrics'] ?? [])));
            $allowed = ReportDataSources::COLUMNS[$schedule->type->value];
            $unknown = array_diff($metrics, $allowed);
            if ($unknown !== []) {
                throw ValidationException::withMessages(['metrics' => __('business_reports.errors.unknown_metrics', ['metrics' => implode(', ', $unknown)])]);
            }
            $schedule->metrics = $metrics === [] ? null : $metrics;
        }
        if (array_key_exists('filters', $data)) {
            $filters = array_filter([
                'plan' => $data['filters']['plan'] ?? null,
                'days_ahead' => isset($data['filters']['days_ahead']) ? (int) $data['filters']['days_ahead'] : null,
            ], fn ($v) => $v !== null && $v !== '');
            $schedule->filters = $filters === [] ? null : $filters;
        }
        if (array_key_exists('recipients', $data)) {
            $uuids = array_values(array_unique(array_map('strval', (array) $data['recipients'])));
            $check = $this->recipients($schedule->type, $uuids);
            if ($check['refused'] !== []) {
                throw ValidationException::withMessages(['recipients' => __('business_reports.errors.recipients_not_allowed')]);
            }
            $schedule->recipients = $uuids;
        }

        if ($schedule->frequency === ReportFrequency::Custom && ($schedule->days_of_week ?? []) === [] && ($schedule->days_of_month ?? []) === []) {
            throw ValidationException::withMessages(['days_of_week' => __('business_reports.errors.custom_needs_days')]);
        }
        if ($schedule->frequency === ReportFrequency::Monthly && count($schedule->days_of_month ?? []) > 1) {
            throw ValidationException::withMessages(['days_of_month' => __('business_reports.errors.monthly_one_day')]);
        }
        $next = $schedule->active === false ? null : $this->calendar->nextOccurrence($schedule, CarbonImmutable::now());
        $schedule->next_run_at = $next?->utc();
    }

    /** @return array<string, mixed> */
    private function auditable(ReportSchedule $schedule): array
    {
        return [
            'name' => $schedule->name,
            'type' => $schedule->type->value,
            'frequency' => $schedule->frequency->value,
            'days_of_week' => $schedule->days_of_week,
            'days_of_month' => $schedule->days_of_month,
            'run_time' => $schedule->run_time,
            'timezone' => $schedule->timezone,
            'format' => $schedule->format->value,
            'channel' => $schedule->channel->value,
            'metrics' => $schedule->metrics,
            'filters' => $schedule->filters,
            'recipients' => $schedule->recipients,
            'active' => $schedule->active,
        ];
    }
}
