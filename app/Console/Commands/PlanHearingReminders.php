<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\Reminders\HearingReminders;
use Illuminate\Console\Command;

/**
 * Plans (or re-plans) the reminders of every upcoming scheduled hearing.
 * Run once after deploying Phase 07 (hearings copied from cases.next_hearing_date
 * have no reminders yet); safe to run again at any time (planning is idempotent).
 */
class PlanHearingReminders extends Command
{
    protected $signature = 'legalworkspace:plan-hearing-reminders';

    protected $description = 'Plan reminders for all upcoming scheduled hearings';

    public function handle(HearingReminders $reminders): int
    {
        $total = 0;
        foreach (Organization::query()->pluck('id') as $organizationId) {
            $total += $reminders->planOrganization($organizationId);
        }
        $this->info("Planned reminders for {$total} hearing(s).");

        return self::SUCCESS;
    }
}
