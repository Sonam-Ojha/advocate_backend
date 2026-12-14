<?php

namespace App\Models;

use App\Enums\PlatformReferralStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One platform growth attribution (Phase 17 D13): who invited whom with which code. One per referee. Not a Phase 13 case
 * referral (CaseReferral). Status changes only through App\Services\Referrals\PlatformReferrals / ReferralRewards.
 */
class PlatformReferral extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'uuid'];

    protected $hidden = ['id', 'referrer_id', 'referee_id', 'referral_code_id', 'referral_campaign_id', 'referee_phone_hash', 'referee_email_hash'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => PlatformReferralStatus::class,
            'registered_at' => 'datetime',
            'qualified_at' => 'datetime',
            'rewarded_at' => 'datetime',
            'rejected_at' => 'datetime',
            'last_checked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    /** @return BelongsTo<User, $this> */
    public function referee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referee_id');
    }

    /** @return BelongsTo<ReferralCampaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(ReferralCampaign::class, 'referral_campaign_id');
    }

    /** @return HasMany<ReferralReward, $this> */
    public function rewards(): HasMany
    {
        return $this->hasMany(ReferralReward::class);
    }
}
