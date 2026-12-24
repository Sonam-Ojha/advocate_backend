<?php

namespace App\Console\Commands;

use App\Services\Reminders\DailyDigest;
use Illuminate\Console\Command;

/** Sends the advocates' morning summaries that are due (scheduled every fifteen minutes; once per user and day). */
class SendDailyDigest extends Command
{
    protected $signature = 'legalworkspace:send-daily-digest';

    protected $description = 'Send the morning summary of hearings, tasks and missing next dates';

    public function handle(DailyDigest $digest): int
    {
        $count = $digest->sendDue();
        $this->info("Summaries for {$count} user(s).");

        return self::SUCCESS;
    }
}
