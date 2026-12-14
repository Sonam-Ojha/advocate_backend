<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 19 (docs/PHASE_19_PLAN.md D13): the preset roles that already exist get the security center and system operations
 * permissions, as in AdminPermission::presets(). Additive only: nothing an admin set earlier is removed; custom roles are left as
 * they are.
 */
return new class extends Migration
{
    private const NEW = [
        'super_admin' => ['security.view', 'security.edit', 'system.view', 'system.edit'],
        'support_admin' => ['security.view'],
        'technical_admin' => ['system.view', 'system.edit', 'security.view'],
    ];

    public function up(): void
    {
        foreach (self::NEW as $key => $new) {
            foreach (DB::table('admin_roles')->where('key', $key)->where('is_preset', true)->get() as $role) {
                $current = json_decode((string) $role->permissions, true) ?: [];
                $merged = array_values(array_unique([...$current, ...$new]));
                if ($merged !== $current) {
                    DB::table('admin_roles')->where('id', $role->id)->update(['permissions' => json_encode($merged), 'updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::NEW as $key => $new) {
            foreach (DB::table('admin_roles')->where('key', $key)->where('is_preset', true)->get() as $role) {
                $current = json_decode((string) $role->permissions, true) ?: [];
                DB::table('admin_roles')->where('id', $role->id)->update([
                    'permissions' => json_encode(array_values(array_diff($current, $new))),
                    'updated_at' => now(),
                ]);
            }
        }
    }
};
