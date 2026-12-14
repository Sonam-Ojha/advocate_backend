<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 13: advocate networking, case referrals, client fees, income and
 * expenses (contract in docs/NETWORK_AND_FINANCE.md).
 *
 * Two kinds of data, kept apart on purpose:
 *  - account-level data without a tenant: an advocate's professional profile,
 *    connections and referrals belong to the advocate (user), like
 *    subscriptions do. A referral carries only what its sender typed into it
 *    and copies of the files the sender chose: nothing of a practice is
 *    reachable through it.
 *  - practice data (organization_id): fee records, payments, income and
 *    expense entries. Reached only through PracticeAccess + the finance
 *    permissions, like cases and clients.
 *
 * No existing table is changed. The subscription tables `invoices` and
 * `payments` (Phase 11) are a different thing: what an advocate pays the
 * platform. What a client pays an advocate lives in `client_fees` and
 * `client_payments`.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── Networking ───────────────────────────────────────────────────

        // The professional profile other advocates may see. Verification is NOT here:
        // the badge comes from advocate_profiles.verification_status (Phase 03).
        Schema::create('advocate_network_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('is_listed')->default(false)->comment('Shown in advocate search; off until the advocate switches it on');
            $table->string('headline', 160)->nullable();
            $table->text('about')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->string('city_key', 100)->nullable()->comment('Lower-case city, for filtering');
            $table->string('state_key', 100)->nullable();
            $table->unsignedSmallInteger('practicing_since')->nullable()->comment('Year');
            $table->string('availability', 20)->default('available')->comment('App\Enums\AdvocateAvailability');
            $table->string('availability_note', 160)->nullable();
            $table->string('phone_visibility', 20)->default('connections')->comment('App\Enums\ContactVisibility');
            $table->string('email_visibility', 20)->default('connections')->comment('App\Enums\ContactVisibility');
            $table->string('contact_phone', 20)->nullable()->comment('Professional number, if different from the sign-in number');
            $table->string('contact_email', 190)->nullable();
            $table->string('office_address', 300)->nullable();
            $table->string('photo_disk', 40)->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->string('photo_mime', 60)->nullable();
            $table->timestamp('photo_updated_at')->nullable();
            $table->timestamps();

            $table->index(['is_listed', 'state_key', 'city_key']);
        });

        // Practice areas, courts, qualifications and languages of a profile (one row each, so search stays portable SQL).
        Schema::create('advocate_profile_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained('advocate_network_profiles')->cascadeOnDelete();
            $table->string('kind', 20)->comment('App\Enums\ProfileItemKind');
            $table->string('value', 200);
            $table->string('lookup_key', 200)->comment('Lower-case value, for filtering');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['profile_id', 'kind', 'lookup_key']);
            $table->index(['kind', 'lookup_key']);
        });

        // One row per pair of advocates (pair_key = "<lower id>:<higher id>"), so a pair can never hold two requests.
        Schema::create('advocate_connections', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('pair_key', 50)->unique();
            $table->foreignId('requester_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('addressee_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 20)->comment('App\Enums\ConnectionStatus');
            $table->string('message', 300)->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['addressee_id', 'status']);
            $table->index(['requester_id', 'status']);
        });

        // ── Referrals ────────────────────────────────────────────────────

        // A referral holds only what its sender wrote. The link to the sender's own case
        // (case_id) is for the sender's records and is never shown to the recipient.
        Schema::create('case_referrals', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('reference', 30)->unique()->comment('Human reference, e.g. REF-2026-000012');
            $table->foreignId('from_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('to_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete()->comment('Practice of the linked case');
            $table->foreignId('case_id')->nullable()->constrained('cases')->nullOnDelete();
            $table->string('title', 200);
            $table->string('case_reference', 120)->nullable()->comment('Case number as the sender wants to share it');
            $table->string('court', 200)->nullable();
            $table->string('case_type', 30)->comment('App\Enums\CaseCategory');
            $table->text('description');
            $table->boolean('consent_confirmed')->default(false)->comment('The sender confirmed the client agreed to share this');
            $table->timestamp('consent_confirmed_at')->nullable();
            $table->string('consent_note', 300)->nullable();
            $table->string('status', 20)->comment('App\Enums\ReferralStatus');
            $table->string('response_note', 500)->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('dedupe_key', 64)->nullable()->unique()->comment('Set while the referral is open: stops a second copy');
            $table->timestamps();

            $table->index(['to_user_id', 'status']);
            $table->index(['from_user_id', 'status']);
        });

        // Files of a referral: always a copy in the referral's own storage, so the recipient never reaches the case's documents.
        Schema::create('case_referral_files', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('referral_id')->constrained('case_referrals')->cascadeOnDelete();
            $table->foreignId('source_document_id')->nullable()->constrained('documents')->nullOnDelete()->comment('Case document it was copied from');
            $table->string('title', 200);
            $table->string('disk', 40);
            $table->string('path', 255);
            $table->string('extension', 12);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->string('checksum', 64);
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->index(['referral_id', 'removed_at']);
        });

        // Append-only audit trail of a referral: who did what and when (no file content, no description text).
        Schema::create('case_referral_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referral_id')->constrained('case_referrals')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 40)->comment('App\Enums\ReferralEventType');
            $table->json('properties')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['referral_id', 'id']);
        });

        // ── Client fees ──────────────────────────────────────────────────

        // Numbering and invoice details of a practice (one row per practice, made on first use).
        Schema::create('finance_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('invoice_prefix', 20)->default('INV');
            $table->unsignedInteger('invoice_next_number')->default(1);
            $table->string('receipt_prefix', 20)->default('RCT');
            $table->unsignedInteger('receipt_next_number')->default(1);
            $table->unsignedTinyInteger('number_padding')->default(4);
            $table->boolean('number_with_year')->default(true);
            $table->unsignedSmallInteger('default_due_days')->default(15);
            $table->json('reminder_days')->nullable()->comment('Days before the due date on which the client is reminded');
            $table->unsignedSmallInteger('overdue_reminder_every')->default(7)->comment('Days between reminders after the due date; 0 = none');
            $table->boolean('reminders_enabled')->default(true);
            $table->string('business_name', 200)->nullable();
            $table->string('business_address', 400)->nullable();
            $table->string('tax_id', 40)->nullable();
            $table->string('tax_label', 30)->nullable();
            $table->string('invoice_terms', 600)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // A fee record of a client (optionally of one case): the invoice. Amounts are integer minor units (paise).
        Schema::create('client_fees', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('case_id')->nullable()->constrained('cases')->nullOnDelete();
            $table->foreignId('advocate_id')->nullable()->constrained('users')->nullOnDelete()->comment('Who raised it');
            $table->string('number', 60)->nullable()->comment('Invoice number, given when issued; unique in the practice');
            $table->string('title', 200);
            $table->string('fee_type', 20)->comment('App\Enums\FeeType');
            $table->string('status', 20)->comment('App\Enums\FeeStatus: draft | issued | cancelled');
            $table->char('currency', 3)->default('INR');
            $table->unsignedBigInteger('subtotal_minor')->default(0);
            $table->unsignedBigInteger('discount_minor')->default(0);
            $table->unsignedInteger('tax_basis_points')->default(0)->comment('Tax percent x 100');
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->unsignedBigInteger('paid_minor')->default(0)->comment('Sum of the allocations of payments that are not voided (kept by ClientPayments)');
            $table->date('issue_date')->nullable();
            $table->date('due_date')->nullable();
            $table->string('notes', 1000)->nullable()->comment('Printed on the invoice');
            $table->string('private_notes', 1000)->nullable()->comment('Never shown to the client');
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->timestamp('last_reminded_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'number']);
            $table->index(['organization_id', 'status', 'due_date']);
            $table->index(['organization_id', 'client_id']);
            $table->index(['organization_id', 'case_id']);
        });

        Schema::create('client_fee_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fee_id')->constrained('client_fees')->cascadeOnDelete();
            $table->string('description', 300);
            $table->unsignedInteger('quantity_hundredths')->default(100)->comment('Quantity x 100 (1.5 hours = 150)');
            $table->unsignedBigInteger('rate_minor');
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        // Money received from a client. A payment that is not (fully) allocated to a fee is the client's advance.
        Schema::create('client_payments', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('case_id')->nullable()->constrained('cases')->nullOnDelete();
            $table->string('receipt_number', 60)->comment('Unique in the practice');
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('allocated_minor')->default(0);
            $table->char('currency', 3)->default('INR');
            $table->string('method', 20)->comment('App\Enums\PaymentMethod');
            $table->string('reference', 120)->nullable()->comment('UTR, cheque number, …');
            $table->date('paid_on');
            $table->boolean('is_advance')->default(false)->comment('Recorded without a fee');
            $table->string('notes', 500)->nullable();
            $table->uuid('request_id')->comment('Sent by the client app: the same request never records two payments');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 300)->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'receipt_number']);
            $table->unique(['organization_id', 'request_id']);
            $table->index(['organization_id', 'paid_on']);
            $table->index(['organization_id', 'client_id']);
        });

        Schema::create('client_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('client_payments')->cascadeOnDelete();
            $table->foreignId('fee_id')->constrained('client_fees')->cascadeOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->timestamps();

            $table->index(['fee_id']);
            $table->index(['payment_id']);
        });

        // ── Income and expenses ──────────────────────────────────────────

        // A practice's own expense or income categories, next to the built-in ones (App\Enums\FinanceCategory).
        Schema::create('finance_categories', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('direction', 10)->comment('App\Enums\FinanceDirection');
            $table->string('name', 80);
            $table->string('lookup_key', 80);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'direction', 'lookup_key']);
        });

        // Expenses and "other income". Client fee income is NOT copied here: it is read from client_payments.
        Schema::create('finance_entries', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('direction', 10)->comment('App\Enums\FinanceDirection: income | expense');
            $table->string('category', 30)->comment('App\Enums\FinanceCategory');
            $table->foreignId('custom_category_id')->nullable()->constrained('finance_categories')->nullOnDelete();
            $table->date('entry_date');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3)->default('INR');
            $table->string('description', 300);
            $table->string('party', 160)->nullable()->comment('Paid to / received from');
            $table->string('method', 20)->nullable()->comment('App\Enums\PaymentMethod');
            $table->string('reference', 120)->nullable();
            $table->foreignId('case_id')->nullable()->constrained('cases')->nullOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['organization_id', 'direction', 'entry_date']);
            $table->index(['organization_id', 'case_id']);
        });

        // Bills and receipts of an entry (private disk, streamed through the API).
        Schema::create('finance_entry_files', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('entry_id')->constrained('finance_entries')->cascadeOnDelete();
            $table->string('original_name', 200);
            $table->string('disk', 40);
            $table->string('path', 255);
            $table->string('extension', 12);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Append-only audit of money operations: {type, properties}, never translated text.
        Schema::create('finance_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 40)->comment('App\Enums\FinanceAuditType');
            $table->string('subject_type', 20)->nullable()->comment('fee | payment | entry | settings');
            $table->uuid('subject_uuid')->nullable();
            $table->json('properties')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['organization_id', 'id']);
            $table->index(['subject_type', 'subject_uuid']);
        });
    }

    public function down(): void
    {
        foreach ([
            'finance_audit_logs', 'finance_entry_files', 'finance_entries', 'finance_categories',
            'client_payment_allocations', 'client_payments', 'client_fee_items', 'client_fees', 'finance_settings',
            'case_referral_events', 'case_referral_files', 'case_referrals',
            'advocate_connections', 'advocate_profile_items', 'advocate_network_profiles',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
