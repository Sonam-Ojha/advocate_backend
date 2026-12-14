<?php

namespace App\Services\Referrals;

use App\Enums\BillingAuditType;
use App\Enums\CouponPurchaseType;
use App\Enums\CouponType;
use App\Models\Coupon;
use App\Models\ReferralReward;
use App\Services\Billing\BillingAuditLog;
use App\Services\Billing\CouponEngine;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;

/**
 * Adapter between `discount_coupon` referral rewards and the Phase 17 coupons of group B (docs/PAYMENT_ARCHITECTURE.md).
 *
 * A reward becomes a user-specific, single-use coupon (`coupons.user_id` = the beneficiary, max 1 redemption, valid until the
 * reward's expiry). It is redeemed only through B's checkout (CouponEngine::evaluate / reserve / confirm), so every coupon
 * rule (owner, dates, limits, plan, minimum amount) is enforced there. `Coupons::create()` needs an admin actor, so the row
 * is written here with B's model and recorded in B's billing audit log with no actor and `source: referral_reward`.
 * When the coupons table is not there, nothing is faked: the reward stays `pending` (`coupon_service_unavailable`).
 */
class ReferralCouponIssuer
{
    public const UNAVAILABLE = 'coupon_service_unavailable';

    public function __construct(private readonly BillingAuditLog $audit) {}

    /**
     * @return array<string, mixed>|null what was issued, or null when coupons cannot be issued
     */
    public function issue(ReferralReward $reward): ?array
    {
        if (! $this->available()) {
            return null;
        }
        $fixed = $reward->discount_type === 'fixed';

        for ($attempt = 0; $attempt < 8; $attempt++) {
            try {
                $coupon = Coupon::query()->create([
                    'code' => Coupon::normalize('REF'.$this->random(9)),
                    'name' => 'Referral reward',
                    'type' => $fixed ? CouponType::Fixed : CouponType::Percent,
                    'value' => $fixed ? $reward->value : min(100, $reward->value),
                    'currency' => $fixed ? strtoupper((string) config('legalworkspace.subscriptions.currency', 'INR')) : null,
                    'plan_ids' => null,
                    'user_id' => $reward->user_id,
                    'purchase_type' => CouponPurchaseType::Any,
                    'starts_at' => now(),
                    'ends_at' => $reward->expires_at,
                    'max_redemptions' => 1,
                    'max_per_user' => 1,
                    'is_active' => true,
                    'created_by' => null,
                ]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }
            $this->audit->record(BillingAuditType::CouponCreated, $reward->user, null, [
                'coupon' => $coupon->code, 'type' => $coupon->type->value, 'value' => $coupon->value, 'source' => 'referral_reward', 'reward' => $reward->uuid,
            ]);

            return ['coupon' => $coupon->uuid, 'code' => $coupon->code];
        }

        throw new \RuntimeException('Could not generate a unique coupon code.');
    }

    /** Deactivates the coupon of a revoked reward if it has not been used (or reserved by a checkout). */
    public function cancel(ReferralReward $reward): bool
    {
        if (! $this->available()) {
            return false;
        }
        $coupon = Coupon::query()->where('uuid', $reward->applied['coupon'] ?? '')->lockForUpdate()->first();
        if ($coupon === null || ! $coupon->is_active || app(CouponEngine::class)->usedCount($coupon) > 0) {
            return false;
        }
        $coupon->forceFill(['is_active' => false])->save();

        return true;
    }

    private function available(): bool
    {
        return class_exists(Coupon::class) && Schema::hasTable('coupons');
    }

    private function random(int $length): string
    {
        $alphabet = ReferralCodes::ALPHABET;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }
}
