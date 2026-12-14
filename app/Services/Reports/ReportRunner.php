<?php

namespace App\Services\Reports;

use App\Enums\NotificationCategory;
use App\Enums\ReportFormat;
use App\Enums\ReportRunStatus;
use App\Enums\ReportType;
use App\Jobs\GenerateReportRun;
use App\Models\ReportRun;
use App\Models\ReportSchedule;
use App\Models\User;
use App\Services\Analytics\AnalyticsRange;
use App\Services\BusinessMetrics\PaymentFacts;
use App\Services\Notifications\NotificationMessage;
use App\Services\Notifications\Notifier;
use App\Support\Api\ApiAbort;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Generates scheduled business reports (Phase 17, D18; docs/SCHEDULED_REPORTS.md).
 *
 * - `queueDue()` (hourly command): for every active schedule whose latest occurrence has passed, one `report_runs` row for
 *   that occurrence's period (unique schedule + period: a second command, a second server or a retry finds the row and
 *   queues nothing) and one queued `GenerateReportRun` job.
 * - `generate()` (the job): claims the run (queued → running, so two workers never generate it twice), builds the table,
 *   writes the file on the private reports disk, then notifies the recipients who still hold `reports.view` + the type's
 *   permission (checked now, not when the schedule was saved). The others are skipped and counted.
 */
class ReportRunner
{
    public function __construct(
        private readonly ReportCalendar $calendar,
        private readonly ReportDataSources $sources,
        private readonly ReportRenderer $renderer,
        private readonly ReportSchedules $schedules,
        private readonly Notifier $notifier,
    ) {}

    /** Queues the due runs; returns how many were queued. */
    public function queueDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $queued = 0;
        ReportSchedule::query()->where('active', true)->whereNull('archived_at')->orderBy('id')
            ->each(function (ReportSchedule $schedule) use ($now, &$queued) {
                $occurrence = $this->calendar->latestOccurrence($schedule, $now);
                if ($occurrence !== null && $occurrence->utc()->gt(CarbonImmutable::instance($schedule->created_at)->utc())) {
                    $period = $this->calendar->periodFor($schedule, $occurrence);
                    if ($this->createRun($schedule, $period, 'schedule', null) !== null) {
                        $queued++;
                    }
                }
                $schedule->forceFill(['next_run_at' => $this->calendar->nextOccurrence($schedule, $now)?->utc()])->saveQuietly();
            });

        return $queued;
    }

    /**
     * "Run now": the given period, else the latest completed one. A period that already has a run is generated again only
     * when that run failed or its source was unavailable; otherwise 409 `report_run_exists`.
     */
    public function runNow(ReportSchedule $schedule, User $actor, ?string $from = null, ?string $to = null): ReportRun
    {
        $this->schedules->ensureActorMay($actor, $schedule->type);
        if ($schedule->archived_at !== null) {
            ApiAbort::with(__('business_reports.errors.archived'), 'report_schedule_archived', 409);
        }
        if ($from !== null && $to !== null) {
            $period = ['from' => $from, 'to' => $to];
        } else {
            $occurrence = $this->calendar->latestOccurrence($schedule, CarbonImmutable::now())
                ?? CarbonImmutable::now($schedule->timezone)->startOfDay();
            $period = $this->calendar->periodFor($schedule, $occurrence);
        }

        $existing = $this->find($schedule, $period);
        if ($existing !== null) {
            if (! $existing->status->retryable()) {
                ApiAbort::with(__('business_reports.errors.run_exists'), 'report_run_exists', 409, ['run' => $existing->uuid]);
            }
            $existing->forceFill([
                'status' => ReportRunStatus::Queued, 'error_code' => null, 'trigger' => 'manual', 'requested_by' => $actor->id,
                'format' => $schedule->format, 'started_at' => null, 'completed_at' => null,
            ])->save();
            GenerateReportRun::dispatch($existing->id)->afterCommit();

            return $existing->refresh();
        }

        $run = $this->createRun($schedule, $period, 'manual', $actor);
        if ($run === null) {
            $run = $this->find($schedule, $period);
            ApiAbort::with(__('business_reports.errors.run_exists'), 'report_run_exists', 409, ['run' => $run?->uuid]);
        }

        return $run->refresh();
    }

    /** Builds the file of a queued run and notifies the recipients. Safe to call twice: only a queued run is claimed. */
    public function generate(int $runId): void
    {
        $claimed = ReportRun::query()->whereKey($runId)->where('status', ReportRunStatus::Queued->value)
            ->update(['status' => ReportRunStatus::Running->value, 'started_at' => now(), 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }
        $run = ReportRun::query()->with('schedule')->findOrFail($runId);
        $schedule = $run->schedule;

        try {
            $reason = $this->sources->unavailableReason($schedule->type);
            if ($reason !== null) {
                $run->forceFill(['status' => ReportRunStatus::Unavailable, 'error_code' => $reason, 'completed_at' => now()])->save();

                return;
            }
            $range = new AnalyticsRange(
                CarbonImmutable::parse($run->periodStart(), $schedule->timezone)->startOfDay(),
                CarbonImmutable::parse($run->periodEnd(), $schedule->timezone)->startOfDay(),
                $schedule->timezone,
            );
            $table = ReportDataSources::select(
                $this->sources->build($schedule->type, $range, $schedule->filters ?? [], CarbonImmutable::now()),
                $schedule->metrics,
            );
            $format = $schedule->format;
            $bytes = $format === ReportFormat::Csv
                ? $this->renderer->csv($table['header'], $table['rows'])
                : $this->renderer->pdf($this->title($schedule->type), $this->lines($schedule, $run), $table['header'], $table['rows']);
            $path = "business-reports/{$schedule->uuid}/{$run->uuid}.{$format->value}";
            Storage::disk($this->disk())->put($path, $bytes);

            $run->forceFill([
                'status' => ReportRunStatus::Completed, 'format' => $format, 'file_path' => $path, 'file_size' => strlen($bytes),
                'row_count' => count($table['rows']), 'error_code' => null, 'completed_at' => now(),
            ])->save();
            $schedule->forceFill(['last_run_at' => now()])->saveQuietly();
        } catch (Throwable $e) {
            Log::warning('Scheduled report failed.', ['run' => $run->uuid, 'type' => $schedule->type->value, 'error' => class_basename($e)]);
            $run->forceFill(['status' => ReportRunStatus::Failed, 'error_code' => 'generation_failed', 'completed_at' => now()])->save();

            return;
        }

        $this->deliver($run, $schedule);
    }

    public function disk(): string
    {
        return (string) config('legalworkspace.reports.disk', 'reports');
    }

    /** Notifies the recipients allowed now; the others are skipped (no message, no link). */
    private function deliver(ReportRun $run, ReportSchedule $schedule): void
    {
        $check = $this->schedules->recipients($schedule->type, $schedule->recipients ?? [], fresh: true);
        $notified = 0;
        foreach ($check['allowed'] as $user) {
            try {
                $this->notifier->send($user, new NotificationMessage(
                    NotificationCategory::AccountUpdates,
                    'business_reports.ready',
                    ['name' => $schedule->name, 'from' => $run->periodStart(), 'to' => $run->periodEnd()],
                    "report_run:{$run->id}:ready",
                    ['type' => 'report_run', 'run' => (string) $run->uuid, 'schedule' => (string) $schedule->uuid],
                    onlyChannels: $schedule->channel->notificationChannels(),
                ));
                $notified++;
            } catch (Throwable $e) {
                Log::warning('Scheduled report notification failed.', ['run' => $run->uuid, 'error' => class_basename($e)]);
            }
        }
        $run->forceFill(['recipients_notified' => $notified, 'recipients_skipped' => count($check['refused'])])->save();
    }

    /** @param array{from: string, to: string} $period */
    private function createRun(ReportSchedule $schedule, array $period, string $trigger, ?User $actor): ?ReportRun
    {
        if ($this->find($schedule, $period) !== null) {
            return null;
        }
        try {
            $run = ReportRun::query()->create([
                'report_schedule_id' => $schedule->id,
                'period_start' => $period['from'],
                'period_end' => $period['to'],
                'trigger' => $trigger,
                'status' => ReportRunStatus::Queued,
                'format' => $schedule->format,
                'requested_by' => $actor?->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null; // another worker queued this period first
        }
        GenerateReportRun::dispatch($run->id)->afterCommit();

        return $run;
    }

    /** @param array{from: string, to: string} $period */
    private function find(ReportSchedule $schedule, array $period): ?ReportRun
    {
        return ReportRun::query()->where('report_schedule_id', $schedule->id)
            ->where('period_start', $period['from'])->where('period_end', $period['to'])->first();
    }

    private function title(ReportType $type): string
    {
        return __("business_reports.types.{$type->value}", [], 'en').' report';
    }

    /** @return list<string> */
    private function lines(ReportSchedule $schedule, ReportRun $run): array
    {
        $lines = [
            'Schedule: '.$schedule->name,
            "Period: {$run->periodStart()} to {$run->periodEnd()} ({$schedule->timezone})",
            'Generated: '.CarbonImmutable::now($schedule->timezone)->format('Y-m-d H:i T'),
            'Amounts in minor units ('.PaymentFacts::currency().'; 100 = 1 unit).',
        ];
        $lines[] = match ($schedule->type) {
            ReportType::Revenue, ReportType::Subscriptions, ReportType::PaymentFailures => 'Test and sandbox gateway payments are excluded.',
            ReportType::AiUsage => 'AI costs are estimates, not provider bills.',
            ReportType::Expenses => 'Estimated figures; not audited financial statements.',
            default => 'Aggregated platform data only.',
        };

        return $lines;
    }
}
