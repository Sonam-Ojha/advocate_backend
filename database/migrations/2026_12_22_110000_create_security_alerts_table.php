<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 19 (docs/PHASE_19_PLAN.md D4): suspicious sign-in alerts. One row per rule, subject and hour (`dedupe_key`); later
 * matches in the same hour raise `occurrences`. Only the masked network and the device label are kept, never a full IP
 * address, an identifier typed in, a password or a code. Additive: a new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_alerts', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('rule', 40);
            $table->string('severity', 10);
            $table->string('status', 16)->default('open');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('network', 64)->nullable();
            $table->string('device_label', 100)->nullable();
            $table->string('channel', 10)->nullable();
            $table->string('dedupe_key', 160)->unique();
            $table->unsignedInteger('occurrences')->default(1);
            $table->json('details')->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamps();
            $table->index(['status', 'last_seen_at']);
            $table->index(['rule', 'last_seen_at']);
            $table->index(['user_id', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_alerts');
    }
};
