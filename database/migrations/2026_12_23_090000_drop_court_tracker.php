<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * The court tracker (Phase 12: court data providers, case court records, cause lists, the court directory and master
 * data, the live court room board and its reporters) is removed from the platform. Its tables are dropped and the
 * settings, permissions and plan features that named it are cleaned up. The free-text court fields of cases and
 * hearings (court_name, court_location, judge_name, hearings.courtroom) are case data and stay.
 */
return new class extends Migration
{
    /** Children before parents: cause_list_items and courtroom_updates point at courtrooms, courtrooms at courts. */
    private const TABLES = [
        'court_reporters',
        'courtroom_updates',
        'cause_list_items',
        'courtrooms',
        'courts',
        'court_case_entries',
        'court_case_trackings',
        'court_settings',
        'court_requests',
        'court_data_providers',
    ];

    private const FEATURE = 'court_tracker';

    private const ADMIN_PERMISSIONS = ['courts.view', 'courts.create', 'courts.edit'];

    private const PLATFORM_PERMISSION = 'admin.courts.manage';

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        // Feature switch, its overrides and usage counters.
        foreach (['feature_settings', 'feature_overrides'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->where('feature_key', self::FEATURE)->delete();
            }
        }
        foreach (['feature_usage_users', 'feature_usage_daily'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->where('feature', self::FEATURE)->delete();
            }
        }

        // Rate limits an admin may have saved for the court limiters.
        if (Schema::hasTable('app_settings')) {
            DB::table('app_settings')->whereIn('key', [
                'rate_limits.court_report_per_minute', 'rate_limits.court_directory_per_minute',
                'rate_limits.court_refresh_per_minute', 'rate_limits.court_test_per_minute',
            ])->delete();
        }

        // Plans (and the plan versions subscriptions point at) no longer list the feature.
        foreach (['subscription_plans', 'subscription_plan_versions'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (DB::table($table)->select(['id', 'features'])->get() as $row) {
                $features = json_decode((string) $row->features, true);
                if (! is_array($features) || ! in_array(self::FEATURE, $features, true)) {
                    continue;
                }
                $kept = array_values(array_filter($features, fn ($f) => $f !== self::FEATURE));
                DB::table($table)->where('id', $row->id)->update(['features' => json_encode($kept)]);
            }
        }

        // Super Admin console roles lose the courts.* permissions.
        if (Schema::hasTable('admin_roles')) {
            foreach (DB::table('admin_roles')->select(['id', 'permissions'])->get() as $role) {
                $current = json_decode((string) $role->permissions, true);
                if (! is_array($current) || array_intersect($current, self::ADMIN_PERMISSIONS) === []) {
                    continue;
                }
                DB::table('admin_roles')->where('id', $role->id)->update([
                    'permissions' => json_encode(array_values(array_diff($current, self::ADMIN_PERMISSIONS))),
                    'updated_at' => now(),
                ]);
            }
        }

        // The Spatie permission admin.courts.manage.
        $tables = (array) config('permission.table_names');
        $permissions = $tables['permissions'] ?? 'permissions';
        if (Schema::hasTable($permissions)) {
            $ids = DB::table($permissions)->where('name', self::PLATFORM_PERMISSION)->pluck('id');
            if ($ids->isNotEmpty()) {
                $pivot = (string) (config('permission.column_names.permission_pivot_key') ?: 'permission_id');
                foreach ([$tables['role_has_permissions'] ?? 'role_has_permissions', $tables['model_has_permissions'] ?? 'model_has_permissions'] as $table) {
                    if (Schema::hasTable($table)) {
                        DB::table($table)->whereIn($pivot, $ids)->delete();
                    }
                }
                DB::table($permissions)->whereIn('id', $ids)->delete();
                app(PermissionRegistrar::class)->forgetCachedPermissions();
            }
        }

        // Support tickets filed under the removed "Court tracker" category move to "Other".
        if (Schema::hasTable('support_tickets')) {
            DB::table('support_tickets')->where('category', 'courts')->update(['category' => 'other']);
        }

        // The court_updates notification category (preferences, delivery log, in-app court alerts) is gone.
        foreach (['notification_preferences', 'notification_deliveries'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->where('category', 'court_updates')->delete();
            }
        }
        if (Schema::hasTable('notifications')) {
            DB::table('notifications')->where(fn ($q) => $q
                ->where('data', 'like', '%court.case_approaching%')
                ->orWhere('data', 'like', '%court.case_called%'))->delete();
        }

        // Case timeline entries about the court record (court_record_updated) are gone with it.
        if (Schema::hasTable('case_activities')) {
            DB::table('case_activities')->where('type', 'like', 'court_record%')->delete();
        }
    }

    public function down(): void
    {
        // Not reversible: the court tracker and its data are gone. The original tables are defined in
        // 2026_12_13_090000_create_court_tables.php and 2026_12_17_130000_create_community_admin_tables.php.
    }
};
