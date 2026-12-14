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
use App\Services\Admin\TwoFactor\RecoveryCodes;
use App\Services\Admin\TwoFactor\Totp;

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
     * Sign in as an admin for the next requests (web session; admin flag and fresh re-authentication by default). Since
     * Phase 19 the admin flag means the console is open, i.e. two-factor was passed; see asAdminAwaitingTwoFactor().
     */
    protected function asAdmin(User $user, bool $adminSession = true, bool $reauth = true): static
    {
        $headers = $this->adminWeb($user, $adminSession);
        if (! $reauth) {
            $this->withSession(['admin_reauth_at' => null]);
        }

        return $this->withHeaders($headers);
    }

    /**
     * Phase 19 (D2): signed in on the website after the password of the admin sign-in, the two-factor code not entered yet
     * (the console is closed; `admin:pending` routes answer).
     */
    protected function asAdminAwaitingTwoFactor(User $user): static
    {
        $headers = $this->adminWeb($user, adminSession: false);
        $this->withSession([
            'admin_pending' => ['user' => $user->uuid, 'at' => now()->getTimestamp()],
            'admin_reauth_at' => now()->getTimestamp(),
        ]);

        return $this->withHeaders($headers);
    }

    /** Phase 19: confirmed two-factor for $user's admin row; returns the base32 secret (generate codes with Totp::code()). */
    protected function enableTwoFactor(User $user): string
    {
        $totp = app(Totp::class);
        $secret = $totp->secret();
        PlatformAdmin::query()->where('user_id', $user->id)->firstOrFail()->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => app(RecoveryCodes::class)->hashAll(['aaaaa-bbbbb', 'ccccc-ddddd']),
            'two_factor_last_step' => null,
        ])->save();
        app(AdminAccess::class)->forget();

        return $secret;
    }
}
