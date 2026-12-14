<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 17, group C (docs/PHASE_17_PLAN.md D13, docs/REFERRAL_AND_REWARDS.md): platform growth referrals. Additive only.
 * Not to be confused with the Phase 13 advocate-to-advocate case referrals (`case_referrals`).
 *
 *  - referral_settings: the program (one row; enabled is off until a Super Admin turns it on).
 *  - referral_campaigns: optional campaign windows with their own reward limit.
 *  - referral_codes: one code per advocate / client account, made on demand.
 *  - platform_referrals: one attribution per referee (unique), its status and the rejection reason code. Phone and email are
 *    kept only as HMAC hashes (AuthEvents::identifierHash) for the abuse checks.
 *  - referral_rewards: non-cash rewards; unique per referral + beneficiary + type, so a reward can never be granted twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referral_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->string('referrer_reward_type', 30)->nullable()->comment('App\Enums\ReferralRewardType; null = none');
            $table->unsignedInteger('referrer_reward_value')->default(0)->comment('days, AI requests, or percent / minor units for a coupon');
            $table->string('referee_reward_type', 30)->nullable()->comment('App\Enums\ReferralRewardType; null = none');
            $table->unsignedInteger('referee_reward_value')->default(0);
            $table->string('reward_feature_key', 60)->nullable()->comment('feature_access rewards: the feature switched on');
            $table->string('coupon_discount_type', 10)->default('percent')->comment('percent | fixed (fixed = minor units)');
            $table->string('qualification_rule', 30)->default('verified_phone_and_cases')->comment('App\Enums\ReferralQualificationRule');
            $table->unsignedSmallInteger('qualification_min_cases')->default(1);
            $table->json('eligible_referee_roles')->nullable()->comment('advocate | client; null = advocate');
            $table->unsignedSmallInteger('reward_expiry_days')->default(30);
            $table->unsignedInteger('max_rewards_per_referrer')->nullable()->comment('Rewarded referrals per referrer; null = no limit');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('referral_campaigns', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('name', 120);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('max_rewarded_referrals')->nullable()->comment('Rewarded referrals in this campaign; null = no limit');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'starts_at']);
        });

        Schema::create('referral_codes', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('code', 16)->unique();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('platform_referrals', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('referee_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignId('referral_code_id')->nullable()->constrained('referral_codes')->nullOnDelete();
            $table->foreignId('referral_campaign_id')->nullable()->constrained('referral_campaigns')->nullOnDelete();
            $table->string('code', 16)->comment('The code used at registration');
            $table->string('status', 20)->comment('App\Enums\PlatformReferralStatus');
            $table->string('rejection_reason', 40)->nullable()->comment('Reason code (App\Services\Referrals\ReferralRules)');
            $table->string('referee_phone_hash', 64)->nullable();
            $table->string('referee_email_hash', 64)->nullable();
            $table->timestamp('registered_at');
            $table->timestamp('qualified_at')->nullable();
            $table->timestamp('rewarded_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'registered_at']);
            $table->index(['referrer_id', 'status']);
            $table->index(['referral_campaign_id', 'status']);
            $table->index('referee_phone_hash');
            $table->index('registered_at');
        });

        Schema::create('referral_rewards', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('platform_referral_id')->constrained('platform_referrals')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete()->comment('Beneficiary');
            $table->string('beneficiary', 10)->comment('referrer | referee');
            $table->string('type', 30)->comment('App\Enums\ReferralRewardType');
            $table->unsignedInteger('value');
            $table->string('feature_key', 60)->nullable();
            $table->string('discount_type', 10)->nullable()->comment('discount_coupon: percent | fixed (minor units)');
            $table->string('status', 20)->comment('App\Enums\ReferralRewardStatus');
            $table->string('pending_reason', 40)->nullable()->comment('Why a pending reward could not be applied yet (code)');
            $table->json('applied')->nullable()->comment('What was applied: ends_at before / after, adjustment / override / coupon uuid');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('granted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revoke_reason', 1000)->nullable();
            $table->timestamps();

            $table->unique(['platform_referral_id', 'user_id', 'type']);
            $table->index(['user_id', 'status']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_rewards');
        Schema::dropIfExists('platform_referrals');
        Schema::dropIfExists('referral_codes');
        Schema::dropIfExists('referral_campaigns');
        Schema::dropIfExists('referral_settings');
    }
};
