<?php

namespace App\Console\Commands;

use App\Services\Chambers\ChamberStatistics;
use Illuminate\Console\Command;

/**
 * Recomputes chamber_statistics from the practice tables (scheduled daily;
 * the API also refreshes a chamber's row after member, invitation and
 * assignment changes).
 */
class RefreshChamberStatistics extends Command
{
    protected $signature = 'legalworkspace:refresh-chamber-statistics';

    protected $description = 'Recompute per-chamber member, work and invitation counts';

    public function handle(ChamberStatistics $statistics): int
    {
        $count = $statistics->refreshAll();
        $this->info("Refreshed statistics for {$count} chamber(s).");

        return self::SUCCESS;
    }
}
