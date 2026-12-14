<?php

namespace App\Services\System;

use App\Enums\BackupStatus;
use App\Enums\HealthStatus;
use App\Models\BackupRun;
use App\Models\ErrorGroup;
use App\Models\ErrorOccurrence;
use App\Models\HealthCheckRun;
use App\Models\User;
use App\Services\Platform\AppSettings;
use App\Services\System\Probes\SystemProbe;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * System health (Phase 19, D7; docs/SYSTEM_OPERATIONS.md). Checks: database, cache, redis, queue, scheduler, disk, realtime, mail,
 * backups, errors. Each answers `{status, code, value?}` (HealthStatus; a stable code; a number where it helps) — never a secret, a
 * path, a host or a connection string. `run()` stores a `health_check_runs` row and, for every check whose state changed since the
 * previous run, notifies the admins with `system.view` (a problem: `system_health_alert`; back to normal: `system_health_recovered`).
 * The machine is reached only through SystemProbe (tests bind a fake). The public `GET /health` is separate and unchanged.
 */
class SystemHealth
{
    public const CHECKS = ['database', 'cache', 'redis', 'queue', 'scheduler', 'disk', 'realtime', 'mail', 'backups', 'errors'];

    public function __construct(
        private readonly SystemProbe $probe,
        private readonly SystemHeartbeat $heartbeat,
        private readonly SystemNotices $notices,
        private readonly AppSettings $settings,
    ) {}

    /** Runs every check, stores the run and notifies about state changes. */
    public function run(string $trigger = 'schedule', ?User $by = null): HealthCheckRun
    {
        $started = microtime(true);
        $checks = $this->checks();
        $previous = HealthCheckRun::query()->latest('id')->first();
        $changes = $this->changes($previous?->checks ?? [], $checks);

        $run = HealthCheckRun::query()->create([
            'status' => $this->overall($checks),
            'checks' => $checks,
            'trigger' => $trigger,
            'triggered_by' => $by?->id,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'changes' => $changes === [] ? null : $changes,
            'created_at' => now(),
        ]);

        foreach ($changes as $name => $change) {
            if (HealthStatus::from($change['to'])->isProblem()) {
                $this->notices->healthChanged($name, $change['to'], (string) $checks[$name]['code'], (string) $run->uuid);
            } elseif ($change['from'] !== null && HealthStatus::from($change['from'])->isProblem()) {
                $this->notices->healthRecovered($name, (string) $run->uuid);
            }
        }

        return $run;
    }

    /** @return array<string, array{status: string, code: string, value?: int|float|null}> */
    public function checks(): array
    {
        $out = [];
        foreach (self::CHECKS as $name) {
            try {
                $out[$name] = $this->{'check'.Str::studly($name)}();
            } catch (Throwable $e) {
                Log::warning('Health check failed to run.', ['check' => $name, 'error' => class_basename($e)]);
                $out[$name] = $this->result(HealthStatus::Critical, 'check_failed');
            }
        }

        return $out;
    }

    /** @param  array<string, array{status: string}>  $checks */
    public function overall(array $checks): HealthStatus
    {
        $worst = HealthStatus::Ok;
        foreach ($checks as $check) {
            $status = HealthStatus::tryFrom($check['status']) ?? HealthStatus::Critical;
            if ($status->rank() > $worst->rank()) {
                $worst = $status;
            }
        }

        return $worst;
    }

    /**
     * Checks whose status moved between "fine" (ok / not configured) and a problem, or between warning and critical.
     *
     * @param  array<string, array{status?: string}>  $before
     * @param  array<string, array{status: string}>  $after
     * @return array<string, array{from: ?string, to: string}>
     */
    private function changes(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $name => $check) {
            $from = isset($before[$name]['status']) ? HealthStatus::tryFrom((string) $before[$name]['status']) : null;
            $to = HealthStatus::from($check['status']);
            if (($from?->rank() ?? 0) !== $to->rank()) {
                $changes[$name] = ['from' => $from?->value, 'to' => $to->value];
            }
        }

        return $changes;
    }

    /** @return array{status: string, code: string, value?: int|float|null} */
    private function result(HealthStatus $status, string $code, int|float|null $value = null): array
    {
        $out = ['status' => $status->value, 'code' => $code];
        if ($value !== null) {
            $out['value'] = $value;
        }

        return $out;
    }

    private function checkDatabase(): array
    {
        try {
            DB::connection()->select('select 1');

            return $this->result(HealthStatus::Ok, 'connected');
        } catch (Throwable) {
            return $this->result(HealthStatus::Critical, 'unreachable');
        }
    }

    private function checkCache(): array
    {
        try {
            $key = 'legalworkspace:health:'.Str::random(8);
            Cache::put($key, 'ok', 10);

            return Cache::pull($key) === 'ok' ? $this->result(HealthStatus::Ok, 'round_trip') : $this->result(HealthStatus::Critical, 'round_trip_failed');
        } catch (Throwable) {
            return $this->result(HealthStatus::Critical, 'unreachable');
        }
    }

    private function checkRedis(): array
    {
        $uses = in_array('redis', [config('cache.default'), config('queue.default'), config('session.driver'), config('broadcasting.default')], true);
        if (! $uses) {
            return $this->result(HealthStatus::NotConfigured, 'not_used');
        }

        return $this->probe->redisPing() ? $this->result(HealthStatus::Ok, 'connected') : $this->result(HealthStatus::Critical, 'unreachable');
    }

    private function checkQueue(): array
    {
        $connection = (string) config('queue.default');
        $config = (array) config("queue.connections.{$connection}");
        if (($config['driver'] ?? null) === 'sync') {
            return $this->result(HealthStatus::NotConfigured, 'sync_queue');
        }
        $cfg = config('legalworkspace.system.health');
        $failed = Schema::hasTable('failed_jobs')
            ? DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count()
            : 0;
        if ($failed >= (int) $cfg['failed_jobs_critical']) {
            return $this->result(HealthStatus::Critical, 'failed_jobs', $failed);
        }
        if (($config['driver'] ?? null) === 'database') {
            $table = (string) ($config['table'] ?? 'jobs');
            $oldest = DB::table($table)->whereNull('reserved_at')->min('available_at');
            if ($oldest !== null && (int) $oldest < now()->subMinutes((int) $cfg['queue_stale_minutes'])->getTimestamp()) {
                return $this->result(HealthStatus::Warning, 'jobs_waiting', DB::table($table)->whereNull('reserved_at')->count());
            }
        }
        if ($failed >= (int) $cfg['failed_jobs_warning']) {
            return $this->result(HealthStatus::Warning, 'failed_jobs', $failed);
        }

        return $this->result(HealthStatus::Ok, 'running', $failed);
    }

    private function checkScheduler(): array
    {
        $last = $this->heartbeat->last();
        if ($last === null) {
            return $this->result(HealthStatus::Critical, 'heartbeat_missing');
        }
        $minutes = (int) floor($last->diffInSeconds(now(), true) / 60);
        $cfg = config('legalworkspace.system.health');
        if ($minutes >= (int) $cfg['heartbeat_critical_minutes']) {
            return $this->result(HealthStatus::Critical, 'heartbeat_late', $minutes);
        }
        if ($minutes >= (int) $cfg['heartbeat_warning_minutes']) {
            return $this->result(HealthStatus::Warning, 'heartbeat_late', $minutes);
        }

        return $this->result(HealthStatus::Ok, 'heartbeat_recent', $minutes);
    }

    private function checkDisk(): array
    {
        $space = $this->probe->diskSpace(storage_path());
        if ($space === null) {
            return $this->result(HealthStatus::Warning, 'unmeasurable');
        }
        $percent = round($space['free'] / $space['total'] * 100, 1);
        $cfg = config('legalworkspace.system.health');
        if ($percent < (float) $cfg['disk_critical_percent']) {
            return $this->result(HealthStatus::Critical, 'low_space', $percent);
        }
        if ($percent < (float) $cfg['disk_warning_percent']) {
            return $this->result(HealthStatus::Warning, 'low_space', $percent);
        }

        return $this->result(HealthStatus::Ok, 'free_space', $percent);
    }

    private function checkRealtime(): array
    {
        if (config('broadcasting.default') !== 'reverb') {
            return $this->result(HealthStatus::NotConfigured, 'not_used');
        }
        $host = (string) config('reverb.servers.reverb.host', '127.0.0.1');
        $host = in_array($host, ['0.0.0.0', '::', ''], true) ? '127.0.0.1' : $host;
        $port = (int) config('reverb.servers.reverb.port', 8080);
        $open = $this->probe->portOpen($host, $port, (float) config('legalworkspace.system.health.reverb_timeout_seconds', 1.0));

        // The database stays the source of truth for messages, so a stopped real-time server is a warning.
        return $open ? $this->result(HealthStatus::Ok, 'listening') : $this->result(HealthStatus::Warning, 'unreachable');
    }

    private function checkMail(): array
    {
        $mailer = (string) config('mail.default');
        $transport = (string) config("mail.mailers.{$mailer}.transport", $mailer);
        if (! in_array($transport, ['log', 'array'], true)) {
            return $this->result(HealthStatus::Ok, 'delivering');
        }

        return app()->isProduction()
            ? $this->result(HealthStatus::Warning, 'not_delivering')
            : $this->result(HealthStatus::NotConfigured, 'development_only');
    }

    private function checkBackups(): array
    {
        if (! (bool) $this->settings->get('backups.enabled')) {
            return $this->result(HealthStatus::NotConfigured, 'disabled');
        }
        $last = BackupRun::query()->where('type', 'database')->where('status', BackupStatus::Succeeded->value)->max('finished_at');
        if ($last === null) {
            return $this->result(HealthStatus::Warning, 'no_backup_yet');
        }
        $hours = (int) floor(CarbonImmutable::parse($last)->diffInMinutes(now(), true) / 60);
        $cfg = config('legalworkspace.system.health');
        if ($hours >= (int) $cfg['backup_critical_hours']) {
            return $this->result(HealthStatus::Critical, 'backup_old', $hours);
        }
        if ($hours >= (int) $cfg['backup_warning_hours']) {
            return $this->result(HealthStatus::Warning, 'backup_old', $hours);
        }

        return $this->result(HealthStatus::Ok, 'backup_recent', $hours);
    }

    private function checkErrors(): array
    {
        $since = now()->subHour();
        $occurrences = ErrorOccurrence::query()->where('occurred_at', '>=', $since)->count();
        if ($occurrences >= (int) config('legalworkspace.system.health.errors_critical_per_hour')) {
            return $this->result(HealthStatus::Critical, 'many_errors', $occurrences);
        }
        $new = ErrorGroup::query()->where('first_seen_at', '>=', $since)->count();
        if ($new > 0) {
            return $this->result(HealthStatus::Warning, 'new_errors', $new);
        }

        return $this->result(HealthStatus::Ok, 'no_new_errors', $occurrences);
    }
}
