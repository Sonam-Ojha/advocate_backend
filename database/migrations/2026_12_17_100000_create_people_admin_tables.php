<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 16 group A (docs/PHASE_16_PLAN.md D6, D7): manual advocate verification requests and their documents (private
 * `verification` disk), internal admin notes about an account, and account deletion requests. New tables plus one index on
 * `advocate_profiles.verification_status`; existing data untouched. Works on SQLite and MySQL 8.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advocate_verification_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete()->comment('The advocate');
            $table->string('bar_council', 120);
            $table->string('enrollment_number', 50);
            $table->date('enrollment_date')->nullable();
            $table->string('name_on_roll', 150);
            $table->string('note', 1000)->nullable()->comment("The advocate's note to the reviewer");
            $table->string('status', 20)->default('submitted')->comment('App\Enums\VerificationRequestStatus');
            $table->string('info_request', 1000)->nullable()->comment('What the reviewer asked for (shown to the advocate)');
            $table->timestamp('info_requested_at')->nullable();
            $table->string('decision_reason', 1000)->nullable()->comment('Shown to the advocate');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('reverification_reason', 1000)->nullable()->comment('Set when an approved verification is withdrawn');
            $table->foreignId('reverification_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reverification_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'submitted_at']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('advocate_verification_documents', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('request_id')->constrained('advocate_verification_requests')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete()->comment('The advocate (owner of the file)');
            $table->string('kind', 30)->comment('App\Enums\VerificationDocumentKind');
            $table->string('disk', 40);
            $table->string('path', 500)->comment('Generated path; never the uploaded file name');
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->string('extension', 10);
            $table->unsignedBigInteger('size_bytes');
            $table->string('checksum_sha256', 64);
            $table->timestamps();

            $table->index(['request_id', 'id']);
        });

        Schema::create('account_admin_notes', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete()->comment('The account the note is about');
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body')->comment('Internal; never shown to the account holder');
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        Schema::create('account_deletion_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20)->comment('advocate | client at the time of the request');
            $table->string('reason', 1000)->nullable()->comment("The account holder's reason");
            $table->string('status', 20)->default('pending')->comment('App\Enums\DeletionRequestStatus');
            $table->string('response', 1000)->nullable()->comment('Shown to the account holder');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'role', 'created_at']);
            $table->index(['user_id', 'status']);
        });

        Schema::table('advocate_profiles', function (Blueprint $table) {
            $table->index('verification_status');
        });
    }

    public function down(): void
    {
        Schema::table('advocate_profiles', function (Blueprint $table) {
            $table->dropIndex(['verification_status']);
        });
        Schema::dropIfExists('account_deletion_requests');
        Schema::dropIfExists('account_admin_notes');
        Schema::dropIfExists('advocate_verification_documents');
        Schema::dropIfExists('advocate_verification_requests');
    }
};
