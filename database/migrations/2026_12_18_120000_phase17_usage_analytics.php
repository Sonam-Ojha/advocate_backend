<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 17, group D1 (docs/PHASE_17_PLAN.md D14, D16, D17; docs/BUSINESS_ANALYTICS.md, docs/AI_COST_MANAGEMENT.md). Additive only.
 *
 *  - user_activity_days: one row per user per platform-timezone day per platform (web | android | ios | api).
 *  - feature_usage_users: the per-day dedupe of "this user used this feature today" (+ that user's event count). Used for
 *    distinct users and adoption. Never a record id, search text, message text, document content, prompt or case detail.
 *  - feature_usage_daily: counters only (events, users) per day, feature, role and plan code, derived from the table above.
 *  - ai_model_prices / ai_infrastructure_costs / ai_cost_settings: admin-entered rates for the AI cost estimate.
 *  - business_expenses: platform-level expenses; corrections are a void (with reason) plus a replacement row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_activity_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('date')->comment('Calendar day in the platform timezone');
            $table->string('platform', 10)->comment('web | android | ios | api');
            $table->timestamp('created_at')->nullable();

            $table->unique(['user_id', 'date', 'platform']);
            $table->index(['date', 'user_id']);
        });

        Schema::create('feature_usage_users', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('feature', 40);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20)->default('')->comment('Role at first use that day; empty = none');
            $table->string('plan_code', 60)->default('')->comment('Paid plan at first use that day; empty = none');
            $table->unsignedInteger('events')->default(0);
            $table->timestamps();

            $table->unique(['date', 'feature', 'user_id']);
            $table->index(['feature', 'date']);
            $table->index(['user_id', 'date']);
        });

        Schema::create('feature_usage_daily', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('feature', 40);
            $table->string('role', 20)->default('');
            $table->string('plan_code', 60)->default('')->comment('Empty = no paid plan');
            $table->unsignedInteger('events')->default(0);
            $table->unsignedInteger('users')->default(0);
            $table->timestamps();

            $table->unique(['date', 'feature', 'role', 'plan_code']);
            $table->index(['feature', 'date']);
        });

        Schema::create('ai_model_prices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('provider', 20);
            $table->string('model', 120)->nullable()->comment('Null = every model of the provider without its own price');
            $table->unsignedBigInteger('input_minor_per_million')->comment('Minor units per million input tokens');
            $table->unsignedBigInteger('output_minor_per_million')->comment('Minor units per million output tokens');
            $table->char('currency', 3);
            $table->date('effective_from');
            $table->date('effective_until')->nullable()->comment('Last day the price applies; null = open');
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['provider', 'model', 'effective_from']);
        });

        Schema::create('ai_infrastructure_costs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('provider', 20);
            $table->string('label', 120);
            $table->unsignedBigInteger('monthly_amount_minor');
            $table->char('currency', 3);
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['provider', 'effective_from']);
        });

        Schema::create('ai_cost_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->json('value')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('business_expenses', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('category', 30)->comment('App\Enums\ExpenseCategory');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->date('spent_on');
            $table->string('vendor', 160)->nullable();
            $table->string('reference', 120)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 500)->nullable();
            $table->foreignId('replaces_id')->nullable()->constrained('business_expenses')->nullOnDelete();
            $table->timestamps();

            $table->index(['spent_on', 'category']);
            $table->index(['voided_at', 'spent_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_expenses');
        Schema::dropIfExists('ai_cost_settings');
        Schema::dropIfExists('ai_infrastructure_costs');
        Schema::dropIfExists('ai_model_prices');
        Schema::dropIfExists('feature_usage_daily');
        Schema::dropIfExists('feature_usage_users');
        Schema::dropIfExists('user_activity_days');
    }
};
