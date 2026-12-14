<?php

namespace App\Console\Commands;

use App\Services\Auth\AuthAnalytics;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Prints the tracked sign-in, OTP and SMS figures for a period (JSON).
 * Counts only; the Super Admin analytics screens come in Phase 15.
 */
class AuthStats extends Command
{
    protected $signature = 'legalworkspace:auth-stats
        {--from= : Start date (YYYY-MM-DD), default 7 days ago}
        {--to= : End date (YYYY-MM-DD), default today}';

    protected $description = 'Show sign-in, OTP and SMS analytics for a period';

    public function handle(AuthAnalytics $analytics): int
    {
        try {
            $from = $this->option('from') ? Carbon::parse((string) $this->option('from'))->startOfDay() : now()->subDays(7)->startOfDay();
            $to = $this->option('to') ? Carbon::parse((string) $this->option('to'))->endOfDay() : now()->endOfDay();
        } catch (\Throwable) {
            $this->error('Dates must be YYYY-MM-DD.');

            return self::INVALID;
        }

        $this->line((string) json_encode($analytics->summary($from, $to), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
