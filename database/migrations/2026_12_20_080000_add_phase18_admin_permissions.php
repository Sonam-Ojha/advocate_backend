<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 18 (docs/PHASE_18_PLAN.md D11): the preset roles that already exist get the new platform-control permissions, as in
 * AdminPermission::presets(). Additive only: nothing an admin set earlier is removed; custom roles are left as they are.
 */
return new class extends Migration
{
    private const NEW = [
        'super_admin' => [
            'app_control.view', 'app_control.edit', 'feature_board.view', 'feature_board.edit', 'notifications.view',
            'notifications.create', 'notifications.send', 'integrations.view', 'integrations.edit',
        ],
        'support_admin' => ['feature_board.view', 'notifications.view'],
        'content_manager' => ['notifications.view', 'notifications.create', 'notifications.send', 'feature_board.view', 'feature_board.edit'],
        'technical_admin' => ['app_control.view', 'app_control.edit', 'integrations.view', 'integrations.edit', 'feature_board.view'],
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
