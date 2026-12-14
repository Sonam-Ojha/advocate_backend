<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A platform referral campaign window with an optional reward limit (Phase 17 D13). */
class ReferralCampaign extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'uuid'];

    protected $hidden = ['id', 'created_by'];

    /** @var array<string, mixed> */
    protected $attributes = ['is_active' => true];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'max_rewarded_referrals' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function runningAt(CarbonInterface $at): bool
    {
        return $this->is_active && $this->starts_at->lte($at) && ($this->ends_at === null || $this->ends_at->gt($at));
    }

    /** @return HasMany<PlatformReferral, $this> */
    public function referrals(): HasMany
    {
        return $this->hasMany(PlatformReferral::class);
    }
}
