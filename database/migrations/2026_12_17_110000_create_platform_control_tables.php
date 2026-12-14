<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 16, group B (docs/FEATURE_CONTROL.md, docs/AI_MANAGEMENT.md): database-backed feature control with overrides and
 * history (D5), AI usage adjustments, AI usage reservations (the concurrency-safe limit check) and the AI limits for
 * complimentary access. New tables only; existing data untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feature_settings', function (Blueprint $table) {
            $table->id();
            $table->string('feature_key', 60)->unique()->comment('A key of config legalworkspace.features');
            $table->boolean('enabled')->nullable()->comment('null = the .env default');
            $table->boolean('requires_verification')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('feature_overrides', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('feature_key', 60);
            $table->string('scope', 10)->comment('App\Enums\FeatureOverrideScope: user | role | plan');
            // One override per feature and target: "user:<id>", "role:<name>" or "plan:<id>" (unique works on SQLite and MySQL).
            $table->string('target_key', 80);
            $table->foreignId('target_user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('target_role', 20)->nullable()->comment('advocate | client');
            $table->foreignId('target_plan_id')->nullable()->constrained('subscription_plans')->cascadeOnDelete();
            $table->boolean('enabled');
            $table->string('reason', 1000);
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['feature_key', 'target_key']);
            $table->index(['feature_key', 'scope']);
        });

        Schema::create('feature_setting_changes', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('feature_key', 60);
            $table->string('change', 30)->comment('App\Enums\FeatureChangeType');
            $table->string('scope', 10)->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('reason', 1000);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['feature_key', 'created_at']);
            $table->index('created_at');
        });

        Schema::create('ai_usage_adjustments', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('period', 10)->comment('App\Enums\AiAdjustmentPeriod: day | month');
            $table->string('period_key', 10)->comment('Y-m-d (day) or Y-m (month) in the AI usage timezone');
            $table->unsignedInteger('extra_requests')->default(0);
            $table->unsignedBigInteger('extra_tokens')->default(0);
            $table->string('reason', 1000);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 1000)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'period', 'period_key']);
        });

        // A slot held by a chat turn between the limit check and the recorded provider call (short-lived rows).
        Schema::create('ai_usage_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'expires_at']);
        });

        Schema::create('ai_limit_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('profile', 30)->unique()->comment('complimentary');
            $table->boolean('enabled')->default(false)->comment('false = the platform defaults apply');
            $table->unsignedInteger('daily_request_limit')->nullable()->comment('null = no limit');
            $table->unsignedInteger('monthly_request_limit')->nullable();
            $table->unsignedBigInteger('daily_token_limit')->nullable();
            $table->unsignedBigInteger('monthly_token_limit')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_limit_profiles');
        Schema::dropIfExists('ai_usage_reservations');
        Schema::dropIfExists('ai_usage_adjustments');
        Schema::dropIfExists('feature_setting_changes');
        Schema::dropIfExists('feature_overrides');
        Schema::dropIfExists('feature_settings');
    }
};
