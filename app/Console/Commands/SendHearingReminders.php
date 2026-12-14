<?php

namespace App\Console\Commands;

use App\Services\Reminders\HearingReminders;
use Illuminate\Console\Command;

/** Claims due hearing reminders and queues one SendHearingReminder job each (scheduled every minute). */
class SendHearingReminders extends Command
{
    protected $signature = 'legalworkspace:send-hearing-reminders {--limit= : Reminders to claim in this run}';

    protected $description = 'Queue the hearing reminders that are due';

    public function handle(HearingReminders $reminders): int
    {
        $limit = $this->option('limit') !== null ? max(1, (int) $this->option('limit')) : null;
        $count = $reminders->dispatchDue($limit);
        $this->info("Queued {$count} reminder(s).");

        return self::SUCCESS;
    }
}
