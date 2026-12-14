<?php

namespace App\Console\Commands;

use App\Services\Analytics\UsageFlush;
use Illuminate\Console\Command;

/** Phase 17 (D14): deletes activity and feature usage rows older than `analytics.retention_days` (default 400). */
class PruneUsageAnalytics extends Command
{
    protected $signature = 'legalworkspace:prune-usage-analytics';

    protected $description = 'Delete activity days and feature usage rows older than the analytics retention period';

    public function handle(UsageFlush $flush): int
    {
        $this->info('Rows deleted: '.$flush->prune());

        return self::SUCCESS;
    }
}
