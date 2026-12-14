<?php

namespace App\Services\Moderation;

use App\Enums\RestrictionKind;
use App\Enums\UserStatus;
use App\Models\User;
use App\Models\UserRestriction;
use App\Support\Api\ApiAbort;

/**
 * Active moderation restrictions (Phase 14): `community` (no posts or comments), `messaging` (no new
 * conversations and no messages in groups; existing direct and case conversations keep working so
 * client work is never cut off) and `suspension` (account suspended: the `active` middleware refuses
 * every request). Expired ones are lifted by `legalworkspace:expire-restrictions`.
 */
class Restrictions
{
    public function active(User $user, RestrictionKind $kind): ?UserRestriction
    {
        return UserRestriction::query()
            ->where('user_id', $user->id)->where('kind', $kind->value)->whereNull('lifted_at')
            ->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->latest('id')->first();
    }

    /** 403 `restricted` (with the end date) when the user has an active restriction of this kind. */
    public function ensureAllowed(User $user, RestrictionKind $kind): void
    {
        $restriction = $this->active($user, $kind);
        if ($restriction !== null) {
            ApiAbort::with(__('moderation.restricted_'.$kind->value), 'restricted', 403, [
                'restriction' => $kind->value,
                'ends_at' => $restriction->ends_at?->toIso8601String(),
            ]);
        }
    }

    /** Lifts restrictions whose end has passed; a suspended account becomes active again. */
    public function expire(): int
    {
        $count = 0;
        UserRestriction::query()->whereNull('lifted_at')->whereNotNull('ends_at')->where('ends_at', '<=', now())->get()
            ->each(function (UserRestriction $restriction) use (&$count) {
                $restriction->forceFill(['lifted_at' => now()])->save();
                $count++;
                if ($restriction->kind === RestrictionKind::Suspension) {
                    $this->restoreIfFree($restriction->user);
                }
            });

        return $count;
    }

    /** Reactivates an account suspended by moderation once no suspension is active. */
    public function restoreIfFree(?User $user): void
    {
        if ($user !== null && $user->status === UserStatus::Suspended && $this->active($user, RestrictionKind::Suspension) === null) {
            $user->forceFill(['status' => UserStatus::Active])->save();
        }
    }
}
