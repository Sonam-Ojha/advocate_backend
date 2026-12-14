<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 17 group B — payments, coupons, refunds, disputes, reconciliation, invoices and reminders
 * (docs/PAYMENT_ARCHITECTURE.md, docs/BILLING_AND_INVOICES.md, docs/PHASE_17_PLAN.md D8–D12).
 *
 * Additive only (MySQL 8 and SQLite). Existing payments keep their meaning: new money columns default to 0, the
 * reconciliation status to `unchecked`. Nothing is deleted or rewritten. Financial rows are never deleted: coupons are
 * deactivated, refunds and disputes only change status, corrections are credit notes (refund rows), never invoice edits.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('code', 40)->unique()->comment('Upper case; what the advocate types');
            $table->string('name', 120)->comment('Internal label for admins');
            $table->string('type', 10)->comment('App\Enums\CouponType: percent | fixed');
            $table->unsignedBigInteger('value')->comment('Percent (1-100) or fixed minor units');
            $table->char('currency', 3)->nullable()->comment('Fixed coupons only');
            $table->json('plan_ids')->nullable()->comment('subscription_plans.id list; null = every plan');
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete()->comment('User-specific coupon');
            $table->string('purchase_type', 20)->default('any')->comment('App\Enums\CouponPurchaseType');
            $table->unsignedBigInteger('min_amount_minor')->nullable();
            $table->unsignedBigInteger('max_discount_minor')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('max_redemptions')->nullable()->comment('Global limit (reserved + confirmed)');
            $table->unsignedInteger('max_per_user')->nullable()->default(1);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'ends_at']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->string('request_id', 64)->nullable()->comment('Client idempotency key, unique per user');
            $table->foreignId('plan_version_id')->nullable()->constrained('subscription_plan_versions')->restrictOnDelete()
                ->comment('The plan version bought (Phase 17 D1)');
            $table->string('platform', 10)->nullable()->comment('web | api (android / ios: no purchase, D9)');
            $table->foreignId('coupon_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('coupon_code', 40)->nullable();
            $table->unsignedBigInteger('coupon_discount_minor')->default(0)->comment('Part of discount_minor');
            $table->unsignedBigInteger('credit_minor')->default(0)->comment('Upgrade proration credit, part of discount_minor');
            $table->unsignedBigInteger('refunded_minor')->default(0)->comment('Sum of succeeded refunds');
            $table->json('checkout_data')->nullable()->comment('Public checkout values only (never a secret)');
            $table->timestamp('cancelled_at')->nullable();
            $table->string('reconciliation_status', 20)->default('unchecked')->comment('App\Enums\ReconciliationStatus');
            $table->timestamp('reconciled_at')->nullable();
            $table->string('reconciliation_code', 60)->nullable();

            $table->unique(['user_id', 'request_id']);
            $table->index(['gateway', 'status']);
            $table->index(['reconciliation_status', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('coupon_redemptions', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('coupon_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->unique()->constrained()->restrictOnDelete()->comment('One coupon per payment');
            $table->string('status', 20)->comment('App\Enums\CouponRedemptionStatus');
            $table->unsignedBigInteger('discount_minor');
            $table->char('currency', 3);
            $table->timestamp('reserved_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->string('release_reason', 40)->nullable();
            $table->timestamps();

            $table->index(['coupon_id', 'status']);
            $table->index(['user_id', 'coupon_id', 'status']);
        });

        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete()->comment('The advocate who paid');
            $table->string('gateway', 30);
            $table->string('gateway_refund_id', 120)->nullable();
            $table->string('type', 10)->comment('full | partial');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 20)->comment('App\Enums\RefundStatus');
            $table->string('reason', 500);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('failure_code', 80)->nullable();
            $table->string('credit_note_number', 40)->nullable()->unique();
            $table->timestamp('requested_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('succeeded_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'gateway_refund_id']);
            $table->index(['status', 'succeeded_at']);
            $table->index(['payment_id', 'status']);
        });

        Schema::create('payment_disputes', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('gateway', 30);
            $table->string('gateway_dispute_id', 120)->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('reason_code', 80)->nullable();
            $table->string('status', 20)->comment('App\Enums\DisputeStatus');
            $table->string('source', 10)->comment('webhook | admin');
            $table->string('notes', 1000)->nullable()->comment('Internal admin note');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('opened_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'gateway_dispute_id']);
            $table->index(['status', 'opened_at']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->string('transaction_reference', 120)->nullable()->comment('Gateway payment id (or coupon / credit)');
            $table->json('seller_snapshot')->nullable()->comment('Seller and tax details at issue time');
            $table->string('tax_label', 40)->nullable();
            $table->decimal('tax_percent', 5, 2)->nullable();
            $table->boolean('is_tax_invoice')->default(false)->comment('true only when tax_invoice_ready was on at issue time');
            $table->string('coupon_code', 40)->nullable();
        });

        Schema::table('billing_settings', function (Blueprint $table) {
            $table->string('seller_name', 160)->nullable();
            $table->string('seller_address', 500)->nullable();
            $table->string('seller_state', 80)->nullable();
            $table->string('seller_gstin', 20)->nullable();
            $table->string('tax_label', 40)->nullable();
            $table->decimal('tax_percent', 5, 2)->nullable();
            $table->string('invoice_prefix', 20)->nullable();
            $table->boolean('tax_invoice_ready')->nullable();
            $table->json('after_expiry_days')->nullable();
            $table->json('reminder_channels')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('billing_settings', function (Blueprint $table) {
            $table->dropColumn([
                'seller_name', 'seller_address', 'seller_state', 'seller_gstin', 'tax_label', 'tax_percent', 'invoice_prefix',
                'tax_invoice_ready', 'after_expiry_days', 'reminder_channels',
            ]);
        });
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['transaction_reference', 'seller_snapshot', 'tax_label', 'tax_percent', 'is_tax_invoice', 'coupon_code']);
        });
        Schema::dropIfExists('payment_disputes');
        Schema::dropIfExists('payment_refunds');
        Schema::dropIfExists('coupon_redemptions');
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'request_id']);
            $table->dropIndex(['gateway', 'status']);
            $table->dropIndex(['reconciliation_status', 'created_at']);
            $table->dropIndex(['status', 'created_at']);
            $table->dropConstrainedForeignId('coupon_id');
            $table->dropConstrainedForeignId('plan_version_id');
            $table->dropColumn([
                'request_id', 'platform', 'coupon_code', 'coupon_discount_minor', 'credit_minor', 'refunded_minor', 'checkout_data',
                'cancelled_at', 'reconciliation_status', 'reconciled_at', 'reconciliation_code',
            ]);
        });
        Schema::dropIfExists('coupons');
    }
};
