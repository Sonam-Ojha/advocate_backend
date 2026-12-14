<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 18 (docs/PHASE_18_PLAN.md D10): integration settings set in the console (payment, push, email, SMS, WhatsApp). One row per
 * category; saved values take precedence over `.env` (nothing saved = `.env` as before). Credentials are one encrypted JSON blob
 * (APP_KEY) and are never returned, logged or audited. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_settings', function (Blueprint $table) {
            $table->id();
            $table->string('category', 20)->unique()->comment('payment | push | email | sms | whatsapp');
            $table->boolean('enabled')->nullable()->comment('null = the .env value');
            $table->string('provider', 30)->nullable()->comment('Selected provider; null = the .env value');
            $table->text('credentials')->nullable()->comment('Encrypted JSON {provider: {field: value}}; never returned');
            $table->json('settings')->nullable()->comment('Non-secret values {provider: {field: value}}');
            $table->timestamp('last_checked_at')->nullable();
            $table->string('last_check_result', 40)->nullable()->comment('ok | disabled | credentials_missing | driver_missing | …');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_settings');
    }
};
