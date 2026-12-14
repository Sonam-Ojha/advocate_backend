<?php

namespace App\Console\Commands;

use App\Services\System\SystemHealth;
use Illuminate\Console\Command;

/** Phase 19 (D7): runs every health check, stores the run and notifies the system admins about state changes. */
class SystemHealthCheck extends Command
{
    protected $signature = 'legalworkspace:health-check';

    protected $description = 'Run the system health checks and alert the admins about changes';

    public function handle(SystemHealth $health): int
    {
        $run = $health->run('schedule');
        $this->info('Overall: '.$run->status->value);
        $rows = [];
        foreach ($run->checks as $name => $check) {
            $rows[] = [$name, $check['status'], $check['code'], $check['value'] ?? ''];
        }
        $this->table(['Check', 'Status', 'Code', 'Value'], $rows);

        return self::SUCCESS;
    }
}
