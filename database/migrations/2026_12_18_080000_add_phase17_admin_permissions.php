<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 17 (docs/PHASE_17_PLAN.md D19): the preset roles that already exist get the new business permissions.
 * Additive only: a permission an admin removed from a preset earlier stays removed; nothing else changes.
 * Custom roles are left as they are (an admin with `roles.edit` adds the new permissions to them).
 */
return new class extends Migration
{
    private const NEW = [
        'plans.view', 'plans.edit', 'subscriptions.view', 'subscriptions.edit', 'coupons.view', 'coupons.edit',
        'payments.view', 'payments.edit', 'payments.refund', 'payments.export', 'invoices.view', 'invoices.export',
        'referrals.view', 'referrals.edit', 'analytics.view', 'analytics.export', 'expenses.view', 'expenses.edit',
        'expenses.export', 'reports.view', 'reports.edit',
    ];

    public function up(): void
    {
        foreach (DB::table('admin_roles')->whereIn('key', ['super_admin', 'finance_admin'])->where('is_preset', true)->get() as $role) {
            $current = json_decode((string) $role->permissions, true) ?: [];
            $merged = array_values(array_unique([...$current, ...self::NEW]));
            if ($merged !== $current) {
                DB::table('admin_roles')->where('id', $role->id)->update(['permissions' => json_encode($merged), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        foreach (DB::table('admin_roles')->whereIn('key', ['super_admin', 'finance_admin'])->where('is_preset', true)->get() as $role) {
            $current = json_decode((string) $role->permissions, true) ?: [];
            DB::table('admin_roles')->where('id', $role->id)->update([
                'permissions' => json_encode(array_values(array_diff($current, self::NEW))),
                'updated_at' => now(),
            ]);
        }
    }
};
