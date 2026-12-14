<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Phase 17 group A — subscriptions core (docs/SUBSCRIPTION_MANAGEMENT.md, docs/PHASE_17_PLAN.md D1–D7).
 *
 * Additive only (MySQL 8 and SQLite): new plan columns, plan versions, plan invitations, trial claims, the subscription
 * lifecycle history and new settings columns. Backfill keeps every existing record and its meaning:
 *  - plans: `status` from `is_active`; a version 1 row from each plan's current terms;
 *  - every existing subscription points at its plan's version 1, so its terms are kept when the plan changes;
 *  - features that were never gated before Phase 17 (court tracker, legal knowledge, advanced analytics) and the new
 *    split features (groups from community, case referrals from networking, finance reports from finance) are added
 *    to existing plans and their version 1, so nobody loses something they had.
 */
return new class extends Migration
{
    /** New feature keys added to existing plans: key => the existing key that already gave it (null = everyone had it). */
    private const CARRIED_FEATURES = [
        'court_tracker' => null,
        'legal_knowledge' => null,
        'advanced_analytics' => null,
        'groups' => 'community',
        'case_referrals' => 'networking',
        'finance_reports' => 'finance',
    ];

    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->string('status', 20)->default('inactive')->comment('App\Enums\PlanStatus; is_active mirrors active');
            $table->string('visibility', 20)->default('public')->comment('App\Enums\PlanVisibility');
            $table->boolean('is_recommended')->default(false);
            $table->string('duration_unit', 10)->default('months')->comment('App\Enums\DurationUnit');
            $table->unsignedSmallInteger('duration_days')->nullable()->comment('Period length when duration_unit = days');
            $table->unsignedBigInteger('discount_minor')->default(0)->comment('Fixed discount in minor units (with or instead of the percent)');
            $table->string('promo_label', 60)->nullable();
            $table->timestamp('available_from')->nullable();
            $table->timestamp('available_until')->nullable();
            $table->boolean('trial_eligible')->default(true);
            $table->unsignedSmallInteger('trial_days')->nullable()->comment('Null = platform trial days');
            $table->unsignedSmallInteger('grace_days')->nullable()->comment('Null = platform grace days');
            $table->string('renewal_mode', 20)->default('manual')->comment('manual only: no automatic charge exists');
            $table->timestamp('archived_at')->nullable();

            $table->index(['status', 'visibility']);
        });

        Schema::create('subscription_plan_versions', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('subscription_plan_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('billing_cycle', 20)->comment('App\Enums\BillingCycle');
            $table->string('duration_unit', 10)->default('months');
            $table->unsignedSmallInteger('duration_months')->default(0);
            $table->unsignedSmallInteger('duration_days')->nullable();
            $table->unsignedBigInteger('price_minor');
            $table->char('currency', 3);
            $table->unsignedTinyInteger('discount_percent')->default(0);
            $table->unsignedBigInteger('discount_minor')->default(0);
            $table->json('features');
            $table->json('limits')->nullable();
            $table->unsignedSmallInteger('grace_days')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['subscription_plan_id', 'version']);
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->foreignId('plan_version_id')->nullable()->constrained('subscription_plan_versions')->restrictOnDelete()
                ->comment('The terms this subscription bought; access reads them');
            $table->foreignId('scheduled_plan_version_id')->nullable()->constrained('subscription_plan_versions')->restrictOnDelete()
                ->comment('Downgrade / plan change applied at the period end');
            $table->timestamp('scheduled_change_at')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('cancel_requested_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->string('suspended_from', 20)->nullable()->comment('Status before the suspension');
            $table->timestamp('status_changed_at')->nullable();
        });

        Schema::create('subscription_events', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('subscription_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete()->comment('The advocate');
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->string('reason', 60)->comment('Stable reason code, never text');
            $table->string('actor_type', 10)->comment('system | user | admin');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('plan_version_id')->nullable()->constrained('subscription_plan_versions')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['subscription_id', 'id']);
            $table->index(['to_status', 'created_at']);
        });

        Schema::create('plan_invitations', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('subscription_plan_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'subscription_plan_id']);
        });

        // One trial per account and per verified phone number. The phone is never stored: SHA-256 of the normalised number.
        Schema::create('trial_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->char('phone_hash', 64)->nullable()->unique();
            $table->foreignId('subscription_plan_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('claimed_at');
        });

        Schema::table('complimentary_accesses', function (Blueprint $table) {
            $table->foreignId('subscription_plan_id')->nullable()->constrained()->restrictOnDelete()
                ->comment('Null = every feature, no limits; set = that plan\'s current version entitlements');
        });

        Schema::table('billing_settings', function (Blueprint $table) {
            $table->boolean('free_launch_enabled')->nullable();
            $table->json('free_launch_entitlements')->nullable()->comment('{features: [], limits: {}}; empty = everything');
            $table->boolean('plans_visible')->nullable();
            $table->boolean('purchases_enabled')->nullable();
            $table->timestamp('paid_mode_starts_at')->nullable();
            $table->json('paid_mode_notice_days')->nullable();
            $table->timestamp('free_launch_ended_at')->nullable();
            $table->string('proration_policy', 20)->nullable()->comment('App\Enums\ProrationPolicy');
        });

        $this->backfill();
    }

    private function backfill(): void
    {
        $now = now();
        DB::table('subscription_plans')->where('is_active', true)->update(['status' => 'active']);
        DB::table('subscription_plans')->where('is_active', false)->update(['status' => 'inactive']);

        foreach (DB::table('subscription_plans')->orderBy('id')->get() as $plan) {
            $features = json_decode((string) $plan->features, true) ?: [];
            foreach (self::CARRIED_FEATURES as $key => $from) {
                if (! in_array($key, $features, true) && ($from === null || in_array($from, $features, true))) {
                    $features[] = $key;
                }
            }
            DB::table('subscription_plans')->where('id', $plan->id)->update(['features' => json_encode(array_values($features))]);

            if (DB::table('subscription_plan_versions')->where('subscription_plan_id', $plan->id)->exists()) {
                continue;
            }
            $versionId = DB::table('subscription_plan_versions')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'subscription_plan_id' => $plan->id,
                'version' => 1,
                'billing_cycle' => $plan->billing_cycle,
                'duration_unit' => 'months',
                'duration_months' => $plan->duration_months,
                'duration_days' => null,
                'price_minor' => $plan->price_minor,
                'currency' => $plan->currency,
                'discount_percent' => $plan->discount_percent,
                'discount_minor' => 0,
                'features' => json_encode(array_values($features)),
                'limits' => $plan->limits,
                'grace_days' => null,
                'created_by' => $plan->updated_by,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('subscriptions')->where('subscription_plan_id', $plan->id)->whereNull('plan_version_id')
                ->update(['plan_version_id' => $versionId]);
        }
    }

    public function down(): void
    {
        Schema::table('billing_settings', function (Blueprint $table) {
            $table->dropColumn([
                'free_launch_enabled', 'free_launch_entitlements', 'plans_visible', 'purchases_enabled', 'paid_mode_starts_at',
                'paid_mode_notice_days', 'free_launch_ended_at', 'proration_policy',
            ]);
        });
        Schema::table('complimentary_accesses', fn (Blueprint $table) => $table->dropConstrainedForeignId('subscription_plan_id'));
        Schema::dropIfExists('trial_claims');
        Schema::dropIfExists('plan_invitations');
        Schema::dropIfExists('subscription_events');
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('scheduled_plan_version_id');
            $table->dropConstrainedForeignId('plan_version_id');
            $table->dropColumn([
                'scheduled_change_at', 'cancel_at_period_end', 'cancel_requested_at', 'cancelled_at', 'suspended_at', 'suspended_from',
                'status_changed_at',
            ]);
        });
        Schema::dropIfExists('subscription_plan_versions');
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->dropIndex(['status', 'visibility']);
            $table->dropColumn([
                'status', 'visibility', 'is_recommended', 'duration_unit', 'duration_days', 'discount_minor', 'promo_label',
                'available_from', 'available_until', 'trial_eligible', 'trial_days', 'grace_days', 'renewal_mode', 'archived_at',
            ]);
        });
    }
};
