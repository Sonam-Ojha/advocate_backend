<?php

namespace App\Console\Commands;

use App\Models\OtpCode;
use App\Services\Auth\AuthEvents;
use Illuminate\Console\Command;

/**
 * Closes one-time codes that expired unused and records an `otp_expired`
 * event for each (scheduled every ten minutes; codes are pruned only after
 * this has run, see OtpCode::prunable()). Codes created before tracking
 * existed have no tracking id: they are closed without an event.
 */
class RecordOtpExpiries extends Command
{
    protected $signature = 'legalworkspace:record-otp-expiries';

    protected $description = 'Record OTP codes that expired unused (Super Admin analytics)';

    public function handle(AuthEvents $events): int
    {
        $recorded = 0;

        OtpCode::query()
            ->whereNull('consumed_at')
            ->whereNull('outcome')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById(200, function ($codes) use ($events, &$recorded) {
                foreach ($codes as $code) {
                    // Claim the row first so overlapping runs never count a code twice.
                    $claimed = OtpCode::query()->whereKey($code->id)->whereNull('outcome')->update(['outcome' => 'expired']);
                    if ($claimed === 1 && $code->tracking_id !== null) {
                        $events->otpExpired($code);
                        $recorded++;
                    }
                }
            });

        $this->info("Recorded {$recorded} expired code(s).");

        return self::SUCCESS;
    }
}
