<?php

namespace App\Console\Commands;

use App\Models\ErrorOccurrence;
use App\Models\HealthCheckRun;
use Illuminate\Console\Command;

/**
 * Phase 19 (D7, D9): deletes health check runs and error occurrences past their retention (30 days by default). Error groups,
 * backup rows and audit entries are kept.
 */
class PruneSystemRecords extends Command
{
    protected $signature = 'legalworkspace:prune-system-records';

    protected $description = 'Delete old health check runs and error occurrences';

    public function handle(): int
    {
        $runs = HealthCheckRun::query()->where('created_at', '<', now()->subDays(max(1, (int) config('legalworkspace.system.health.retention_days', 30))))->delete();
        $occurrences = ErrorOccurrence::query()->where('occurred_at', '<', now()->subDays(max(1, (int) config('legalworkspace.system.errors.retention_days', 30))))->delete();
        $this->info("Health check runs deleted: {$runs}; error occurrences deleted: {$occurrences}");

        return self::SUCCESS;
    }
}
