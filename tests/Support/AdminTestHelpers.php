<?php

namespace Tests\Support;

use App\Enums\AdminLevel;
use App\Enums\AdminStatus;
use App\Enums\PlatformRole;
use App\Models\AdminRole;
use App\Models\PlatformAdmin;
use App\Models\User;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminRoles;

/**
 * Phase 16 admin fixtures (use with AuthTestHelpers + PracticeTestHelpers). Admin requests go through a web cookie session
 * (`adminWeb()` in PracticeTestHelpers); `asAdmin()` adds the headers to the following requests.
 */
trait AdminTestHelpers
{
    /** The Owner Admin: a bootstrap `super_admin` account whose row is provisioned on first use. */
    protected function ownerAdmin(): User
    {
        $user = $this->makeUser(PlatformRole::SuperAdmin, ['password' => $this->strongPassword()]);
        app(AdminAccess::class)->forget();
        $row = app(AdminAccess::class)->for($user);
        $this->assertNotNull($row);
        if (! $row->isOwner()) {
            PlatformAdmin::query()->where('owner_slot', 1)->update(['owner_slot' => null, 'level' => AdminLevel::Admin->value]);
            $row->forceFill(['level' => AdminLevel::Owner, 'owner_slot' => 1, 'admin_role_id' => null])->save();
            app(AdminAccess::class)->forget();
        }

        return $user;
    }

    /**
     * An admin with a role holding exactly $permissions (a custom role), or a preset role key.
     *
     * @param  list<string>|string  $permissions
     */
    protected function adminWith(array|string $permissions, ?User $user = null): User
    {
        $user ??= $this->makeUser(PlatformRole::SuperAdmin, ['password' => $this->strongPassword()]);
        $role = is_string($permissions)
            ? app(AdminRoles::class)->preset($permissions)
            : AdminRole::query()->create(['key' => 'custom-'.bin2hex(random_bytes(5)), 'name' => 'Test role', 'is_preset' => false, 'permissions' => $permissions]);
        // An owner must exist first, or this account would be provisioned as the owner.
        if (! PlatformAdmin::query()->where('owner_slot', 1)->exists()) {
            $this->ownerAdmin();
        }
        PlatformAdmin::query()->updateOrCreate(['user_id' => $user->id], [
            'level' => AdminLevel::Admin, 'owner_slot' => null, 'admin_role_id' => $role->id,
            'status' => AdminStatus::Active, 'granted_at' => now(),
        ]);
        app(AdminAccess::class)->forget();

        return $user;
    }

    /**
     * Sign in as an admin for the next requests (web session; admin flag and fresh re-authentication by default).
     */
    protected function asAdmin(User $user, bool $adminSession = true, bool $reauth = true): static
    {
        $headers = $this->adminWeb($user, $adminSession);
        if (! $reauth) {
            $this->withSession(['admin_reauth_at' => null]);
        }

        return $this->withHeaders($headers);
    }
}
