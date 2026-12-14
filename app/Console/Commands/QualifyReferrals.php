<?php

namespace App\Console\Commands;

use App\Enums\PlatformReferralStatus;
use App\Enums\ReferralRewardStatus;
use App\Models\PlatformReferral;
use App\Services\Referrals\ReferralRewards;
use App\Services\Referrals\ReferralSettings;
use Illuminate\Console\Command;

/**
 * Platform referrals (Phase 17 D13), scheduled hourly and idempotent: expires pending rewards past their date, evaluates
 * registered referrals against the qualification rule (granting rewards through ReferralRewards) and retries pending
 * rewards of qualified referrals. With the program off only the expiry runs.
 */
class QualifyReferrals extends Command
{
    protected $signature = 'legalworkspace:qualify-referrals';

    protected $description = 'Qualify platform referrals and grant their rewards';

    public function handle(ReferralRewards $rewards, ReferralSettings $settings): int
    {
        $expired = $rewards->expire();
        $current = $settings->current();
        if (! $current->enabled) {
            $this->info("Referral program is off. Expired {$expired} reward(s).");

            return self::SUCCESS;
        }

        $batch = max(1, (int) config('legalworkspace.referrals.qualify_batch', 500));
        $counts = [ReferralRewards::QUALIFIED => 0, ReferralRewards::REJECTED => 0, ReferralRewards::WAITING => 0, ReferralRewards::SKIPPED => 0];
        // Least recently checked first, so a large backlog is worked through over several runs.
        $due = PlatformReferral::query()->where('status', PlatformReferralStatus::Registered->value)
            ->orderByRaw('CASE WHEN last_checked_at IS NULL THEN 0 ELSE 1 END')->orderBy('last_checked_at')->orderBy('id')
            ->limit($batch)->get();
        foreach ($due as $referral) {
            $counts[$rewards->evaluate($referral, $current)]++;
        }

        $retried = 0;
        PlatformReferral::query()->where('status', PlatformReferralStatus::Qualified->value)
            ->whereHas('rewards', fn ($q) => $q->where('status', ReferralRewardStatus::Pending->value))
            ->orderBy('id')->limit($batch)->get()
            ->each(function (PlatformReferral $referral) use ($rewards, &$retried) {
                $retried += $rewards->retry($referral);
            });

        $this->info(sprintf('Qualified %d, rejected %d, waiting %d; granted %d pending reward(s); expired %d.',
            $counts[ReferralRewards::QUALIFIED], $counts[ReferralRewards::REJECTED], $counts[ReferralRewards::WAITING], $retried, $expired));

        return self::SUCCESS;
    }
}
