<?php

namespace Database\Seeders;

use App\Enums\Permission as PermissionName;
use App\Enums\PlatformRole;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Idempotent: safe to run on every deploy (`php artisan db:seed --class=...`).
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (PermissionName::cases() as $permission) {
            Permission::findOrCreate($permission->value, 'web');
        }

        foreach (PlatformRole::cases() as $platformRole) {
            Role::findOrCreate($platformRole->value, 'web')
                ->syncPermissions($platformRole->permissions());
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
