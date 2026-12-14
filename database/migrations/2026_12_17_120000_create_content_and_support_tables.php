<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 16, module group C: announcements (+ per-user receipts), support tickets (messages, attachments, events), feedback /
 * feature requests (+ events) and versioned CMS pages (D10). New tables only; existing data untouched. Status and type
 * columns are VARCHAR backed by enums in app/Enums. Works on SQLite (development, tests) and MySQL 8 (production).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('type', 20)->comment('App\Enums\AnnouncementType');
            $table->string('priority', 20)->default('normal')->comment('App\Enums\AnnouncementPriority');
            $table->string('status', 20)->default('draft')->comment('App\Enums\AnnouncementStatus');
            $table->string('title_en', 200);
            $table->string('title_hi', 200)->nullable();
            $table->text('body_en');
            $table->text('body_hi')->nullable();
            $table->json('audience_roles')->comment('List of platform roles: advocate, client');
            $table->json('audience_plans')->nullable()->comment('Subscription plan uuids (advocates); null = any');
            $table->boolean('verified_only')->default(false)->comment('Advocates: only verified ones');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('requires_acknowledgement')->default(false);
            $table->boolean('dismissible')->default(true);
            $table->boolean('notify')->default(false)->comment('Send an in-app notification when it starts');
            $table->timestamp('notification_queued_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'starts_at', 'ends_at']);
            $table->index(['type', 'status']);
        });

        Schema::create('announcement_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('seen_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();

            $table->unique(['announcement_id', 'user_id']);
            $table->index(['user_id', 'dismissed_at']);
        });

        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('number', 20)->nullable()->unique()->comment('Readable number, T-000123 (from the id)');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete()->comment('The requester');
            $table->string('requester_role', 20)->nullable()->comment('advocate | client at creation');
            $table->string('category', 20)->comment('App\Enums\SupportTicketCategory');
            $table->string('subject', 200);
            $table->string('status', 20)->default('open')->comment('App\Enums\SupportTicketStatus');
            $table->string('priority', 20)->default('normal')->comment('App\Enums\SupportPriority');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('first_response_at')->nullable()->comment('First public admin reply');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->unsignedTinyInteger('rating')->nullable()->comment('1-5, once resolved');
            $table->text('rating_comment')->nullable();
            $table->timestamp('rated_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'priority']);
            $table->index(['assigned_to', 'status']);
            $table->index(['user_id', 'created_at']);
            $table->index(['category', 'created_at']);
            $table->index(['created_at']);
        });

        Schema::create('support_ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_kind', 10)->comment('user | admin');
            $table->boolean('is_internal')->default(false)->comment('Internal note: admins only, never shown to the user');
            $table->text('body');
            $table->timestamps();

            $table->index(['support_ticket_id', 'is_internal', 'created_at'], 'support_msgs_ticket_internal_created_idx');
        });

        Schema::create('support_ticket_attachments', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('support_ticket_message_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('disk', 40);
            $table->string('path', 255)->comment('Never returned by the API');
            $table->string('original_name', 160);
            $table->string('extension', 10);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->timestamps();

            $table->index(['support_ticket_id']);
        });

        Schema::create('support_ticket_events', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_kind', 10)->comment('user | admin');
            $table->string('type', 40)->comment('created, user_replied, admin_replied, internal_note, assigned, …');
            $table->json('properties')->nullable()->comment('Labels and uuids only; never message text');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['support_ticket_id', 'created_at']);
        });

        Schema::create('feedback_items', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('requester_role', 20)->nullable();
            $table->string('type', 20)->comment('App\Enums\FeedbackType');
            $table->string('category', 20)->comment('App\Enums\FeedbackCategory');
            $table->string('title', 200);
            $table->text('description');
            $table->string('status', 20)->default('new')->comment('App\Enums\FeedbackStatus');
            $table->string('priority', 20)->default('normal')->comment('App\Enums\SupportPriority');
            $table->foreignId('duplicate_of_id')->nullable()->constrained('feedback_items')->nullOnDelete();
            $table->text('admin_response')->nullable()->comment('Shown to the user');
            $table->timestamp('responded_at')->nullable();
            $table->foreignId('responded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('internal_note')->nullable()->comment('Admins only, never shown to the user');
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'type']);
            $table->index(['user_id', 'created_at']);
            $table->index(['duplicate_of_id']);
        });

        Schema::create('feedback_events', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('feedback_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 40)->comment('created, status_changed, priority_changed, responded, note_updated, duplicate_marked, …');
            $table->json('properties')->nullable()->comment('Labels and uuids only');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['feedback_item_id', 'created_at']);
        });

        Schema::create('cms_page_versions', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('page_key', 30)->comment('App\Enums\CmsPageKey');
            $table->unsignedInteger('version');
            $table->string('status', 20)->default('draft')->comment('App\Enums\CmsPageStatus');
            $table->string('title_en', 200);
            $table->string('title_hi', 200)->nullable();
            $table->longText('body_en')->comment('Markdown-style plain text');
            $table->longText('body_hi')->nullable();
            $table->string('change_note', 500)->nullable();
            $table->unsignedInteger('based_on_version')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->unique(['page_key', 'version']);
            $table->index(['page_key', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cms_page_versions');
        Schema::dropIfExists('feedback_events');
        Schema::dropIfExists('feedback_items');
        Schema::dropIfExists('support_ticket_events');
        Schema::dropIfExists('support_ticket_attachments');
        Schema::dropIfExists('support_ticket_messages');
        Schema::dropIfExists('support_tickets');
        Schema::dropIfExists('announcement_receipts');
        Schema::dropIfExists('announcements');
    }
};
