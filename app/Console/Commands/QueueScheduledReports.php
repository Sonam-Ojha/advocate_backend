<?php

namespace App\Console\Commands;

use App\Services\Reports\ReportRunner;
use Illuminate\Console\Command;

/** Phase 17 (D18): queues the scheduled business reports whose time has come (one run per schedule and period). */
class QueueScheduledReports extends Command
{
    protected $signature = 'legalworkspace:queue-scheduled-reports';

    protected $description = 'Queue the scheduled business reports that are due';

    public function handle(ReportRunner $runner): int
    {
        $this->info('Report runs queued: '.$runner->queueDue());

        return self::SUCCESS;
    }
}
