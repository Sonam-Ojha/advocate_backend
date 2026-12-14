<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 18 (docs/PHASE_18_PLAN.md D9): notification templates and campaigns sent by the platform team. Sending goes through the
 * Notifier, so every attempt is a `notification_deliveries` row (now tagged with its campaign for the report). The campaign keeps
 * the text (en + hi); notifications and delivery rows keep only the campaign uuid. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_templates', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('name', 120);
            $table->string('title_en', 150);
            $table->string('title_hi', 150)->nullable();
            $table->text('body_en');
            $table->text('body_hi')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable()->comment('Archived templates are kept (campaigns copy their text)');
            $table->timestamps();
        });

        Schema::create('notification_campaigns', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('template_id')->nullable()->constrained('notification_templates')->nullOnDelete();
            $table->string('title_en', 150);
            $table->string('title_hi', 150)->nullable();
            $table->text('body_en');
            $table->text('body_hi')->nullable();
            $table->string('audience', 20)->comment('all | advocates | clients | selected');
            $table->json('filters')->nullable()->comment('{verified_only?: bool} for advocates');
            $table->json('channels')->comment('in_app is always included; push / email when the deployment has them');
            $table->boolean('emergency')->default(false)->comment('Ignores opt-outs for in-app and push; needs re-auth');
            $table->string('status', 20)->default('draft')->comment('App\Enums\CampaignStatus');
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('recipients_count')->default(0);
            $table->json('stats')->nullable()->comment('Delivery counts saved when sending ends (delivery rows are pruned later)');
            $table->string('cancel_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'scheduled_at']);
        });

        Schema::create('notification_campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notification_campaign_id')->constrained(indexName: 'notif_campaign_recipients_campaign_fk')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['notification_campaign_id', 'user_id'], 'campaign_recipient_unique');
        });

        Schema::table('notification_deliveries', function (Blueprint $table) {
            $table->foreignId('notification_campaign_id')->nullable()->after('hearing_reminder_id')
                ->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('notification_deliveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('notification_campaign_id');
        });
        Schema::dropIfExists('notification_campaign_recipients');
        Schema::dropIfExists('notification_campaigns');
        Schema::dropIfExists('notification_templates');
    }
};
