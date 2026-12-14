<?php

namespace App\Models;

use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An advocate's current trial or paid period (Phase 11, one row per
 * advocate). Change it only through App\Services\Billing\Subscriptions;
 * what it means today (trial, active, grace, expired) is computed by
 * App\Services\Billing\SubscriptionAccess.
 */
#[Hidden(['id', 'user_id', 'subscription_plan_id', 'plan_version_id', 'scheduled_plan_version_id'])]
class Subscription extends Model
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
            'status' => SubscriptionStatus::class,
            'source' => SubscriptionSource::class,
            'started_at' => 'datetime',
            'current_period_start' => 'datetime',
            'ends_at' => 'datetime',
            'trial_started_at' => 'datetime',
            'scheduled_change_at' => 'datetime',
            'cancel_at_period_end' => 'boolean',
            'cancel_requested_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'suspended_at' => 'datetime',
            'suspended_from' => SubscriptionStatus::class,
            'status_changed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<SubscriptionPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    /** Phase 17: the terms this subscription bought (null on rows made before versions, or a platform trial). */
    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlanVersion::class, 'plan_version_id');
    }

    /** Phase 17: the downgrade / plan change applied at the period end. */
    public function scheduledVersion(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlanVersion::class, 'scheduled_plan_version_id');
    }

    /** @return HasMany<SubscriptionEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SubscriptionEvent::class);
    }

    /**
     * The terms access reads: the bought version, or the plan's current terms for an older row without one
     * (null during a platform trial).
     */
    public function terms(): ?SubscriptionPlanVersion
    {
        if ($this->plan_version_id !== null) {
            return $this->planVersion;
        }

        return $this->plan?->unsavedVersion();
    }
}
