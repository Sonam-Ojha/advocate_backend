<?php

namespace App\Jobs;

use App\Models\BackupRun;
use App\Services\System\Backups;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * "Back up now" from the console (Phase 19, D8): makes the queued database backup, then a files archive when the setting is on,
 * then applies retention. One attempt: a failed run is stored as failed, never retried silently.
 */
class RunBackup implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public function __construct(public readonly int $runId, public readonly bool $includeFiles = false)
    {
        $this->timeout = self::maxSeconds();
    }

    /** Longest a run may take: the database step and the files archive, each up to `backups.timeout_seconds`, plus a margin. */
    public static function maxSeconds(): int
    {
        return 2 * max(60, (int) config('legalworkspace.system.backups.timeout_seconds', 1800)) + 300;
    }

    public function handle(Backups $backups): void
    {
        $run = BackupRun::query()->find($this->runId);
        if ($run === null) {
            return;
        }
        $backups->execute($run);
        if ($this->includeFiles) {
            $backups->execute($backups->newRun('files', $run->trigger, $run->triggeredBy));
        }
        $backups->prune();
    }

    public function failed(?Throwable $e): void
    {
        $run = BackupRun::query()->find($this->runId);
        if ($run !== null && in_array($run->status->value, ['queued', 'running'], true)) {
            app(Backups::class)->fail($run, 'interrupted', $e);
        }
    }
}
