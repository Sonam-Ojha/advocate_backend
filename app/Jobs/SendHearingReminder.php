<?php

namespace App\Jobs;

use App\Services\Reminders\HearingReminders;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one hearing reminder that the scheduler claimed (status "queued").
 * Safe to retry: HearingReminders::deliver() ignores reminders that are no
 * longer queued and Notifier never sends a channel twice.
 */
class SendHearingReminder implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly int $reminderId) {}

    public function handle(HearingReminders $reminders): void
    {
        $reminders->deliver($this->reminderId);
    }
}
