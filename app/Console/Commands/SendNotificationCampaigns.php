<?php

namespace App\Console\Commands;

use App\Services\Platform\Campaigns\Campaigns;
use Illuminate\Console\Command;

/** Starts scheduled notification campaigns that are due and resumes unfinished sends (Phase 18, D9; every minute). */
class SendNotificationCampaigns extends Command
{
    protected $signature = 'legalworkspace:send-campaigns';

    protected $description = 'Queue the notification campaigns that are due';

    public function handle(Campaigns $campaigns): int
    {
        $count = $campaigns->dispatchDue();
        $this->info("Queued {$count} campaign(s).");

        return self::SUCCESS;
    }
}
