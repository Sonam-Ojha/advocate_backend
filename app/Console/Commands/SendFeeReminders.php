<?php

namespace App\Console\Commands;

use App\Services\Features\FeatureGate;
use App\Services\Finance\FeeNotices;
use Illuminate\Console\Command;

/**
 * Client fee reminders (Phase 13, scheduled daily): before the due date, on
 * it and at intervals after it, as each practice has set; plus one notice to
 * the advocate when a fee becomes overdue. Safe to run again: every message
 * is sent once per fee, day and reader.
 */
class SendFeeReminders extends Command
{
    protected $signature = 'legalworkspace:send-fee-reminders';

    protected $description = 'Send client fee reminders and overdue notices';

    public function handle(FeeNotices $notices, FeatureGate $features): int
    {
        if (! $features->globallyEnabled('billing')) {
            $this->info('Client fees are switched off.');

            return self::SUCCESS;
        }
        $sent = $notices->run();
        $this->info("Sent {$sent['due']} due reminder(s), {$sent['overdue']} overdue reminder(s) and {$sent['advocate']} overdue notice(s) to advocates.");

        return self::SUCCESS;
    }
}
