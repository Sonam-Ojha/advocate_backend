<?php

namespace App\Jobs;

use App\Services\Reminders\HearingReminders;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Re-plans a practice's upcoming hearing reminders after its reminder settings change. */
class PlanOrganizationReminders implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 600;

    public function __construct(public readonly int $organizationId) {}

    public function uniqueId(): string
    {
        return (string) $this->organizationId;
    }

    public function handle(HearingReminders $reminders): void
    {
        $reminders->planOrganization($this->organizationId);
    }
}
