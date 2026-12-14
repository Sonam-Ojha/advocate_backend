<?php

namespace App\Services\System;

use App\Enums\BackupStatus;
use App\Jobs\RunBackup;
use App\Models\BackupRun;
use App\Models\User;
use App\Services\Platform\AppSettings;
use App\Services\System\Probes\SystemProbe;
use App\Support\Api\ApiAbort;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

/**
 * Backups (Phase 19, D8; docs/BACKUPS.md). The only writer of `backup_runs` and of the private `backups` disk.
 *
 *  - SQLite: `VACUUM INTO` a temporary file, `PRAGMA integrity_check` on the copy, SHA-256, then stored on the disk.
 *  - MySQL: `mysqldump` (single transaction) when the binary is found; otherwise the run fails with `mysqldump_unavailable`.
 *  - Files (optional, setting `backups.include_files`): a zip of the local private disks (temporary OCR work skipped).
 *
 * Retention (`backups.retention_days`) removes old files and sets `pruned_at`; rows are never deleted. Paths are never returned.
 * There is no download and no restore through the API: restore is the server procedure in docs/BACKUPS.md.
 */
class Backups
{
    /** Error codes of a failed run (stable; translated by the console). */
    public const ERRORS = [
        'mysqldump_unavailable', 'mysqldump_failed', 'driver_unsupported', 'sqlite_copy_failed', 'integrity_failed',
        'storage_failed', 'zip_unavailable', 'no_local_file_disks', 'files_archive_failed', 'interrupted', 'backup_failed',
    ];

    public function __construct(private readonly AppSettings $settings, private readonly SystemProbe $probe, private readonly SystemNotices $notices) {}

    public function diskName(): string
    {
        return (string) config('legalworkspace.system.backups.disk', 'backups');
    }

    public function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    /** "Back up now" from the console: a queued run (refused while another backup is in progress). */
    public function queue(User $by): BackupRun
    {
        if ($this->inProgress()) {
            ApiAbort::with(__('system.errors.backup_in_progress'), 'backup_in_progress', 409);
        }
        $run = $this->newRun('database', 'manual', $by);
        RunBackup::dispatch($run->id, (bool) $this->settings->get('backups.include_files'));

        return $run->refresh();
    }

    /**
     * The scheduled backup: runs when backups are on, the platform hour equals `backups.hour` and today has no scheduled run yet
     * (or always with $force from the command line). Prunes old files afterwards.
     *
     * @return list<BackupRun> runs made now
     */
    public function runScheduled(bool $force = false): array
    {
        if (! $force) {
            if (! (bool) $this->settings->get('backups.enabled')) {
                return [];
            }
            $tz = (string) config('legalworkspace.system.backups.timezone', 'Asia/Kolkata');
            $local = now()->setTimezone($tz);
            if ($local->hour !== (int) $this->settings->get('backups.hour')) {
                return [];
            }
            $dayStart = CarbonImmutable::now($tz)->startOfDay()->utc();
            if (BackupRun::query()->where('trigger', 'schedule')->where('type', 'database')->where('created_at', '>=', $dayStart)->exists()) {
                return [];
            }
        }
        if ($this->inProgress()) {
            return [];
        }

        $runs = [$this->execute($this->newRun('database', $force ? 'manual' : 'schedule', null))];
        if ((bool) $this->settings->get('backups.include_files')) {
            $runs[] = $this->execute($this->newRun('files', $force ? 'manual' : 'schedule', null));
        }
        $this->prune();

        return $runs;
    }

    public function newRun(string $type, string $trigger, ?User $by): BackupRun
    {
        return BackupRun::query()->create([
            'status' => BackupStatus::Queued,
            'type' => $type,
            'trigger' => $trigger,
            'triggered_by' => $by?->id,
            'disk' => $this->diskName(),
        ]);
    }

    /** Whether a backup is queued or running (a run older than the timeout counts as interrupted). */
    public function inProgress(): bool
    {
        // Only runs older than the job itself may run (RunBackup::maxSeconds) count as interrupted (review L2).
        $stale = BackupRun::query()->whereIn('status', [BackupStatus::Queued->value, BackupStatus::Running->value])
            ->where('created_at', '<', now()->subSeconds(RunBackup::maxSeconds() + 600))->get();
        foreach ($stale as $run) {
            $this->fail($run, 'interrupted');
        }

        return BackupRun::query()->whereIn('status', [BackupStatus::Queued->value, BackupStatus::Running->value])->exists();
    }

    /** Makes the backup file of a queued run. Never throws: a failure is stored on the run (and the admins are told). */
    public function execute(BackupRun $run): BackupRun
    {
        if ($run->status !== BackupStatus::Queued) {
            return $run;
        }
        $run->forceFill(['status' => BackupStatus::Running, 'started_at' => now()])->save();
        $tmp = null;
        try {
            [$tmp, $extension, $driver] = $run->type === 'files' ? $this->filesArchive() : $this->databaseCopy();
            $path = sprintf('%s/%s/%s-%s.%s', $run->type, now()->utc()->format('Y/m'), now()->utc()->format('Ymd-His'),
                Str::substr((string) $run->uuid, 0, 8), $extension);
            $size = (int) filesize($tmp);
            $hash = (string) hash_file('sha256', $tmp);
            try {
                $stream = fopen($tmp, 'rb');
                $this->disk()->writeStream($path, $stream);
                if (is_resource($stream)) {
                    fclose($stream);
                }
            } catch (Throwable $e) {
                throw new BackupFailure('storage_failed', $e);
            }
            $run->forceFill([
                'status' => BackupStatus::Succeeded, 'driver' => $driver, 'path' => $path, 'size_bytes' => $size,
                'checksum_sha256' => $hash, 'finished_at' => now(), 'error_code' => null,
            ])->save();
        } catch (BackupFailure $e) {
            $this->fail($run, $e->errorCode, $e->getPrevious());
        } catch (Throwable $e) {
            $this->fail($run, 'backup_failed', $e);
        } finally {
            if (is_string($tmp) && is_file($tmp)) {
                @unlink($tmp);
            }
        }

        return $run->refresh();
    }

    public function fail(BackupRun $run, string $code, ?Throwable $e = null): void
    {
        $run->forceFill(['status' => BackupStatus::Failed, 'error_code' => $code, 'finished_at' => now()])->save();
        // Logged without paths, connection details or the exception message.
        Log::warning('Backup failed.', ['backup' => $run->uuid, 'code' => $code, 'error' => $e === null ? null : class_basename($e)]);
        $this->notices->backupFailed($run);
    }

    /**
     * Removes files older than the retention period and marks their rows `pruned_at` (rows stay). The newest
     * `keep_minimum` successful backups of each type are never removed, however old: if backups keep failing, the last good
     * ones stay (review M2, Phase 19). @return int files removed
     */
    public function prune(): int
    {
        $days = (int) $this->settings->get('backups.retention_days');
        $keep = max(1, (int) config('legalworkspace.system.backups.keep_minimum', 3));
        $protected = collect(['database', 'files'])->flatMap(fn (string $type) => BackupRun::query()
            ->where('status', BackupStatus::Succeeded->value)->whereNull('pruned_at')->where('type', $type)
            ->orderByDesc('finished_at')->orderByDesc('id')->limit($keep)->pluck('id'))->all();
        $removed = 0;
        BackupRun::query()->where('status', BackupStatus::Succeeded->value)->whereNull('pruned_at')
            ->where('finished_at', '<', now()->subDays($days))->whereKeyNot($protected)->orderBy('id')
            ->each(function (BackupRun $run) use (&$removed) {
                try {
                    if ($run->path !== null) {
                        Storage::disk($run->disk)->delete($run->path);
                    }
                    $run->forceFill(['pruned_at' => now()])->save();
                    $removed++;
                } catch (Throwable $e) {
                    Log::warning('Backup prune failed.', ['backup' => $run->uuid, 'error' => class_basename($e)]);
                }
            });

        return $removed;
    }

    /**
     * Checks a stored backup: the file exists, its SHA-256 matches, and (SQLite) the copy passes `PRAGMA integrity_check`.
     *
     * @return string ok | missing | checksum_mismatch | integrity_failed
     */
    public function verify(BackupRun $run): string
    {
        if ($run->status !== BackupStatus::Succeeded || $run->path === null) {
            ApiAbort::with(__('system.errors.backup_not_verifiable'), 'backup_not_verifiable', 409);
        }
        $result = 'ok';
        $tmp = null;
        try {
            $disk = Storage::disk($run->disk);
            if ($run->pruned_at !== null || ! $disk->exists($run->path)) {
                $result = 'missing';
            } else {
                $tmp = $this->tempFile('verify');
                $in = $disk->readStream($run->path);
                $out = fopen($tmp, 'wb');
                stream_copy_to_stream($in, $out);
                fclose($out);
                if (is_resource($in)) {
                    fclose($in);
                }
                if (! hash_equals((string) $run->checksum_sha256, (string) hash_file('sha256', $tmp))) {
                    $result = 'checksum_mismatch';
                } elseif ($run->driver === 'sqlite' && ! $this->sqliteIntact($tmp)) {
                    $result = 'integrity_failed';
                } elseif ($run->driver === 'files' && ! $this->zipReadable($tmp)) {
                    $result = 'integrity_failed';
                }
            }
        } catch (Throwable $e) {
            Log::warning('Backup verify failed.', ['backup' => $run->uuid, 'error' => class_basename($e)]);
            $result = 'missing';
        } finally {
            if (is_string($tmp) && is_file($tmp)) {
                @unlink($tmp);
            }
        }
        $run->forceFill(['verified_at' => now(), 'verify_result' => $result])->save();

        return $result;
    }

    /** @return array<string, mixed> console payload (never the path or the disk root) */
    public function payload(BackupRun $run): array
    {
        return [
            'uuid' => $run->uuid,
            'status' => $run->status->value,
            'type' => $run->type,
            'driver' => $run->driver,
            'trigger' => $run->trigger,
            'triggered_by' => $run->triggeredBy === null ? null : ['uuid' => $run->triggeredBy->uuid, 'name' => $run->triggeredBy->name],
            'size_bytes' => $run->size_bytes,
            'checksum_sha256' => $run->checksum_sha256,
            'error_code' => $run->error_code,
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'verified_at' => $run->verified_at?->toIso8601String(),
            'verify_result' => $run->verify_result,
            'pruned_at' => $run->pruned_at?->toIso8601String(),
            'created_at' => $run->created_at?->toIso8601String(),
        ];
    }

    /** @return array{0: string, 1: string, 2: string} temporary file, extension, driver */
    private function databaseCopy(): array
    {
        $name = (string) (config('legalworkspace.system.backups.connection') ?: config('database.default'));
        $driver = (string) config("database.connections.{$name}.driver");

        return match ($driver) {
            'sqlite' => [$this->sqliteCopy($name), 'sqlite', 'sqlite'],
            'mysql', 'mariadb' => [$this->mysqlDump($name), 'sql', 'mysql'],
            default => throw new BackupFailure('driver_unsupported'),
        };
    }

    private function sqliteCopy(string $connection): string
    {
        $tmp = $this->tempFile('sqlite');
        @unlink($tmp); // VACUUM INTO needs a file that does not exist.
        try {
            DB::connection($connection)->statement("VACUUM INTO '".str_replace("'", "''", $tmp)."'");
        } catch (Throwable $e) {
            throw new BackupFailure('sqlite_copy_failed', $e);
        }
        if (! is_file($tmp) || ! $this->sqliteIntact($tmp)) {
            @unlink($tmp);
            throw new BackupFailure('integrity_failed');
        }

        return $tmp;
    }

    private function sqliteIntact(string $file): bool
    {
        try {
            $pdo = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $rows = $pdo->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
            $pdo = null;

            return $rows === ['ok'];
        } catch (Throwable) {
            return false;
        }
    }

    private function mysqlDump(string $connection): string
    {
        $binary = $this->probe->findExecutable('mysqldump', config('legalworkspace.system.backups.mysqldump_path'));
        if ($binary === null) {
            throw new BackupFailure('mysqldump_unavailable');
        }
        $config = (array) config("database.connections.{$connection}");
        $tmp = $this->tempFile('sql');
        $command = [$binary, '--single-transaction', '--quick', '--routines', '--no-tablespaces',
            '--host='.($config['host'] ?? '127.0.0.1'), '--port='.($config['port'] ?? 3306),
            '--user='.($config['username'] ?? ''), '--result-file='.$tmp, (string) ($config['database'] ?? '')];
        // The password goes through the environment, never the command line.
        $process = new Process($command, null, ['MYSQL_PWD' => (string) ($config['password'] ?? '')],
            null, (float) config('legalworkspace.system.backups.timeout_seconds', 1800));
        try {
            $process->run();
        } catch (Throwable $e) {
            @unlink($tmp);
            throw new BackupFailure('mysqldump_failed', $e);
        }
        if (! $process->isSuccessful() || ! is_file($tmp) || filesize($tmp) === 0
            || ! str_contains((string) file_get_contents($tmp, false, null, max(0, filesize($tmp) - 200)), 'Dump completed')) {
            @unlink($tmp);
            throw new BackupFailure('mysqldump_failed');
        }

        return $tmp;
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function filesArchive(): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new BackupFailure('zip_unavailable');
        }
        $disks = [];
        foreach ((array) config('legalworkspace.system.backups.file_disks') as $name) {
            // Local private disks only (an S3 disk has its own versioning; archiving it through this server is not attempted).
            if (config("filesystems.disks.{$name}.driver") === 'local') {
                $disks[] = $name;
            }
        }
        if ($disks === []) {
            throw new BackupFailure('no_local_file_disks');
        }
        $tmp = $this->tempFile('zip');
        @unlink($tmp);
        $zip = new ZipArchive;
        if ($zip->open($tmp, ZipArchive::CREATE) !== true) {
            throw new BackupFailure('files_archive_failed');
        }
        foreach ($disks as $name) {
            $disk = Storage::disk($name);
            $zip->addEmptyDir($name);
            foreach ($disk->allFiles() as $relative) {
                // Temporary work (OCR pages) and hidden files are not archived.
                if (str_starts_with($relative, '_') || str_starts_with(basename($relative), '.')) {
                    continue;
                }
                $zip->addFile($disk->path($relative), $name.'/'.$relative);
            }
        }
        if (! $zip->close()) {
            throw new BackupFailure('files_archive_failed');
        }

        return [$tmp, 'zip', 'files'];
    }

    private function zipReadable(string $file): bool
    {
        $zip = new ZipArchive;
        $ok = $zip->open($file, ZipArchive::CHECKCONS) === true;
        if ($ok) {
            $zip->close();
        }

        return $ok;
    }

    private function tempFile(string $extension): string
    {
        $dir = rtrim(sys_get_temp_dir(), '/\\');
        $file = $dir.DIRECTORY_SEPARATOR.'lw-backup-'.Str::random(16).'.'.$extension;
        if (@touch($file) === false) {
            throw new RuntimeException('Temporary file unavailable.');
        }

        return $file;
    }
}
