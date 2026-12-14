<?php

namespace App\Models;

use App\Enums\CouponPurchaseType;
use App\Enums\CouponType;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A discount code (Phase 17 D10). Created and edited only by admins (CouponAdmin); validated and reserved only by
 * App\Services\Billing\CouponEngine. Never deleted: deactivated, so redemption history stays.
 */
#[Hidden(['id', 'user_id', 'plan_ids', 'created_by', 'updated_by'])]
class Coupon extends Model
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
            'type' => CouponType::class,
            'purchase_type' => CouponPurchaseType::class,
            'value' => 'integer',
            'plan_ids' => 'array',
            'min_amount_minor' => 'integer',
            'max_discount_minor' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'max_redemptions' => 'integer',
            'max_per_user' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<CouponRedemption, $this> */
    public function redemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class);
    }

    public static function normalize(string $code): string
    {
        return strtoupper(trim($code));
    }
}
