<?php

namespace App\Console\Commands;

use App\Services\Billing\ExpiryReminders;
use Illuminate\Console\Command;

/**
 * Sends subscription expiry reminders and the grace / read-only notices
 * (Phase 11, scheduled hourly). Safe to run again: every message is sent
 * once per advocate and event. Does nothing while enforcement is off.
 */
class SendSubscriptionReminders extends Command
{
    protected $signature = 'legalworkspace:send-subscription-reminders';

    protected $description = 'Send subscription expiry reminders and grace / read-only notices';

    public function handle(ExpiryReminders $reminders): int
    {
        $sent = $reminders->run();
        $closed = $reminders->closeAbandonedPayments();
        $this->info("Sent {$sent['reminders']} expiry reminder(s) and {$sent['notices']} notice(s); closed {$closed} unfinished payment(s).");

        return self::SUCCESS;
    }
}
