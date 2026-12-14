<?php

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 09: AI integration. Provider settings (API keys encrypted with the
 * application key), platform AI settings, per-user limits, conversations,
 * messages and one row per provider call for usage and cost tracking.
 * Also adds the email verification codes used to prove email ownership.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_providers', function (Blueprint $table) {
            $table->id();
            $table->string('key', 20)->unique();
            $table->boolean('enabled')->default(false);
            $table->string('model', 120)->nullable();
            $table->string('base_url', 255)->nullable();
            $table->text('api_key')->nullable(); // encrypted cast; never returned by the API
            $table->unsignedSmallInteger('timeout_seconds')->nullable();
            $table->decimal('input_price_per_million', 12, 4)->nullable();
            $table->decimal('output_price_per_million', 12, 4)->nullable();
            $table->timestamp('last_tested_at')->nullable();
            $table->string('last_test_status', 20)->nullable();
            $table->string('last_test_error', 60)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ai_settings', function (Blueprint $table) {
            $table->id();
            $table->string('default_provider', 20)->nullable();
            $table->json('fallback_providers')->nullable();
            $table->boolean('fallback_enabled')->default(true);
            $table->unsignedInteger('daily_request_limit')->nullable();
            $table->unsignedInteger('monthly_request_limit')->nullable();
            $table->unsignedBigInteger('daily_token_limit')->nullable();
            $table->unsignedBigInteger('monthly_token_limit')->nullable();
            $table->unsignedInteger('max_output_tokens')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ai_user_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('daily_request_limit')->nullable();
            $table->unsignedInteger('monthly_request_limit')->nullable();
            $table->unsignedBigInteger('daily_token_limit')->nullable();
            $table->unsignedBigInteger('monthly_token_limit')->nullable();
            $table->timestamp('external_consent_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_conversations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->string('language', 5)->default('en');
            $table->unsignedInteger('message_count')->default(0);
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'last_message_at']);
        });

        Schema::create('ai_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('conversation_id')->nullable(); // kept after the conversation is deleted
            $table->string('purpose', 20); // chat | connection_test
            $table->string('provider', 20);
            $table->string('model', 120)->nullable();
            $table->unsignedTinyInteger('attempt')->default(1); // 1 = first try, 2+ = fallback
            $table->string('status', 20); // succeeded | failed | refused
            $table->string('error_code', 40)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('total_tokens')->default(0);
            $table->unsignedInteger('latency_ms')->nullable();
            $table->decimal('cost', 14, 6)->nullable();
            $table->string('cost_source', 20)->nullable(); // estimate | local
            $table->string('currency', 3)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'created_at']);
            $table->index(['provider', 'created_at']);
            $table->index(['purpose', 'created_at']);
        });

        Schema::create('ai_messages', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('conversation_id')->constrained('ai_conversations')->cascadeOnDelete();
            $table->string('role', 12); // user | assistant
            $table->text('content')->nullable();
            $table->string('status', 12)->default('completed'); // completed | failed
            $table->string('error_code', 40)->nullable();
            $table->string('provider', 20)->nullable();
            $table->string('model', 120)->nullable();
            $table->boolean('used_fallback')->default(false);
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->foreignId('ai_request_id')->nullable()->constrained('ai_requests')->nullOnDelete();
            $table->timestamps();
            $table->index(['conversation_id', 'id']);
        });

        Schema::create('email_verification_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('email', 255);
            $table->string('code_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'created_at']);
        });

        // New permissions: admin.ai.manage (Super Admin) and ai.assistant.use (advocates).
        (new RolesAndPermissionsSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('email_verification_codes');
        Schema::dropIfExists('ai_messages');
        Schema::dropIfExists('ai_requests');
        Schema::dropIfExists('ai_conversations');
        Schema::dropIfExists('ai_user_settings');
        Schema::dropIfExists('ai_settings');
        Schema::dropIfExists('ai_providers');
    }
};
