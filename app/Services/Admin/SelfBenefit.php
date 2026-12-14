<?php

namespace App\Services\Admin;

use App\Models\User;
use App\Support\Api\ApiAbort;

/**
 * An admin never grants access, limits, coupons or feature overrides to their own account, and never suspends or
 * unsuspends it (KNOWN_ISSUES #184; the Phase 16 people actions already refuse `not_yourself`). Checked in the admin
 * controllers, not in the services: those services are also used for the person's own benefits (a referral reward
 * extends the beneficiary's own subscription, an advocate activates their own free plan).
 */
final class SelfBenefit
{
    public static function refuse(User|int|null $target, User $actor): void
    {
        $id = $target instanceof User ? $target->id : $target;
        if ($id !== null && $id === $actor->id) {
            ApiAbort::with(__('admin.errors.not_yourself_benefit'), 'not_yourself', 403);
        }
    }
}
