<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 15 (D2): one row of display and personalisation preferences per user, synchronised
 * between the website and the app. New table only. The language stays in users.preferred_locale.
 * JSON columns hold only keys from the server registries (never text, never record ids):
 *   dashboard     {"widgets": [{"key": "...", "visible": true}, ...]}
 *   quick_actions {"selected": ["new_case", ...]}
 *   onboarding    {"dismissed_at": ..., "completed_at": ..., "seen_steps": [...], "seen_tips": [...]}
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('theme', 10)->default('system')->comment('App\Enums\ThemePreference');
            $table->string('font_size', 10)->default('default')->comment('App\Enums\FontSizePreference');
            $table->json('dashboard')->nullable()->comment('null = default layout');
            $table->json('quick_actions')->nullable()->comment('null = default selection');
            $table->json('onboarding')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_preferences');
    }
};
