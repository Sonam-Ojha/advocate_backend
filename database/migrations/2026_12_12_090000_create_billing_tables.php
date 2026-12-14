<?php

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 11: subscriptions, complimentary access, payments and invoices
 * (contract in docs/SUBSCRIPTIONS.md). Money is stored in minor units
 * (paise). Nothing here is practice data: an expired subscription only
 * changes what the advocate may do, never what is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('code', 60)->unique()->comment('Stable key chosen by the Super Admin');
            $table->string('name', 120);
            $table->string('name_hi', 120)->nullable();
            $table->text('description')->nullable();
            $table->text('description_hi')->nullable();
            $table->string('billing_cycle', 20)->comment('App\Enums\BillingCycle');
            $table->unsignedSmallInteger('duration_months');
            $table->unsignedBigInteger('price_minor')->comment('List price in minor units (paise)');
            $table->char('currency', 3);
            $table->unsignedTinyInteger('discount_percent')->default(0);
            $table->json('features')->comment('App\Enums\PlanFeature values');
            $table->json('limits')->nullable()->comment('App\Enums\PlanLimit value => number (missing = no limit)');
            $table->boolean('is_active')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });

        // One row per advocate: the current trial or paid period. History is in billing_audit_logs and payments.
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('subscription_plan_id')->nullable()->constrained()->restrictOnDelete()->comment('Null during a trial');
            $table->string('status', 20)->comment('App\Enums\SubscriptionStatus');
            $table->string('source', 20)->comment('App\Enums\SubscriptionSource');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('trial_started_at')->nullable()->comment('Set once: a trial is given one time');
            $table->timestamps();

            $table->index(['status', 'ends_at']);
        });

        Schema::create('complimentary_accesses', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type', 20)->comment('App\Enums\ComplimentaryType');
            $table->timestamp('starts_at');
            $table->timestamp('expires_at')->nullable()->comment('Null = lifetime');
            $table->string('reason', 500);
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revoke_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'revoked_at', 'expires_at']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('subscription_plan_id')->constrained()->restrictOnDelete();
            $table->string('gateway', 30);
            $table->string('gateway_order_id', 120)->nullable();
            $table->string('gateway_payment_id', 120)->nullable();
            $table->string('status', 20)->comment('App\Enums\PaymentStatus');
            $table->string('purpose', 20)->comment('new | renewal');
            $table->unsignedBigInteger('base_minor');
            $table->unsignedBigInteger('discount_minor')->default(0);
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->unsignedBigInteger('amount_minor')->comment('Charged: base - discount + tax');
            $table->char('currency', 3);
            $table->json('plan_snapshot')->comment('Plan name, cycle and months at the time of payment');
            $table->string('failure_code', 80)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'gateway_order_id']);
            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'paid_at']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('number', 40)->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->unique()->constrained()->restrictOnDelete();
            $table->string('billed_name', 160);
            $table->string('plan_name', 120);
            $table->string('billing_cycle', 20);
            $table->unsignedBigInteger('base_minor');
            $table->unsignedBigInteger('discount_minor')->default(0);
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->timestamp('period_start');
            $table->timestamp('period_end');
            $table->timestamp('issued_at');
            $table->timestamps();

            $table->index(['user_id', 'issued_at']);
        });

        // Idempotency for gateway webhooks: one row per (gateway, event). No payload is stored.
        Schema::create('payment_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 30);
            $table->string('event_id', 160);
            $table->string('event_type', 60);
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('outcome', 30);
            $table->char('payload_hash', 64);
            $table->timestamps();

            $table->unique(['gateway', 'event_id']);
        });

        Schema::create('billing_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete()->comment('The advocate the entry is about');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete()->comment('Who did it; null = system');
            $table->string('type', 60)->comment('App\Enums\BillingAuditType');
            $table->json('properties')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'created_at']);
            $table->index(['type', 'created_at']);
        });

        // One row; missing values fall back to config('legalworkspace.subscriptions').
        Schema::create('billing_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('enforcement_enabled')->nullable();
            $table->boolean('trial_enabled')->nullable();
            $table->unsignedSmallInteger('trial_days')->nullable();
            $table->unsignedSmallInteger('grace_days')->nullable();
            $table->json('reminder_days')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // New permission: admin.billing.manage (Super Admin).
        (new RolesAndPermissionsSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_settings');
        Schema::dropIfExists('billing_audit_logs');
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('complimentary_accesses');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('subscription_plans');
    }
};
