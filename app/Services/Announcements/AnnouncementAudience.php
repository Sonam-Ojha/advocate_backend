<?php

namespace App\Services\Announcements;

use App\Enums\AdvocateVerificationStatus;
use App\Enums\PlatformRole;
use App\Enums\SubscriptionStatus;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who an announcement is for (Phase 16, group C). Roles are `advocate` and / or `client`. Plan and verification filters narrow
 * the advocate part only (clients have no plan or verification): an advocate matches when they hold an active subscription row
 * on one of the plans, and, with `verified_only`, when advocate_profiles.verification_status is `verified`. Only active
 * accounts are counted or notified. The same rules exist as a query (estimate, notifications) and as a check for one user.
 */
class AnnouncementAudience
{
    public const ROLES = [PlatformRole::Advocate->value, PlatformRole::Client->value];

    /** @return Builder<User> */
    public function query(Announcement $announcement): Builder
    {
        $roles = array_values(array_intersect(self::ROLES, (array) $announcement->audience_roles));
        $planIds = $this->planIds($announcement);

        return User::query()
            ->where('users.status', UserStatus::Active->value)
            ->where(function (Builder $q) use ($roles, $planIds, $announcement) {
                if ($roles === []) {
                    $q->whereRaw('1 = 0');

                    return;
                }
                if (in_array(PlatformRole::Advocate->value, $roles, true)) {
                    $q->orWhere(function (Builder $w) use ($planIds, $announcement) {
                        $w->whereHas('roles', fn (Builder $r) => $r->where('name', PlatformRole::Advocate->value));
                        if ($planIds !== null) {
                            $w->whereHas('subscription', fn (Builder $s) => $s->whereIn('subscription_plan_id', $planIds)
                                ->where('status', SubscriptionStatus::Active->value));
                        }
                        if ($announcement->verified_only) {
                            $w->whereHas('advocateProfile', fn (Builder $p) => $p->where('verification_status', AdvocateVerificationStatus::Verified->value));
                        }
                    });
                }
                if (in_array(PlatformRole::Client->value, $roles, true)) {
                    $q->orWhereHas('roles', fn (Builder $r) => $r->where('name', PlatformRole::Client->value));
                }
            });
    }

    /** One user (load `roles`, `subscription`, `advocateProfile` first when checking many announcements). */
    public function matches(Announcement $announcement, User $user, ?array $planIds = null): bool
    {
        if (! $user->isActive()) {
            return false;
        }
        $roles = (array) $announcement->audience_roles;
        if (in_array(PlatformRole::Client->value, $roles, true) && $user->hasRole(PlatformRole::Client->value)) {
            return true;
        }
        if (! in_array(PlatformRole::Advocate->value, $roles, true) || ! $user->hasRole(PlatformRole::Advocate->value)) {
            return false;
        }
        $planIds ??= $this->planIds($announcement);
        if ($planIds !== null) {
            $subscription = $user->subscription;
            if ($subscription === null || $subscription->status !== SubscriptionStatus::Active
                || ! in_array((int) $subscription->subscription_plan_id, $planIds, true)) {
                return false;
            }
        }
        if ($announcement->verified_only && $user->advocateProfile?->verification_status !== AdvocateVerificationStatus::Verified) {
            return false;
        }

        return true;
    }

    /** @return list<int>|null null = any plan */
    public function planIds(Announcement $announcement): ?array
    {
        $uuids = $announcement->audience_plans;
        if ($uuids === null || $uuids === []) {
            return null;
        }

        return SubscriptionPlan::query()->whereIn('uuid', $uuids)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
