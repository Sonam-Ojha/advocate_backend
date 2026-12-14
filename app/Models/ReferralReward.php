<?php

namespace App\Models;

use App\Enums\ReferralRewardStatus;
use App\Enums\ReferralRewardType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A non-cash platform referral reward (Phase 17 D13). Created and granted only by App\Services\Referrals\ReferralRewards;
 * an admin may revoke one (reason, audited) but never edit its value. Unique per referral + beneficiary + type.
 */
class ReferralReward extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'uuid'];

    protected $hidden = ['id', 'platform_referral_id', 'user_id', 'revoked_by'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => ReferralRewardType::class,
            'status' => ReferralRewardStatus::class,
            'value' => 'integer',
            'applied' => 'array',
            'expires_at' => 'datetime',
            'granted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PlatformReferral, $this> */
    public function referral(): BelongsTo
    {
        return $this->belongsTo(PlatformReferral::class, 'platform_referral_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }
}
