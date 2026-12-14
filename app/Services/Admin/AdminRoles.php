<?php

namespace App\Services\Admin;

use App\Enums\AdminPermission;
use App\Models\AdminRole;
use App\Models\User;
use App\Support\Api\ApiAbort;
use Illuminate\Support\Str;

/**
 * Admin roles (Phase 16, D2): presets from AdminPermission::presets() (created when missing, editable) and custom
 * roles. Nobody can put a permission into a role that they do not hold themselves (no privilege escalation).
 */
class AdminRoles
{
    /** Creates the preset roles that are missing (idempotent); returns all roles. */
    public function ensurePresets(): void
    {
        foreach (AdminPermission::presets() as $key => $permissions) {
            AdminRole::query()->firstOrCreate(['key' => $key], ['is_preset' => true, 'permissions' => $permissions]);
        }
    }

    public function preset(string $key): AdminRole
    {
        $this->ensurePresets();

        return AdminRole::query()->where('key', $key)->firstOrFail();
    }

    public function displayName(?AdminRole $role): ?string
    {
        if ($role === null) {
            return null;
        }

        return $role->is_preset ? __("admin.roles.presets.{$role->key}") : $role->name;
    }

    /** @param list<string> $permissions */
    public function create(string $name, ?string $description, array $permissions, array $actorPermissions, User $actor): AdminRole
    {
        $permissions = $this->clean($permissions, $actorPermissions);

        return AdminRole::query()->create([
            'key' => 'custom-'.Str::lower(Str::random(10)),
            'name' => $name,
            'description' => $description,
            'is_preset' => false,
            'permissions' => $permissions,
            'created_by' => $actor->id,
        ]);
    }

    /**
     * @param  list<string>|null  $permissions
     * @param  list<string>  $actorPermissions
     */
    public function update(AdminRole $role, ?string $name, ?string $description, ?array $permissions, array $actorPermissions): AdminRole
    {
        $changes = [];
        if ($permissions !== null) {
            $next = $this->clean($permissions, $actorPermissions);
            // Taking away a permission the actor does not hold is escalation too: it would let them shape roles above them.
            $removed = array_diff($role->permissionList(), $next);
            if (array_diff($removed, $actorPermissions) !== []) {
                ApiAbort::with(__('admin.errors.permission_not_held'), 'permission_not_held', 403);
            }
            $changes['permissions'] = $next;
        }
        if (! $role->is_preset) {
            if ($name !== null) {
                $changes['name'] = $name;
            }
            if ($description !== null) {
                $changes['description'] = $description;
            }
        }
        $role->forceFill($changes)->save();

        return $role;
    }

    public function delete(AdminRole $role): void
    {
        if ($role->is_preset) {
            ApiAbort::with(__('admin.errors.preset_role'), 'preset_role', 422);
        }
        if ($role->admins()->exists()) {
            ApiAbort::with(__('admin.errors.role_in_use'), 'role_in_use', 422);
        }
        $role->delete();
    }

    /**
     * @param  list<string>  $permissions
     * @param  list<string>  $actorPermissions
     * @return list<string>
     */
    private function clean(array $permissions, array $actorPermissions): array
    {
        $permissions = array_values(array_unique(array_intersect($permissions, AdminPermission::values())));
        if (array_diff($permissions, $actorPermissions) !== []) {
            ApiAbort::with(__('admin.errors.permission_not_held'), 'permission_not_held', 403);
        }
        sort($permissions);

        return $permissions;
    }
}
