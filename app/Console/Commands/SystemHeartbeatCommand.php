<?php

namespace App\Console\Commands;

use App\Services\System\SystemHeartbeat;
use Illuminate\Console\Command;

/** Phase 19 (D7): proves the scheduler runs; the `scheduler` health check reads the age of the last beat. */
class SystemHeartbeatCommand extends Command
{
    protected $signature = 'legalworkspace:heartbeat';

    protected $description = 'Record a scheduler heartbeat (system health)';

    public function handle(SystemHeartbeat $heartbeat): int
    {
        $heartbeat->beat();

        return self::SUCCESS;
    }
}
