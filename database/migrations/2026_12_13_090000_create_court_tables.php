<?php

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12: court tracking (contract in docs/COURT_TRACKER.md).
 *
 * Two kinds of data, kept apart on purpose:
 *  - practice data (organization_id): what an advocate records or a court
 *    data provider returns about one of their cases (status, hearing history,
 *    orders, cause list entries);
 *  - shared data without a tenant: the court directory and the live court
 *    room board, which every advocate may read. It never holds client names
 *    or anything from a practice.
 * Every row says where it came from (`source`: official | sandbox | manual |
 * community), so official court data is never mixed up with what people typed.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Super Admin settings of one court data provider. The API key is encrypted and never returned.
        Schema::create('court_data_providers', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique()->comment('App\Enums\CourtProviderKey');
            $table->boolean('enabled')->default(false);
            $table->string('base_url', 255)->nullable();
            $table->text('api_key')->nullable()->comment('Encrypted');
            $table->unsignedSmallInteger('timeout_seconds')->nullable();
            $table->timestamp('last_tested_at')->nullable();
            $table->string('last_test_status', 20)->nullable();
            $table->string('last_test_error', 60)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // One row per call to a provider: counts and failure codes only (no CNR, no case).
        Schema::create('court_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider', 40);
            $table->string('purpose', 30)->comment('case_status | connection_test');
            $table->string('status', 20)->comment('succeeded | failed');
            $table->string('error_code', 60)->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['provider', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        // One row: the Super Admin's saved values; null = the default from config.
        Schema::create('court_settings', function (Blueprint $table) {
            $table->id();
            $table->string('reporting_mode', 20)->nullable()->comment('App\Enums\CourtReportingMode');
            $table->unsignedSmallInteger('approaching_items')->nullable();
            $table->unsignedSmallInteger('stale_minutes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // What the court says about a case (one row per case). The CNR itself stays on cases.cnr_number.
        Schema::create('court_case_trackings', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('case_id')->unique()->constrained('cases')->cascadeOnDelete();
            $table->string('court_status', 150)->nullable()->comment('As the court words it, e.g. Pending, Disposed');
            $table->string('stage', 200)->nullable();
            $table->string('filing_number', 100)->nullable();
            $table->string('registration_number', 100)->nullable();
            $table->string('court_and_judge', 250)->nullable();
            $table->date('first_hearing_date')->nullable();
            $table->date('next_hearing_date')->nullable();
            $table->date('decision_date')->nullable();
            $table->string('disposal_nature', 200)->nullable();
            $table->string('source', 20)->comment('App\Enums\CourtDataSource: official | sandbox | manual');
            $table->string('provider', 40)->nullable()->comment('Provider key when the data came from one');
            $table->timestamp('synced_at')->nullable()->comment('Last successful fetch from a provider');
            $table->timestamp('sync_attempted_at')->nullable();
            $table->string('last_sync_error', 60)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'next_hearing_date']);
        });

        // Hearing history and orders of a case, as recorded by the court or typed by the advocate.
        Schema::create('court_case_entries', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->string('kind', 20)->comment('App\Enums\CourtEntryKind: hearing | order');
            $table->date('entry_date');
            $table->string('title', 300)->nullable()->comment('Purpose of the hearing, or the name of the order');
            $table->text('details')->nullable()->comment('Business recorded, or a summary of the order');
            $table->date('next_date')->nullable();
            $table->string('judge', 150)->nullable();
            $table->string('order_url', 500)->nullable()->comment('Link to the order on an official court site');
            $table->foreignId('document_id')->nullable()->constrained()->nullOnDelete()->comment('The order as a document of the case');
            $table->string('source', 20)->comment('App\Enums\CourtDataSource');
            $table->string('provider', 40)->nullable();
            $table->string('external_ref', 120)->nullable()->comment('Stable key of a provider entry, so a refresh updates it in place');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['case_id', 'kind', 'external_ref']);
            $table->index(['case_id', 'kind', 'entry_date']);
        });

        // Court directory, shared by all advocates. Never seeded: advocates and the Super Admin add courts.
        Schema::create('courts', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('name', 200);
            $table->string('type', 30)->comment('App\Enums\CourtType');
            $table->string('city', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->string('lookup_key', 250)->unique()->comment('Lower-case name + city, to stop duplicates');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'name']);
        });

        Schema::create('courtrooms', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('court_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100)->comment('e.g. Court No. 5');
            $table->string('judge_name', 150)->nullable();
            $table->string('lookup_key', 120);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['court_id', 'lookup_key']);
        });

        // Where a case stands on a day's cause list (practice data: it names the advocate's case).
        Schema::create('cause_list_items', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->foreignId('hearing_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('courtroom_id')->constrained()->restrictOnDelete();
            $table->date('list_date');
            $table->unsignedInteger('item_number');
            $table->string('notes', 200)->nullable();
            $table->string('source', 20)->comment('App\Enums\CourtDataSource');
            $table->string('provider', 40)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['case_id', 'courtroom_id', 'list_date']);
            $table->index(['courtroom_id', 'list_date', 'item_number']);
            $table->index(['organization_id', 'list_date']);
        });

        // The live board: every report is kept; the newest one of a court room and day is its current state.
        Schema::create('courtroom_updates', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('courtroom_id')->constrained()->cascadeOnDelete();
            $table->date('board_date')->comment('Calendar day in the court timezone');
            $table->string('status', 20)->comment('App\Enums\CourtroomStatus');
            $table->unsignedInteger('item_number')->nullable();
            $table->string('case_reference', 100)->nullable()->comment('Case number as printed on the public cause list; never a client name');
            $table->string('note', 150)->nullable();
            $table->string('source', 20)->comment('App\Enums\CourtDataSource: community | official | sandbox');
            $table->string('provider', 40)->nullable();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['courtroom_id', 'board_date', 'id']);
            $table->index(['reported_by', 'created_at']);
        });

        // Who may report to the board: approved or blocked by a Super Admin (no row = the default of the reporting mode).
        Schema::create('court_reporters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 20)->comment('App\Enums\CourtReporterStatus');
            $table->string('reason', 300)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // New permission: admin.courts.manage (Super Admin).
        (new RolesAndPermissionsSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('court_reporters');
        Schema::dropIfExists('courtroom_updates');
        Schema::dropIfExists('cause_list_items');
        Schema::dropIfExists('courtrooms');
        Schema::dropIfExists('courts');
        Schema::dropIfExists('court_case_entries');
        Schema::dropIfExists('court_case_trackings');
        Schema::dropIfExists('court_settings');
        Schema::dropIfExists('court_requests');
        Schema::dropIfExists('court_data_providers');
    }
};
