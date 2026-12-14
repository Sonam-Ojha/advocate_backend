<?php

namespace App\Services\Billing;

use App\Enums\BillingAuditType;
use App\Models\Coupon;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Admin changes to coupons (Phase 17 D10): create, edit, activate / deactivate. The code never changes after creation
 * and coupons are never deleted, so redemption history keeps its meaning; a redemption keeps the discount it got.
 * Audited in the billing audit log (the controller adds the admin audit entry).
 */
class Coupons
{
    public function __construct(private readonly BillingAuditLog $audit) {}

    /** @param  array<string, mixed>  $data */
    public function create(array $data, User $actor): Coupon
    {
        return DB::transaction(function () use ($data, $actor) {
            $coupon = new Coupon($data);
            $coupon->code = Coupon::normalize((string) $data['code']);
            $coupon->created_by = $actor->id;
            $coupon->updated_by = $actor->id;
            $coupon->save();
            $this->audit->record(BillingAuditType::CouponCreated, null, $actor, ['coupon' => $coupon->code, 'type' => $coupon->type->value, 'value' => $coupon->value]);

            return $coupon;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string> changed fields
     */
    public function update(Coupon $coupon, array $data, User $actor): array
    {
        unset($data['code']);

        return DB::transaction(function () use ($coupon, $data, $actor) {
            $coupon->fill($data);
            $changed = array_keys($coupon->getDirty());
            if ($changed !== []) {
                $coupon->updated_by = $actor->id;
                $coupon->save();
                $this->audit->record(BillingAuditType::CouponUpdated, null, $actor, ['coupon' => $coupon->code, 'changed' => $changed]);
            }

            return $changed;
        });
    }
}
