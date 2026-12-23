<?php

namespace App\Models;

use App\Enums\OtpPurpose;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * Internal model; never exposed through the API.
 *
 * Codes are pruned daily (`model:prune`, routes/console.php) one day after
 * they expire: the hourly send limit only looks at the last hour, so older
 * rows (phone number, IP) serve no purpose. Before that, codes that expired
 * unused are closed with outcome "expired" and counted in `auth_events`
 * (legalworkspace:record-otp-expiries), so analytics outlive the rows.
 */
#[Fillable(['tracking_id', 'phone', 'purpose', 'code_hash', 'demo_code', 'attempts', 'expires_at', 'consumed_at', 'outcome', 'ip_address'])]
#[Hidden(['code_hash', 'demo_code'])]
class OtpCode extends Model
{
    use MassPrunable;

    /**
     * @return Builder<OtpCode>
     */
    public function prunable(): Builder
    {
        // Codes that expired unused wait until legalworkspace:record-otp-expiries has counted them
        // (it runs every ten minutes); after a week they go regardless, so the table stays small
        // even if the scheduler was stopped.
        return static::where(fn (Builder $q) => $q
            ->where(fn (Builder $closed) => $closed
                ->where('expires_at', '<', now()->subDay())
                ->where(fn (Builder $done) => $done->whereNotNull('outcome')->orWhereNotNull('consumed_at')))
            ->orWhere('expires_at', '<', now()->subDays(7)));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'purpose' => OtpPurpose::class,
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    /**
     * Codes that can still be used.
     *
     * @param  Builder<OtpCode>  $query
     */
    public function scopeUsable(Builder $query): void
    {
        $query->whereNull('consumed_at')->where('expires_at', '>', now());
    }
}
