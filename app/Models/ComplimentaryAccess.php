<?php

namespace App\Models;

use App\Enums\ComplimentaryType;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Free access granted to an advocate by the Super Admin (Phase 11):
 * lifetime (no expiry) or temporary (until `expires_at`). Rows are kept as
 * the access history; grant, extend and revoke only through
 * App\Services\Billing\ComplimentaryAccessManager.
 */
#[Hidden(['id', 'user_id', 'granted_by', 'revoked_by', 'subscription_plan_id'])]
class ComplimentaryAccess extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'uuid'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => ComplimentaryType::class,
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'system' => 'boolean',
        ];
    }

    /**
     * Access that is valid now: not revoked and lifetime or not yet expired.
     *
     * @param  Builder<self>  $query
     */
    public function scopeCurrent(Builder $query, ?Carbon $now = null): void
    {
        $now ??= Carbon::now();
        $query->whereNull('revoked_at')
            ->where('starts_at', '<=', $now)
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
    }

    public function isCurrent(?Carbon $now = null): bool
    {
        $now ??= Carbon::now();

        return $this->revoked_at === null && $this->starts_at <= $now && ($this->expires_at === null || $this->expires_at > $now);
    }

    /** Phase 17 D5: null = every feature, no limits; set = that plan's current version entitlements. */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    /** @return BelongsTo<User, $this> */
    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }
}
