<?php

namespace App\Console\Commands;

use App\Services\Practice\AdvocateStatistics;
use Illuminate\Console\Command;

/**
 * Recomputes advocate_statistics from the practice tables (scheduled daily;
 * the API also refreshes an advocate's row after each change).
 */
class RefreshAdvocateStatistics extends Command
{
    protected $signature = 'legalworkspace:refresh-advocate-statistics';

    protected $description = 'Recompute advocate-wise case, client and invitation counts';

    public function handle(AdvocateStatistics $statistics): int
    {
        $count = $statistics->refreshAll();
        $this->info("Refreshed statistics for {$count} advocate(s).");

        return self::SUCCESS;
    }
}
