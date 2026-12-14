<?php

namespace App\Console\Commands;

use App\Enums\BackupStatus;
use App\Services\System\Backups;
use Illuminate\Console\Command;

/**
 * Phase 19 (D8; docs/BACKUPS.md). Without options: a backup now (database, plus files when the setting is on), then retention.
 * With --scheduled (the hourly schedule): only when backups are on, at the configured hour, once a day.
 */
class SystemBackup extends Command
{
    protected $signature = 'legalworkspace:backup {--scheduled : Only at the configured hour, once a day, when backups are on}';

    protected $description = 'Back up the database (and the private files when enabled) to the private backups disk';

    public function handle(Backups $backups): int
    {
        $runs = $backups->runScheduled(! $this->option('scheduled'));
        if ($runs === []) {
            $this->line('No backup due.');

            return self::SUCCESS;
        }
        $failed = false;
        foreach ($runs as $run) {
            $failed = $failed || $run->status !== BackupStatus::Succeeded;
            $this->line(sprintf('%s %s: %s%s (%s bytes)', $run->uuid, $run->type, $run->status->value,
                $run->error_code ? ' '.$run->error_code : '', $run->size_bytes ?? 0));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
