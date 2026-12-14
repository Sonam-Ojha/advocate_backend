<?php

namespace App\Services\Admin;

use App\Enums\AdminLevel;
use App\Enums\AdminStatus;
use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\AdminRole;
use App\Models\PlatformAdmin;
use App\Models\User;
use App\Support\Api\ApiAbort;
use Illuminate\Support\Facades\DB;

/**
 * Admin accounts and their access (Phase 16, D1–D2; SUPER_ADMIN_REQUIREMENTS §2.2–§2.3). Every rule here is enforced on the
 * server, whatever the UI shows:
 *  - nobody suspends, revokes, demotes or changes the role of the Owner Admin (the owner neither);
 *  - nobody acts on their own admin access;
 *  - nobody assigns a role holding a permission they do not hold themselves;
 *  - ownership moves only through transferOwnership() (owner only, re-authenticated by the route) or the
 *    `legalworkspace:transfer-owner` command, in one transaction (the unique owner_slot keeps exactly one owner).
 */
class AdminUsers
{
    public function __construct(
        private readonly AdminAccess $access,
        private readonly AdminRoles $roles,
        private readonly AdminAudit $audit,
        private readonly AdminNotices $notices,
    ) {}

    /** A new account for console work only (bootstrap role `super_admin`: no advocate portal, no app). It sets its password through "Forgot password". */
    public function createAccount(string $name, string $email, AdminRole $role, User $actor): PlatformAdmin
    {
        $this->ensureAssignable($role, $actor);

        return DB::transaction(function () use ($name, $email, $role, $actor) {
            $user = new User;
            $user->forceFill([
                'name' => $name,
                'email' => $email,
                'status' => UserStatus::Active,
                'preferred_locale' => app()->getLocale(),
            ])->save();
            $user->assignRole(PlatformRole::SuperAdmin->value);
            $admin = $this->grant($user, $role, $actor);
            $this->audit->record('admins.create', 'admins', $this->target($admin), null, ['name' => $name, 'email' => $email, 'role' => $role->key]);

            return $admin;
        });
    }

    /** Gives admin access to an existing account (an accepted invitation, or a revoked admin invited again). */
    public function grant(User $user, AdminRole $role, User $actor): PlatformAdmin
    {
        $admin = PlatformAdmin::query()->updateOrCreate(['user_id' => $user->id], [
            'level' => AdminLevel::Admin,
            'owner_slot' => null,
            'admin_role_id' => $role->id,
            'status' => AdminStatus::Active,
            'granted_by' => $actor->id,
            'granted_at' => now(),
            'status_changed_by' => null,
            'status_changed_at' => null,
            'status_reason' => null,
        ]);
        $this->access->forget($user);

        return $admin->load('role', 'user');
    }

    public function changeRole(PlatformAdmin $admin, AdminRole $role, User $actor): PlatformAdmin
    {
        $this->ensureCanActOn($admin, $actor);
        $this->ensureAssignable($role, $actor);
        // Moving someone off a role with permissions the actor lacks would also be acting above their level.
        if ($admin->role !== null) {
            $this->ensureAssignable($admin->role, $actor);
        }
        $before = ['role' => $admin->role?->key];
        $admin->forceFill(['admin_role_id' => $role->id])->save();
        $this->access->forget($admin->user);
        $this->audit->record('admins.role_changed', 'admins', $this->target($admin), $before, ['role' => $role->key]);

        return $admin->load('role');
    }

    public function setStatus(PlatformAdmin $admin, AdminStatus $status, string $reason, User $actor): PlatformAdmin
    {
        $this->ensureCanActOn($admin, $actor);
        if ($admin->role !== null) {
            $this->ensureAssignable($admin->role, $actor);
        }
        $before = ['status' => $admin->status->value];
        $admin->forceFill([
            'status' => $status,
            'status_changed_by' => $actor->id,
            'status_changed_at' => now(),
            'status_reason' => $reason,
        ])->save();
        $this->access->forget($admin->user);
        $this->audit->record('admins.'.$status->value, 'admins', $this->target($admin), $before, ['status' => $status->value], $reason);
        $this->notices->adminAccessChanged($admin->user, $status);

        return $admin;
    }

    public function transferOwnership(PlatformAdmin $to, User $actor, string $reason): void
    {
        $from = $this->access->for($actor);
        if ($from === null || ! $from->isOwner()) {
            ApiAbort::with(__('admin.errors.owner_only'), 'owner_only', 403);
        }
        if ($to->id === $from->id || ! $to->isActive() || ! $to->user?->isActive()) {
            ApiAbort::with(__('admin.errors.transfer_target'), 'transfer_target_invalid', 422);
        }
        $this->moveOwnership($from, $to, $actor, $reason);
    }

    /** Server-side recovery (`legalworkspace:transfer-owner`); also used by transferOwnership(). */
    public function moveOwnership(?PlatformAdmin $from, PlatformAdmin $to, ?User $actor, string $reason): void
    {
        DB::transaction(function () use ($from, $to) {
            $superAdmin = $this->roles->preset('super_admin');
            if ($from !== null) {
                // The previous owner keeps every permission as a Super Admin (§2.2.3).
                $from->forceFill(['level' => AdminLevel::Admin, 'owner_slot' => null, 'admin_role_id' => $superAdmin->id])->save();
            }
            PlatformAdmin::query()->where('owner_slot', 1)->where('id', '!=', $to->id)
                ->update(['level' => AdminLevel::Admin->value, 'owner_slot' => null, 'admin_role_id' => $superAdmin->id]);
            $to->forceFill(['level' => AdminLevel::Owner, 'owner_slot' => 1, 'admin_role_id' => null, 'status' => AdminStatus::Active])->save();
        });
        $this->access->forget();
        $this->audit->record('admins.ownership_transferred', 'admins', $this->target($to),
            ['owner' => $from?->user?->uuid], ['owner' => $to->user?->uuid], $reason, actor: $actor);
    }

    public function ensureCanActOn(PlatformAdmin $admin, User $actor): void
    {
        if ($admin->isOwner()) {
            ApiAbort::with(__('admin.errors.owner_protected'), 'owner_protected', 403);
        }
        if ($admin->user_id === $actor->id) {
            ApiAbort::with(__('admin.errors.not_yourself'), 'not_yourself', 403);
        }
    }

    public function ensureAssignable(AdminRole $role, User $actor): void
    {
        if (array_diff($role->permissionList(), $this->access->permissions($actor)) !== []) {
            ApiAbort::with(__('admin.errors.permission_not_held'), 'permission_not_held', 403);
        }
    }

    /** @return array{type: string, uuid: string} */
    private function target(PlatformAdmin $admin): array
    {
        return ['type' => 'admin', 'uuid' => (string) $admin->uuid];
    }
}
