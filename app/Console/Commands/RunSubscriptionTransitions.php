<?php

namespace App\Console\Commands;

use App\Services\Billing\SubscriptionTransitions;
use Illuminate\Console\Command;

/**
 * Writes time-based subscription changes (Phase 17 D7, scheduled hourly): grace, expired, cancelled at the period end,
 * scheduled plan changes, and the free-launch notices / paid-mode start (D4). Safe to run again. Never charges anyone.
 */
class RunSubscriptionTransitions extends Command
{
    protected $signature = 'legalworkspace:subscription-transitions';

    protected $description = 'Apply time-based subscription status changes and the free-launch transition';

    public function handle(SubscriptionTransitions $transitions): int
    {
        $done = $transitions->run();
        $this->info(sprintf(
            'Cancelled %d, plan changes %d, grace %d, expired %d, free-launch notices %d%s.',
            $done['cancelled'], $done['changed'], $done['grace'], $done['expired'], $done['notices'],
            $done['paid_mode_started'] ? ', paid mode started' : '',
        ));

        return self::SUCCESS;
    }
}
