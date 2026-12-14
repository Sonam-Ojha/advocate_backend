<?php

namespace App\Models;

use App\Enums\FeatureOverrideScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A feature switched on or off for one user, one platform role or one subscription plan (Phase 16, D5). Written only
 * through App\Services\Features\FeatureControl; read through FeatureGate.
 */
class FeatureOverride extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'uuid'];

    protected $hidden = ['id', 'target_user_id', 'target_plan_id', 'created_by', 'updated_by', 'target_key'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['scope' => FeatureOverrideScope::class, 'enabled' => 'boolean', 'expires_at' => 'datetime'];
    }

    public function isActive(): bool
    {
        return $this->expires_at === null || $this->expires_at->isFuture();
    }

    /** @return BelongsTo<User, $this> */
    public function targetUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }

    /** @return BelongsTo<SubscriptionPlan, $this> */
    public function targetPlan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'target_plan_id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
