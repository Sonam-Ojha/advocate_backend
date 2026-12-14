<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10 (Advanced Legal AI, contract: docs/LEGAL_AI.md): case and document
 * conversations, grounded answers (sources, verified citations), the document
 * passage index with local embeddings, and the legal reference library a
 * Super Admin imports from official sources (nothing is pre-loaded).
 * Portable column types only (SQLite now, MySQL in production).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_conversations', function (Blueprint $table) {
            $table->string('kind', 20)->default('general')->comment('general | case | document');
            $table->foreignId('organization_id')->nullable()->constrained()->cascadeOnDelete()->comment('Practice of a case / document conversation');
            $table->foreignId('case_id')->nullable()->constrained('cases')->cascadeOnDelete();
            $table->foreignId('document_id')->nullable()->constrained('documents')->cascadeOnDelete();
            $table->index(['user_id', 'kind']);
        });

        Schema::table('ai_messages', function (Blueprint $table) {
            $table->string('action', 40)->nullable()->comment('App\Enums\AiAction');
            $table->json('params')->nullable();
            $table->json('sources')->nullable()->comment('Passages given to the model: type, uuid, title, label, excerpt');
            $table->json('citations')->nullable()->comment('References found in the answer and their verification');
            $table->boolean('partial')->default(false)->comment('Only part of a long document was read');
        });

        Schema::table('ai_requests', function (Blueprint $table) {
            // Audit only (no foreign keys: usage rows outlive cases and documents).
            $table->unsignedBigInteger('case_id')->nullable()->index();
            $table->unsignedBigInteger('document_id')->nullable()->index();
        });

        Schema::create('document_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('document_version_id')->comment('Version the text came from');
            $table->unsignedInteger('position');
            $table->text('content');
            $table->longText('embedding')->nullable()->comment('JSON float list; null = keyword search only');
            $table->string('embedding_model', 80)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['document_id', 'document_version_id', 'position']);
        });

        Schema::create('legal_sources', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('kind', 20)->comment('act | judgment');
            $table->string('title', 250);
            $table->string('short_name', 40)->nullable();
            $table->json('aliases')->nullable();
            $table->json('citations')->nullable()->comment('Judgments: reporter citations');
            $table->string('court', 200)->nullable();
            $table->date('decided_on')->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->string('source_url', 500)->comment('Where the text was taken from');
            $table->longText('summary')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['kind', 'title']);
        });

        Schema::create('legal_source_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('legal_source_id')->constrained()->cascadeOnDelete();
            $table->string('number', 20);
            $table->string('number_key', 20)->comment('Normalized number for lookups, e.g. "438" for "438(1)"');
            $table->string('heading', 300)->nullable();
            $table->longText('text');
            $table->unsignedInteger('position');

            $table->index(['legal_source_id', 'number_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_source_sections');
        Schema::dropIfExists('legal_sources');
        Schema::dropIfExists('document_chunks');

        Schema::table('ai_requests', function (Blueprint $table) {
            $table->dropIndex(['case_id']);
            $table->dropIndex(['document_id']);
            $table->dropColumn(['case_id', 'document_id']);
        });
        Schema::table('ai_messages', function (Blueprint $table) {
            $table->dropColumn(['action', 'params', 'sources', 'citations', 'partial']);
        });
        Schema::table('ai_conversations', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'kind']);
            $table->dropConstrainedForeignId('document_id');
            $table->dropConstrainedForeignId('case_id');
            $table->dropConstrainedForeignId('organization_id');
            $table->dropColumn('kind');
        });
    }
};
