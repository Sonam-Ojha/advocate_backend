<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 19 (docs/PHASE_19_PLAN.md D3): one row per website session, whatever the session driver (database or Redis), so a
 * session can be listed and ended from another device or by an admin. Only the SHA-256 of a random key kept in the session
 * is stored; the device is a short label parsed from the user agent and the IP address is kept masked (/24 or /48).
 * Additive: a new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('key_hash', 64)->unique();
            $table->string('device_label', 100)->nullable();
            $table->string('network', 64)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('admin_started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 40)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'ended_at']);
            $table->index(['admin_started_at', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_sessions');
    }
};
