<?php

namespace App\Console\Commands;

use App\Services\Moderation\Restrictions;
use Illuminate\Console\Command;

/**
 * Ends moderation restrictions whose end date has passed (Phase 14): a suspended account whose
 * suspension ended becomes active again unless another suspension is still running.
 */
class ExpireRestrictions extends Command
{
    protected $signature = 'legalworkspace:expire-restrictions';

    protected $description = 'End moderation restrictions and suspensions whose end date has passed';

    public function handle(Restrictions $restrictions): int
    {
        $count = $restrictions->expire();
        $this->info("Restrictions ended: {$count}");

        return self::SUCCESS;
    }
}
