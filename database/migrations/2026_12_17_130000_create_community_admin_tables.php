<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 16, module group D (docs/PHASE_16_PLAN.md D7–D9): moderation queue (priority, assignment), appeals,
 * the legal library publication workflow, court master data and server-side import previews.
 * New tables and nullable / defaulted columns only; existing rows are untouched (library entries become
 * `published` through the column default, report priority is derived from the reason while it is null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_reports', function (Blueprint $table) {
            // null = derived from the reason (App\Enums\ReportPriority::forReason); a moderator may set it.
            $table->string('priority', 10)->nullable()->comment('App\Enums\ReportPriority');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();

            $table->index(['status', 'priority']);
            $table->index(['assigned_to', 'status']);
        });

        Schema::create('moderation_appeals', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('appellant_id')->constrained('users')->cascadeOnDelete();
            $table->string('subject_type', 20)->comment('App\Enums\AppealSubject: restriction | action');
            $table->foreignId('restriction_id')->nullable()->constrained('user_restrictions')->nullOnDelete();
            $table->foreignId('moderation_action_id')->nullable()->constrained('moderation_actions')->nullOnDelete();
            $table->uuid('subject_uuid');
            $table->string('statement', 2000);
            $table->string('status', 16)->default('pending')->comment('App\Enums\AppealStatus');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_reason', 1000)->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            // "<subject_type>:<id>" while pending: one open appeal per subject.
            $table->string('open_key', 60)->nullable()->unique();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['appellant_id', 'created_at']);
        });

        Schema::table('legal_sources', function (Blueprint $table) {
            // Existing entries were in use: they stay published. Admin-made entries start as drafts.
            $table->string('publication_status', 16)->default('published')->comment('draft | published | archived');
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->string('title_hi', 250)->nullable();
            $table->text('summary_hi')->nullable();
            $table->string('category', 40)->nullable()->comment('App\Enums\LegalCategory');

            $table->index(['publication_status', 'kind']);
            $table->index('category');
        });

        Schema::table('courts', function (Blueprint $table) {
            $table->string('district', 100)->nullable();
            $table->string('complex_name', 200)->nullable();
            $table->string('establishment_code', 20)->nullable()->comment('Typed by an admin; never fetched');
            $table->string('address', 300)->nullable();
            $table->string('pincode', 6)->nullable();
            $table->string('source', 20)->nullable()->comment('App\Enums\CourtDataSource: manual (admin) | community (advocate); null = before Phase 16');

            $table->index(['state', 'district']);
            $table->index('establishment_code');
        });

        // A parsed bulk import waiting for its commit (legal library JSON, court CSV). Only the admin who made it can commit it.
        Schema::create('admin_import_previews', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('kind', 30)->comment('legal_library | courts');
            $table->foreignId('admin_user_id')->constrained('users')->cascadeOnDelete();
            $table->longText('rows')->comment('JSON: the rows that can be written, as parsed');
            $table->json('summary');
            $table->timestamp('expires_at');
            $table->timestamp('committed_at')->nullable();
            $table->json('result')->nullable();
            $table->timestamps();

            $table->index(['admin_user_id', 'kind']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_import_previews');
        Schema::table('courts', function (Blueprint $table) {
            $table->dropIndex(['state', 'district']);
            $table->dropIndex(['establishment_code']);
            $table->dropColumn(['district', 'complex_name', 'establishment_code', 'address', 'pincode', 'source']);
        });
        Schema::table('legal_sources', function (Blueprint $table) {
            $table->dropIndex(['publication_status', 'kind']);
            $table->dropIndex(['category']);
            $table->dropConstrainedForeignId('published_by');
            $table->dropColumn(['publication_status', 'published_at', 'archived_at', 'title_hi', 'summary_hi', 'category']);
        });
        Schema::dropIfExists('moderation_appeals');
        Schema::table('content_reports', function (Blueprint $table) {
            $table->dropIndex(['status', 'priority']);
            $table->dropIndex(['assigned_to', 'status']);
            $table->dropConstrainedForeignId('assigned_to');
            $table->dropColumn(['priority', 'assigned_at']);
        });
    }
};
