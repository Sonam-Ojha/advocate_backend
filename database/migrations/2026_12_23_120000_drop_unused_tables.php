<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Drops tables that no code reads or writes (planned features that were never built: finance, referrals, moderation,
 * court tracking, feedback board and others). Every one of them was empty. Their schema is kept in
 * Legal-Workspace-dropped-tables-schema-2026-12-23.sql. `coupons` and `report_schedules` stay because `payments` and
 * `report_runs` still have a foreign key to them.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = [
        'advocate_connections',
        'advocate_profile_items',
        'ai_cost_settings',
        'ai_infrastructure_costs',
        'ai_model_prices',
        'announcement_receipts',
        'announcements',
        'business_expenses',
        'case_referral_events',
        'case_referral_files',
        'case_referrals',
        'cause_list_items',
        'client_fee_items',
        'client_fees',
        'client_payment_allocations',
        'client_payments',
        'community_settings',
        'content_reports',
        'coupon_redemptions',
        'court_case_entries',
        'court_case_trackings',
        'court_data_providers',
        'court_reporters',
        'court_requests',
        'court_settings',
        'courtroom_updates',
        'courtrooms',
        'courts',
        'feature_requests',
        'feature_votes',
        'feedback_events',
        'feedback_items',
        'finance_audit_logs',
        'finance_categories',
        'finance_entries',
        'finance_entry_files',
        'finance_settings',
        'moderation_actions',
        'moderation_appeals',
        'platform_referrals',
        'referral_campaigns',
        'referral_codes',
        'referral_rewards',
        'referral_settings',
        'user_restrictions',
    ];

    public function up(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();
    }

    /** The tables were unused and empty; restore them from the saved schema file if they are ever needed. */
    public function down(): void {}
};
