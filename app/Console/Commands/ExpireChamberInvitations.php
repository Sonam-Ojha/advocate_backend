<?php

namespace App\Console\Commands;

use App\Services\Chambers\ChamberInvitations;
use Illuminate\Console\Command;

/**
 * Marks pending chamber invitations past their expiry as expired (scheduled
 * hourly). Accepting an expired invitation is refused even before this runs.
 */
class ExpireChamberInvitations extends Command
{
    protected $signature = 'legalworkspace:expire-chamber-invitations';

    protected $description = 'Expire chamber invitations that were not answered in time';

    public function handle(ChamberInvitations $invitations): int
    {
        $count = $invitations->expireDue();
        $this->info("Expired {$count} chamber invitation(s).");

        return self::SUCCESS;
    }
}
