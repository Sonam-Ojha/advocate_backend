<?php

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Phase 14: messaging (direct, case and group conversations), the advocate community and its
 * moderation. New tables only; no existing table or column changes. Contract:
 * docs/MESSAGING_AND_COMMUNITY.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('type', 16); // direct | case | group
            // direct: "min:max" user ids (one conversation per pair); case: "case:{id}".
            $table->string('pair_key', 64)->nullable()->unique();
            $table->foreignId('case_id')->nullable()->constrained('cases')->cascadeOnDelete();
            // group: the chamber of a chamber group (members must belong to it).
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('name', 120)->nullable();
            $table->string('description', 1000)->nullable();
            $table->string('visibility', 16)->nullable(); // group: public | private
            $table->boolean('join_approval')->default(true);
            $table->string('posting', 16)->default('everyone'); // everyone | admins
            $table->string('status', 16)->default('active'); // active | closed (moderation)
            $table->string('photo_disk', 40)->nullable();
            $table->string('photo_path')->nullable();
            $table->string('photo_mime', 60)->nullable();
            $table->timestamp('photo_updated_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('last_message_id')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->string('name_key', 120)->nullable(); // lower-case name for search
            $table->timestamps();

            $table->index(['type', 'visibility', 'status']);
            $table->index('name_key');
        });

        Schema::create('conversation_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16)->default('member'); // owner | admin | member
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('last_read_message_id')->nullable();
            $table->unsignedBigInteger('last_delivered_message_id')->nullable();
            $table->timestamp('last_read_at')->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamp('muted_until')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('pinned_at')->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'user_id']);
            $table->index(['user_id', 'left_at']);
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sender_id')->nullable()->constrained('users')->nullOnDelete();
            // Made by the sending client for each message; a retry with the same id stores nothing new.
            $table->uuid('client_message_id')->nullable();
            $table->string('type', 16)->default('text'); // text | file | voice | system
            $table->text('body')->nullable();
            $table->foreignId('reply_to_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->boolean('forwarded')->default(false);
            $table->boolean('is_announcement')->default(false);
            $table->string('system_kind', 40)->nullable();
            $table->json('properties')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('pinned_at')->nullable();
            $table->foreignId('pinned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['sender_id', 'client_message_id']);
            $table->index(['conversation_id', 'id']);
            $table->index(['conversation_id', 'pinned_at']);
        });

        Schema::create('message_attachments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16); // image | document | audio
            $table->string('original_name');
            $table->string('disk', 40);
            $table->string('path');
            $table->string('extension', 10);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'kind']);
        });

        Schema::create('message_reactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('emoji', 16);
            $table->timestamps();

            $table->unique(['message_id', 'user_id']);
        });

        Schema::create('conversation_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16); // invite | join
            $table->string('status', 16)->default('pending'); // pending | accepted | declined | cancelled
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('message', 300)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            // "conversation:user" while pending, so a person has one open invitation or request per group.
            $table->string('open_key', 64)->nullable()->unique();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['conversation_id', 'type', 'status']);
        });

        Schema::create('user_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blocker_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('blocked_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['blocker_id', 'blocked_id']);
            $table->index('blocked_id');
        });

        Schema::create('messaging_presence', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('last_seen_visibility', 16)->default('contacts'); // everyone | contacts | nobody
            $table->boolean('read_receipts')->default(true);
            $table->timestamps();
        });

        Schema::create('content_reports', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject_type', 16); // message | post | comment | user | group
            $table->unsignedBigInteger('subject_id');
            $table->uuid('subject_uuid');
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 30);
            $table->string('details', 1000)->nullable();
            // What the reporter sent: for a message, that message's text and file names only.
            $table->json('snapshot')->nullable();
            $table->string('status', 16)->default('open'); // open | actioned | dismissed
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->string('resolution', 1000)->nullable();
            // "reporter:type:id" while open: one open report per person and subject.
            $table->string('open_key', 80)->nullable()->unique();
            $table->timestamps();

            $table->index(['status', 'subject_type', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('community_categories', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('slug', 60)->unique();
            $table->string('name_en', 80);
            $table->string('name_hi', 80);
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('community_posts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('author_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('category_id')->constrained('community_categories')->restrictOnDelete();
            $table->string('kind', 16); // discussion | question | knowledge
            $table->string('title', 200);
            $table->text('body');
            $table->string('status', 16)->default('published'); // published | removed
            $table->string('removed_reason', 500)->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('removed_at')->nullable();
            $table->unsignedBigInteger('accepted_comment_id')->nullable();
            $table->unsignedInteger('like_count')->default(0);
            $table->unsignedInteger('comment_count')->default(0);
            $table->unsignedInteger('bookmark_count')->default(0);
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'deleted_at', 'created_at']);
            $table->index(['category_id', 'status']);
            $table->index(['author_id', 'created_at']);
        });

        Schema::create('community_post_attachments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('post_id')->constrained('community_posts')->cascadeOnDelete();
            $table->string('kind', 16); // image | document
            $table->string('original_name');
            $table->string('disk', 40);
            $table->string('path');
            $table->string('extension', 10);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->timestamps();
        });

        Schema::create('community_comments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('post_id')->constrained('community_posts')->cascadeOnDelete();
            $table->foreignId('author_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('community_comments')->cascadeOnDelete();
            $table->text('body');
            $table->string('status', 16)->default('published');
            $table->string('removed_reason', 500)->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('removed_at')->nullable();
            $table->unsignedInteger('like_count')->default(0);
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();

            $table->index(['post_id', 'id']);
        });

        Schema::create('community_likes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('likeable_type', 16); // post | comment
            $table->unsignedBigInteger('likeable_id');
            $table->timestamps();

            $table->unique(['likeable_type', 'likeable_id', 'user_id']);
        });

        Schema::create('community_bookmarks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('post_id')->constrained('community_posts')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'post_id']);
        });

        Schema::create('community_follows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('follower_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('followed_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['follower_id', 'followed_id']);
            $table->index('followed_id');
        });

        Schema::create('community_settings', function (Blueprint $table) {
            $table->id();
            $table->text('guidelines_en')->nullable();
            $table->text('guidelines_hi')->nullable();
            $table->unsignedInteger('guidelines_version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('user_restrictions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16); // community | messaging | suspension
            $table->string('reason', 1000);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable(); // null = until lifted
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('lifted_at')->nullable();
            $table->foreignId('lifted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'kind', 'lifted_at']);
        });

        Schema::create('moderation_actions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('moderator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('target_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 30);
            $table->string('subject_type', 16)->nullable();
            $table->uuid('subject_uuid')->nullable();
            $table->foreignId('report_id')->nullable()->constrained('content_reports')->nullOnDelete();
            $table->string('reason', 1000)->nullable();
            $table->json('properties')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['target_user_id', 'created_at']);
            $table->index(['action', 'created_at']);
        });

        // New permission: admin.community.moderate (Super Admin).
        (new RolesAndPermissionsSeeder)->run();

        // Configuration, not sample data: the owner's default legal categories (editable by the Super Admin).
        $now = now();
        $defaults = [
            ['civil-law', 'Civil Law', 'सिविल कानून'],
            ['criminal-law', 'Criminal Law', 'आपराधिक कानून'],
            ['family-law', 'Family Law', 'पारिवारिक कानून'],
            ['corporate-law', 'Corporate Law', 'कॉरपोरेट कानून'],
            ['property-law', 'Property Law', 'संपत्ति कानून'],
            ['taxation', 'Taxation', 'कराधान'],
            ['constitutional-law', 'Constitutional Law', 'संवैधानिक कानून'],
        ];
        foreach ($defaults as $i => [$slug, $en, $hi]) {
            DB::table('community_categories')->insert([
                'uuid' => (string) Str::uuid(),
                'slug' => $slug,
                'name_en' => $en,
                'name_hi' => $hi,
                'position' => $i + 1,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        foreach ([
            'moderation_actions', 'user_restrictions', 'community_settings', 'community_follows', 'community_bookmarks',
            'community_likes', 'community_comments', 'community_post_attachments', 'community_posts', 'community_categories',
            'content_reports', 'messaging_presence', 'user_blocks', 'conversation_requests', 'message_reactions',
            'message_attachments', 'messages', 'conversation_members', 'conversations',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
