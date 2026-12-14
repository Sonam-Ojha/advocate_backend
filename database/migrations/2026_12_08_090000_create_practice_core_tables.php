<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 05: client and case management.
     *
     * Every practice table carries organization_id (the tenant) and the
     * responsible advocate (advocate_id). Archiving uses archived_at (the
     * record stays and can be restored); nothing here is hard-deleted by the
     * apps except a note's author removing their own note.
     *
     * Portable column types only (strings, text, dates, timestamps, JSON,
     * foreign keys), so the same migration runs on SQLite and MySQL 8.
     */
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('advocate_id')->constrained('users')->restrictOnDelete()->comment('Responsible advocate');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete()->comment('Client portal account, once the invitation is accepted');
            $table->string('type', 20)->default('individual')->comment('App\Enums\ClientType');
            $table->string('name', 150);
            $table->string('phone', 20)->nullable();
            $table->string('alternate_phone', 20)->nullable();
            $table->string('email', 191)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->string('pincode', 10)->nullable();
            $table->string('preferred_locale', 10)->default('en');
            $table->text('internal_notes')->nullable()->comment('Advocate only, never shown to the client');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'archived_at']);
            $table->index(['organization_id', 'name']);
            $table->index(['advocate_id', 'archived_at']);
            $table->index('phone');
            $table->index('email');
        });

        Schema::create('client_invitations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invited_by')->constrained('users')->restrictOnDelete();
            $table->string('token_hash', 64)->unique()->comment('SHA-256 of the link token; the token itself is never stored');
            $table->string('phone', 20)->nullable();
            $table->string('email', 191)->nullable();
            $table->string('email_status', 20)->default('not_sent')->comment('sent | not_sent | failed');
            $table->string('sms_status', 20)->default('not_sent')->comment('pending_provider | not_sent');
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['client_id', 'created_at']);
            $table->index(['invited_by', 'accepted_at']);
        });

        Schema::create('cases', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('advocate_id')->constrained('users')->restrictOnDelete()->comment('Responsible advocate');
            $table->string('title', 200);
            $table->string('case_number', 100)->nullable();
            $table->string('cnr_number', 16)->nullable()->comment('eCourts CNR: 4 letters + 12 digits');
            $table->unsignedSmallInteger('filing_year')->nullable();
            $table->string('category', 30)->default('civil')->comment('App\Enums\CaseCategory');
            $table->string('case_type', 100)->nullable()->comment('e.g. O.S., W.P.(C), Crl.A.');
            $table->string('court_name', 200)->nullable();
            $table->string('court_location', 150)->nullable();
            $table->string('judge_name', 150)->nullable();
            $table->string('petitioner', 500)->nullable();
            $table->string('respondent', 500)->nullable();
            $table->string('opposing_advocate', 200)->nullable();
            $table->string('client_side', 20)->nullable()->comment('App\Enums\ClientSide');
            $table->string('status', 20)->default('active')->comment('App\Enums\CaseStatus');
            $table->string('priority', 20)->default('normal')->comment('App\Enums\CasePriority');
            $table->date('filed_on')->nullable();
            $table->date('next_hearing_date')->nullable();
            $table->text('description')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'cnr_number']);
            $table->index(['organization_id', 'archived_at', 'status']);
            $table->index(['advocate_id', 'archived_at', 'status']);
            $table->index(['organization_id', 'next_hearing_date']);
            $table->index(['organization_id', 'case_number']);
        });

        Schema::create('case_client', function (Blueprint $table) {
            $table->id();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['case_id', 'client_id']);
            $table->index('client_id');
        });

        Schema::create('case_acts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->string('act', 200)->comment('e.g. Bharatiya Nyaya Sanhita, 2023');
            $table->string('sections', 200)->nullable()->comment('e.g. 318, 316(2)');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['case_id', 'position']);
        });

        Schema::create('case_notes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->string('visibility', 20)->default('private')->comment('App\Enums\NoteVisibility');
            $table->text('body');
            $table->timestamps();

            $table->index(['case_id', 'visibility', 'created_at']);
        });

        Schema::create('case_activities', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 40)->comment('App\Enums\CaseActivityType');
            $table->boolean('client_visible')->default(false);
            $table->string('title', 200)->nullable()->comment('Timeline events only (typed by the advocate)');
            $table->text('description')->nullable()->comment('Timeline events only');
            $table->json('properties')->nullable()->comment('Structured details, e.g. {"from":"pending","to":"active"}; rendered by the apps in the UI language');
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['case_id', 'occurred_at']);
            $table->index(['case_id', 'client_visible', 'occurred_at']);
        });

        Schema::create('advocate_statistics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advocate_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('cases_total')->default(0)->comment('Not archived');
            $table->unsignedInteger('cases_active')->default(0);
            $table->unsignedInteger('cases_pending')->default(0);
            $table->unsignedInteger('cases_closed')->default(0);
            $table->unsignedInteger('cases_archived')->default(0);
            $table->unsignedInteger('clients_total')->default(0)->comment('Not archived');
            $table->unsignedInteger('clients_archived')->default(0);
            $table->unsignedInteger('clients_with_portal')->default(0);
            $table->unsignedInteger('invitations_sent')->default(0);
            $table->unsignedInteger('invitations_accepted')->default(0);
            $table->timestamp('refreshed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advocate_statistics');
        Schema::dropIfExists('case_activities');
        Schema::dropIfExists('case_notes');
        Schema::dropIfExists('case_acts');
        Schema::dropIfExists('case_client');
        Schema::dropIfExists('cases');
        Schema::dropIfExists('client_invitations');
        Schema::dropIfExists('clients');
    }
};
