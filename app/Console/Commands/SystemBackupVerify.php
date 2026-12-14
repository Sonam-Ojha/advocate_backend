<?php

namespace App\Console\Commands;

use App\Enums\BackupStatus;
use App\Models\BackupRun;
use App\Services\System\Backups;
use Illuminate\Console\Command;

/** Phase 19 (D8; docs/BACKUPS.md): checks a stored backup (file present, SHA-256, SQLite integrity) before a restore. */
class SystemBackupVerify extends Command
{
    protected $signature = 'legalworkspace:backup-verify {backup? : Backup uuid (default: the latest successful database backup)}';

    protected $description = 'Verify a stored backup: file present, checksum and (SQLite) integrity';

    public function handle(Backups $backups): int
    {
        $uuid = $this->argument('backup');
        $run = $uuid !== null
            ? BackupRun::query()->where('uuid', $uuid)->first()
            : BackupRun::query()->where('type', 'database')->where('status', BackupStatus::Succeeded->value)->whereNull('pruned_at')->latest('id')->first();
        if ($run === null || $run->status !== BackupStatus::Succeeded) {
            $this->error('No successful backup found.');

            return self::FAILURE;
        }
        $result = $backups->verify($run);
        $this->line(sprintf('%s (%s, %s): %s', $run->uuid, $run->type, $run->finished_at?->toIso8601String(), $result));

        return $result === 'ok' ? self::SUCCESS : self::FAILURE;
    }
}
