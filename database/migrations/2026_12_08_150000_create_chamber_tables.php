<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 08: chambers and junior advocate management.
 *
 * A chamber is an organization of type "chamber"; members keep their
 * independent practice (another organization). Everything here is scoped by
 * organization_id, like the practice data. Portable column types only
 * (SQLite now, MySQL in production): JSON, strings, timestamps.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->text('description')->nullable()->after('type');
            $table->string('city', 100)->nullable()->after('description');
            $table->string('court', 150)->nullable()->after('city');
        });

        Schema::table('organization_user', function (Blueprint $table) {
            // Custom permission list for this member (null = the role's permissions).
            $table->json('permissions')->nullable()->after('role');
            $table->foreignId('invited_by')->nullable()->after('joined_at')->constrained('users')->nullOnDelete();
            $table->timestamp('removed_at')->nullable()->after('invited_by');
            $table->foreignId('removed_by')->nullable()->after('removed_at')->constrained('users')->nullOnDelete();
            $table->index(['organization_id', 'status']);
        });

        Schema::create('chamber_invitations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('contact_type', 10)->comment('phone|email');
            $table->string('contact', 191)->comment('E.164 phone or lower-case email');
            $table->string('role', 30)->comment('App\Enums\MembershipRole');
            $table->string('message', 500)->nullable();
            $table->string('status', 20)->default('pending')->comment('App\Enums\ChamberInvitationStatus');
            $table->timestamp('expires_at');
            $table->timestamp('responded_at')->nullable();
            $table->foreignId('responded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'status']);
            $table->index(['contact', 'status']);
        });

        Schema::create('case_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['case_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::table('hearings', function (Blueprint $table) {
            $table->foreignId('assigned_to')->nullable()->after('previous_hearing_id')->constrained('users')->nullOnDelete();
            $table->index(['organization_id', 'assigned_to']);
        });

        Schema::create('chamber_activities', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 50)->comment('App\Enums\ChamberActivityType');
            $table->string('subject_type', 20)->nullable();
            $table->string('subject_uuid', 36)->nullable();
            $table->string('subject_label', 255)->nullable();
            $table->json('properties')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['organization_id', 'created_at']);
            $table->index(['organization_id', 'actor_id']);
            $table->index(['organization_id', 'subject_user_id']);
            $table->index(['organization_id', 'type']);
        });

        Schema::create('chamber_statistics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('members')->default(0);
            $table->unsignedInteger('senior_advocates')->default(0);
            $table->unsignedInteger('advocates')->default(0);
            $table->unsignedInteger('junior_advocates')->default(0);
            $table->unsignedInteger('staff')->default(0);
            $table->unsignedInteger('clients')->default(0);
            $table->unsignedInteger('cases')->default(0);
            $table->unsignedInteger('active_cases')->default(0);
            $table->unsignedInteger('hearings_upcoming')->default(0);
            $table->unsignedInteger('open_tasks')->default(0);
            $table->unsignedInteger('documents')->default(0);
            $table->unsignedInteger('invitations_sent')->default(0);
            $table->unsignedInteger('invitations_accepted')->default(0);
            $table->unsignedInteger('invitations_rejected')->default(0);
            $table->unsignedInteger('invitations_expired')->default(0);
            $table->unsignedInteger('invitations_cancelled')->default(0);
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('refreshed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chamber_statistics');
        Schema::dropIfExists('chamber_activities');
        Schema::table('hearings', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'assigned_to']);
            $table->dropConstrainedForeignId('assigned_to');
        });
        Schema::dropIfExists('case_members');
        Schema::dropIfExists('chamber_invitations');
        Schema::table('organization_user', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'status']);
            $table->dropConstrainedForeignId('removed_by');
            $table->dropColumn('removed_at');
            $table->dropConstrainedForeignId('invited_by');
            $table->dropColumn('permissions');
        });
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['description', 'city', 'court']);
        });
    }
};
