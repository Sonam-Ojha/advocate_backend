<?php

namespace App\Services\Billing;

use App\Enums\BillingAuditType;
use App\Enums\CouponPurchaseType;
use App\Enums\CouponRedemptionStatus;
use App\Enums\CouponType;
use App\Enums\PaymentStatus;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Payment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Coupons (Phase 17 D10; docs/PAYMENT_ARCHITECTURE.md). Every check is made here, on the server:
 *
 *  - quote(): whether the code applies to this advocate, plan and amount, and the discount (percent or fixed, capped by
 *    the coupon's maximum and by the amount: the payable amount never goes below 0);
 *  - reserve(): inside the checkout transaction with the coupon row locked (lockForUpdate), the limits are counted again
 *    (reserved + confirmed uses, globally and per advocate), so two checkouts racing for the last use cannot both get it;
 *  - confirm() when the payment is paid, release() when it fails, is cancelled or abandoned.
 *
 * One coupon per payment (unique payment id on redemptions; no stacking). Refusal codes are stable (`coupon_*`).
 */
class CouponEngine
{
    public function __construct(private readonly BillingAuditLog $audit) {}

    public function find(string $code, bool $lock = false): ?Coupon
    {
        $query = Coupon::query()->where('code', Coupon::normalize($code));

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    /**
     * @return array{refusal: ?string, discount_minor: int}
     */
    public function evaluate(Coupon $coupon, User $user, SubscriptionPlan $plan, int $amountMinor, string $currency, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $refusal = match (true) {
            ! $coupon->is_active => 'coupon_invalid',
            // Before the dates: another person's coupon must look like no coupon at all, never "expired" / "not started".
            $coupon->user_id !== null && $coupon->user_id !== $user->id => 'coupon_invalid',
            $coupon->starts_at !== null && $coupon->starts_at->gt($now) => 'coupon_not_started',
            $coupon->ends_at !== null && $coupon->ends_at->lte($now) => 'coupon_expired',
            ! empty($coupon->plan_ids) && ! in_array($plan->id, array_map('intval', (array) $coupon->plan_ids), true) => 'coupon_not_for_plan',
            $coupon->type === CouponType::Fixed && $coupon->currency !== null && strtoupper($coupon->currency) !== strtoupper($currency) => 'coupon_not_for_plan',
            $coupon->min_amount_minor !== null && $amountMinor < $coupon->min_amount_minor => 'coupon_min_amount',
            default => null,
        };
        if ($refusal === null && $coupon->purchase_type !== CouponPurchaseType::Any) {
            $paidBefore = Payment::query()->where('user_id', $user->id)->whereIn('status', PaymentStatus::paidValues())->where('amount_minor', '>', 0)->exists();
            $refusal = match ($coupon->purchase_type) {
                CouponPurchaseType::FirstPurchase => $paidBefore ? 'coupon_first_purchase_only' : null,
                CouponPurchaseType::Renewal => $paidBefore ? null : 'coupon_renewal_only',
                default => null,
            };
        }
        if ($refusal === null) {
            $refusal = $this->limitRefusal($coupon, $user);
        }

        return ['refusal' => $refusal, 'discount_minor' => $refusal === null ? $this->discount($coupon, $amountMinor) : 0];
    }

    public function discount(Coupon $coupon, int $amountMinor): int
    {
        $amountMinor = max(0, $amountMinor);
        $discount = $coupon->type === CouponType::Percent
            ? intdiv($amountMinor * min(100, max(0, $coupon->value)), 100)
            : max(0, $coupon->value);
        if ($coupon->max_discount_minor !== null) {
            $discount = min($discount, $coupon->max_discount_minor);
        }

        return min($discount, $amountMinor);
    }

    /** Uses that hold a place against the limits: reserved (a payment in progress) and confirmed (paid). */
    public function usedCount(Coupon $coupon, ?User $user = null): int
    {
        return CouponRedemption::query()->where('coupon_id', $coupon->id)
            ->when($user !== null, fn ($q) => $q->where('user_id', $user->id))
            ->whereIn('status', [CouponRedemptionStatus::Reserved->value, CouponRedemptionStatus::Confirmed->value])
            ->count();
    }

    private function limitRefusal(Coupon $coupon, User $user): ?string
    {
        if ($coupon->max_redemptions !== null && $this->usedCount($coupon) >= $coupon->max_redemptions) {
            return 'coupon_limit_reached';
        }
        if ($coupon->max_per_user !== null && $this->usedCount($coupon, $user) >= $coupon->max_per_user) {
            return 'coupon_user_limit_reached';
        }

        return null;
    }

    /** Must run inside the checkout transaction, with $coupon loaded through find(lock: true). */
    public function reserve(Coupon $coupon, User $user, Payment $payment, int $discountMinor): CouponRedemption
    {
        $redemption = CouponRedemption::query()->create([
            'coupon_id' => $coupon->id,
            'user_id' => $user->id,
            'payment_id' => $payment->id,
            'status' => CouponRedemptionStatus::Reserved,
            'discount_minor' => $discountMinor,
            'currency' => $payment->currency,
            'reserved_at' => now(),
        ]);
        $this->audit->record(BillingAuditType::CouponReserved, $user, $user, [
            'coupon' => $coupon->code, 'payment' => $payment->uuid, 'discount_minor' => $discountMinor,
        ]);

        return $redemption;
    }

    /** The payment was paid: the use counts for good (also when it had been released earlier and the money came anyway). */
    public function confirm(Payment $payment): void
    {
        CouponRedemption::query()->where('payment_id', $payment->id)
            ->where('status', '!=', CouponRedemptionStatus::Confirmed->value)
            ->update(['status' => CouponRedemptionStatus::Confirmed->value, 'confirmed_at' => now(), 'released_at' => null, 'release_reason' => null, 'updated_at' => now()]);
    }

    /** The payment will not be paid (failed | cancelled | abandoned | gateway_error): the place is given back. */
    public function release(Payment $payment, string $reason): void
    {
        $released = CouponRedemption::query()->where('payment_id', $payment->id)
            ->where('status', CouponRedemptionStatus::Reserved->value)
            ->update(['status' => CouponRedemptionStatus::Released->value, 'released_at' => now(), 'release_reason' => $reason, 'updated_at' => now()]);
        if ($released > 0) {
            $this->audit->record(BillingAuditType::CouponReleased, $payment->user, null, [
                'coupon' => $payment->coupon_code, 'payment' => $payment->uuid, 'reason' => $reason,
            ]);
        }
    }
}
