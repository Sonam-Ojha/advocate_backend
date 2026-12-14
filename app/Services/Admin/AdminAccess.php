<?php

namespace App\Services\Admin;

use App\Enums\AdminLevel;
use App\Enums\AdminPermission;
use App\Enums\AdminStatus;
use App\Enums\PlatformRole;
use App\Models\PlatformAdmin;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Who may use the Super Admin console, and with which permissions (Phase 16, D1–D2). The only reader of
 * `platform_admins` for access decisions. Admin access never widens PracticeAccess or ClientPortalAccess.
 *
 * Accounts that hold the bootstrap `super_admin` role (made by `legalworkspace:create-super-admin`) get their
 * `platform_admins` row on first use: the first one becomes the Owner Admin, later ones Super Admins.
 */
class AdminAccess
{
    private const MEMO = 'admin_access_memo';

    public function __construct(private readonly AdminRoles $roles) {}

    /** The user's active admin row, or null. Memoised on the request object (controllers and services are reused between requests). */
    public function for(?User $user): ?PlatformAdmin
    {
        $row = $user === null ? null : $this->row($user);

        return $row !== null && $row->isActive() ? $row : null;
    }

    /** The row whatever its status (admin user management). */
    public function rowOf(User $user): ?PlatformAdmin
    {
        return $this->row($user);
    }

    /** @return list<string> */
    public function permissions(?User $user): array
    {
        $admin = $this->for($user);
        if ($admin === null) {
            return [];
        }
        if ($admin->isOwner()) {
            return AdminPermission::values();
        }

        return array_values(array_intersect(AdminPermission::values(), $admin->role?->permissionList() ?? []));
    }

    public function can(?User $user, AdminPermission|string $permission): bool
    {
        $key = $permission instanceof AdminPermission ? $permission->value : $permission;

        return in_array($key, $this->permissions($user), true);
    }

    /** Forget memoised rows (after a change in the same request). */
    public function forget(?User $user = null): void
    {
        $memo = request()->attributes->get(self::MEMO, []);
        if ($user === null) {
            $memo = [];
        } else {
            unset($memo[$user->id]);
        }
        request()->attributes->set(self::MEMO, $memo);
    }

    private function row(User $user): ?PlatformAdmin
    {
        $attributes = request()->attributes;
        $memo = $attributes->get(self::MEMO, []);
        if (! array_key_exists($user->id, $memo)) {
            $memo[$user->id] = PlatformAdmin::query()->with('role')->where('user_id', $user->id)->first()
                ?? $this->provisionBootstrap($user);
            $attributes->set(self::MEMO, $memo);
        }

        return $memo[$user->id];
    }

    /** Payload for auth/me: null for people without admin access. */
    public function summary(User $user): ?array
    {
        $admin = $this->for($user);
        if ($admin === null) {
            return null;
        }

        return [
            'level' => $admin->level->value,
            'role' => $admin->isOwner() ? null : $admin->role?->key,
            'role_name' => $admin->isOwner() ? null : $this->roles->displayName($admin->role),
            'permissions' => $this->permissions($user),
        ];
    }

    private function provisionBootstrap(User $user): ?PlatformAdmin
    {
        if (! $user->hasRole(PlatformRole::SuperAdmin->value)) {
            return null;
        }

        return DB::transaction(function () use ($user) {
            $existing = PlatformAdmin::query()->where('user_id', $user->id)->lockForUpdate()->first();
            if ($existing !== null) {
                return $existing->load('role');
            }
            $hasOwner = PlatformAdmin::query()->where('owner_slot', 1)->lockForUpdate()->exists();

            return PlatformAdmin::query()->create([
                'user_id' => $user->id,
                'level' => $hasOwner ? AdminLevel::Admin : AdminLevel::Owner,
                'owner_slot' => $hasOwner ? null : 1,
                'admin_role_id' => $hasOwner ? $this->roles->preset('super_admin')->id : null,
                'status' => AdminStatus::Active,
                'granted_at' => now(),
            ])->load('role');
        });
    }
}
