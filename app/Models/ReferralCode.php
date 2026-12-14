<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A user's platform referral code (Phase 17 D13): one per account, made on demand by App\Services\Referrals\ReferralCodes. */
class ReferralCode extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'uuid'];

    protected $hidden = ['id', 'user_id'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['disabled_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
