<?php

namespace App\Console\Commands;

use App\Services\Analytics\UsageFlush;
use Illuminate\Console\Command;

/** Phase 17 (D14): writes the cached activity days and feature usage counters to the database. */
class FlushUsageAnalytics extends Command
{
    protected $signature = 'legalworkspace:flush-usage-analytics';

    protected $description = 'Write the buffered activity days and feature usage counters to the database';

    public function handle(UsageFlush $flush): int
    {
        $result = $flush->flush();
        $this->info("Activity rows: {$result['activity']}, feature counters: {$result['features']}");

        return self::SUCCESS;
    }
}
