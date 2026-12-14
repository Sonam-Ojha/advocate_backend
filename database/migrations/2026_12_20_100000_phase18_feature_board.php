<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 18 (docs/PHASE_18_PLAN.md D7, D8): beta mode and coming-soon labels on feature switches, and the public feature board
 * (requests and one vote per person). Additive: existing feature settings keep their values (beta off, no label).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('feature_settings', function (Blueprint $table) {
            $table->boolean('beta')->default(false)->after('requires_verification')
                ->comment('On only for people with an enabled user override (the beta list)');
            $table->string('coming_soon_en', 120)->nullable()->after('beta');
            $table->string('coming_soon_hi', 120)->nullable()->after('coming_soon_en');
        });

        Schema::create('feature_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('title_en', 200);
            $table->string('title_hi', 200)->nullable();
            $table->text('description_en')->nullable();
            $table->text('description_hi')->nullable();
            $table->string('status', 20)->default('open')->comment('App\Enums\FeatureRequestStatus');
            $table->string('audience', 20)->default('both')->comment('advocates | clients | both');
            $table->boolean('coming_soon')->default(false);
            $table->string('expected', 7)->nullable()->comment('Expected month YYYY-MM (coming soon), shown as given');
            $table->unsignedInteger('votes_count')->default(0)->comment('Recounted from feature_votes after every change');
            $table->foreignId('source_feedback_id')->nullable()->constrained('feedback_items')->nullOnDelete();
            $table->foreignId('merged_into_id')->nullable()->constrained('feature_requests')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'audience']);
            $table->index(['coming_soon', 'status']);
        });

        Schema::create('feature_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('feature_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['feature_request_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feature_votes');
        Schema::dropIfExists('feature_requests');
        Schema::table('feature_settings', function (Blueprint $table) {
            $table->dropColumn(['beta', 'coming_soon_en', 'coming_soon_hi']);
        });
    }
};
