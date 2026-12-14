<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Enums\ReconciliationStatus;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One attempt to pay for a subscription plan (Phase 11). Created by
 * App\Services\Billing\Checkout; only a verified gateway webhook
 * (App\Services\Billing\PaymentWebhooks) marks it paid or failed. No card,
 * UPI or bank details are ever stored: only the gateway's order and
 * payment ids.
 */
#[Hidden(['id', 'user_id', 'subscription_plan_id', 'gateway_order_id', 'gateway_payment_id', 'plan_version_id', 'coupon_id', 'request_id', 'checkout_data'])]
class Payment extends Model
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
            'status' => PaymentStatus::class,
            'base_minor' => 'integer',
            'discount_minor' => 'integer',
            'tax_minor' => 'integer',
            'amount_minor' => 'integer',
            'plan_snapshot' => 'array',
            'paid_at' => 'datetime',
            'failed_at' => 'datetime',
            // Phase 17 group B.
            'coupon_discount_minor' => 'integer',
            'credit_minor' => 'integer',
            'refunded_minor' => 'integer',
            'checkout_data' => 'array',
            'cancelled_at' => 'datetime',
            'reconciliation_status' => ReconciliationStatus::class,
            'reconciled_at' => 'datetime',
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

    /**
     * The plan's name as it was when the payment was made, in the given (or the request's)
     * language: the Hindi name when the plan had one, otherwise its default name.
     */
    public function planName(?string $locale = null): ?string
    {
        $snapshot = $this->plan_snapshot ?? [];
        $hindi = ($locale ?? app()->getLocale()) === 'hi' ? ($snapshot['name_hi'] ?? null) : null;

        return $hindi ?: ($snapshot['name'] ?? null);
    }

    /** @return HasOne<Invoice, $this> */
    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    /** @return BelongsTo<SubscriptionPlanVersion, $this> */
    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlanVersion::class, 'plan_version_id');
    }

    /** @return BelongsTo<Coupon, $this> */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /** @return HasOne<CouponRedemption, $this> */
    public function redemption(): HasOne
    {
        return $this->hasOne(CouponRedemption::class);
    }

    /** @return HasMany<PaymentRefund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class)->orderBy('id');
    }

    /** @return HasMany<PaymentDispute, $this> */
    public function disputes(): HasMany
    {
        return $this->hasMany(PaymentDispute::class)->orderBy('id');
    }

    /** @return HasMany<PaymentWebhookEvent, $this> */
    public function webhookEvents(): HasMany
    {
        return $this->hasMany(PaymentWebhookEvent::class)->orderBy('id');
    }

    /** Refund state for lists: none | partial | full (from the stored status). */
    public function refundState(): string
    {
        return match ($this->status) {
            PaymentStatus::Refunded => 'full',
            PaymentStatus::PartiallyRefunded => 'partial',
            default => 'none',
        };
    }
}
