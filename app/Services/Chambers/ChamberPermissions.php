<?php

namespace App\Services\Chambers;

use App\Enums\ChamberPermission;
use App\Enums\MembershipRole;
use App\Models\Organization;

/**
 * Effective permissions of a membership (Phase 08).
 *
 *   owner / admin  → every permission, always;
 *   custom list    → organization_user.permissions when set (per member);
 *   role list      → organizations.settings.role_permissions[role] when the
 *                    chamber changed it, else config('legalworkspace.chambers.role_permissions').
 */
class ChamberPermissions
{
    /** @return array<int, string> every permission key, in display order */
    public function all(): array
    {
        return ChamberPermission::values();
    }

    /** @return array<int, string> */
    public function forRole(Organization $organization, MembershipRole $role): array
    {
        if ($role->hasEverything()) {
            return $this->all();
        }
        $custom = $organization->settings['role_permissions'][$role->value] ?? null;

        return $this->clean(is_array($custom) ? $custom : $this->defaults($role));
    }

    /** @return array<int, string> */
    public function defaults(MembershipRole $role): array
    {
        if ($role->hasEverything()) {
            return $this->all();
        }

        return $this->clean((array) config("legalworkspace.chambers.role_permissions.{$role->value}", []));
    }

    public function isRoleCustomized(Organization $organization, MembershipRole $role): bool
    {
        return is_array($organization->settings['role_permissions'][$role->value] ?? null);
    }

    /**
     * @param  array<int, string>|string|null  $custom  the pivot value (JSON string or array)
     * @return array<int, string>
     */
    public function effective(Organization $organization, MembershipRole $role, array|string|null $custom): array
    {
        if ($role->hasEverything()) {
            return $this->all();
        }
        $custom = $this->decode($custom);

        return $custom !== null ? $this->clean($custom) : $this->forRole($organization, $role);
    }

    /** @param  array<int, string>  $permissions */
    public function setForRole(Organization $organization, MembershipRole $role, array $permissions): void
    {
        $settings = $organization->settings ?? [];
        $settings['role_permissions'][$role->value] = $this->clean($permissions);
        $organization->forceFill(['settings' => $settings])->save();
    }

    public function resetRole(Organization $organization, MembershipRole $role): void
    {
        $settings = $organization->settings ?? [];
        unset($settings['role_permissions'][$role->value]);
        if (($settings['role_permissions'] ?? null) === []) {
            unset($settings['role_permissions']);
        }
        $organization->forceFill(['settings' => $settings === [] ? null : $settings])->save();
    }

    /**
     * @param  array<int, string>|string|null  $value
     * @return array<int, string>|null
     */
    public function decode(array|string|null $value): ?array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? array_values(array_filter($value, 'is_string')) : null;
    }

    /**
     * Known keys only, in display order, no duplicates.
     *
     * @param  array<int, mixed>  $permissions
     * @return array<int, string>
     */
    private function clean(array $permissions): array
    {
        return array_values(array_intersect($this->all(), $permissions));
    }
}
