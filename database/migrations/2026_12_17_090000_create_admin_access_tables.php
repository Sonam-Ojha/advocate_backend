<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 16 (docs/PHASE_16_PLAN.md D1–D4, docs/SUPER_ADMIN_REQUIREMENTS.md §2, §3, §8): admin access as a row per
 * user (never a replacement for the user's role), configurable admin roles, invitations of existing advocates
 * and the append-only admin audit log. New tables only; existing data untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_roles', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('key', 60)->unique()->comment('Preset key (super_admin, support_admin, …) or custom-<random>');
            $table->string('name', 100)->nullable()->comment('Custom roles only; presets are translated by key');
            $table->string('description', 255)->nullable();
            $table->boolean('is_preset')->default(false);
            $table->json('permissions')->comment('List of App\Enums\AdminPermission values');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('platform_admins', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('level', 20)->comment('App\Enums\AdminLevel: owner | admin');
            // Exactly one Owner Admin: 1 for the owner, null for everyone else (unique index; SQLite and MySQL).
            $table->unsignedTinyInteger('owner_slot')->nullable()->unique();
            $table->foreignId('admin_role_id')->nullable()->constrained('admin_roles')->nullOnDelete();
            $table->string('status', 20)->default('active')->comment('App\Enums\AdminStatus');
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('granted_at')->nullable();
            $table->foreignId('status_changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('status_changed_at')->nullable();
            $table->string('status_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'level']);
        });

        Schema::create('admin_invitations', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete()->comment('The invited advocate');
            $table->foreignId('admin_role_id')->constrained('admin_roles')->cascadeOnDelete();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('pending')->comment('App\Enums\AdminInvitationStatus');
            $table->string('message', 500)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::create('admin_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('admin_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('admin_level', 20)->nullable();
            $table->string('admin_role', 60)->nullable();
            $table->string('action', 100)->comment('e.g. advocates.suspend, features.update, admin.sign_in');
            $table->string('module', 40);
            $table->string('target_type', 40)->nullable();
            $table->uuid('target_uuid')->nullable();
            $table->json('changes')->nullable()->comment('{before, after}: non-confidential fields only');
            $table->string('reason', 1000)->nullable();
            $table->string('result', 20)->default('succeeded')->comment('succeeded | refused | failed');
            $table->uuid('request_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['created_at']);
            $table->index(['module', 'action', 'created_at']);
            $table->index(['admin_user_id', 'created_at']);
            $table->index(['target_type', 'target_uuid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_audit_logs');
        Schema::dropIfExists('admin_invitations');
        Schema::dropIfExists('platform_admins');
        Schema::dropIfExists('admin_roles');
    }
};
