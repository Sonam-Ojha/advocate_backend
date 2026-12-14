<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indian legal knowledge base (Phase 10 extension, contract: docs/LEGAL_KNOWLEDGE_BASE.md).
 * The reference library gains: whether an entry's text was really imported or
 * is only a link to the official source, the legal status of an act (in force
 * / repealed, with dates), amendments, where an entry came from (so it can be
 * updated in place), judgment details and text, import runs, and a passage
 * index with local embeddings for retrieval.
 * Portable column types only (SQLite now, MySQL in production).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('legal_sources', function (Blueprint $table) {
            // Judgments of different courts share titles ("X v. State"): identity is origin + external id.
            $table->dropUnique(['kind', 'title']);
        });

        Schema::table('legal_sources', function (Blueprint $table) {
            $table->string('text_status', 20)->default('imported')->comment('imported | link_only (official link, no text: never verifies a citation)');
            $table->string('origin', 30)->default('manual')->comment('manual | catalogue | sc_open_data | hc_open_data');
            $table->string('external_id', 190)->nullable()->comment('Identifier at the origin, for updates');
            $table->string('remote_version', 120)->nullable()->comment('Version marker at the origin (e.g. ETag)');
            $table->string('act_number', 20)->nullable();
            $table->date('enacted_on')->nullable();
            $table->date('commenced_on')->nullable()->comment('Date the act came into force');
            $table->string('status', 20)->nullable()->comment('Acts: in_force | repealed');
            $table->date('repealed_on')->nullable();
            $table->string('repealed_by', 250)->nullable()->comment('Title of the repealing act');
            $table->string('status_note', 500)->nullable();
            $table->string('case_number', 200)->nullable();
            $table->string('bench', 500)->nullable()->comment('Judgments: judges');
            $table->longText('body')->nullable()->comment('Judgments: full text');
            $table->string('license', 60)->nullable();
            $table->string('attribution', 300)->nullable();
            $table->char('checksum', 64)->nullable()->comment('SHA-256 of the imported content');
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('fetched_at')->nullable();
            $table->timestamp('verified_at')->nullable()->comment('When the imported text was checked against its metadata');
            $table->timestamp('indexed_at')->nullable();

            $table->index(['kind', 'title']);
            $table->index(['origin', 'external_id']);
            $table->index(['kind', 'text_status']);
        });

        Schema::table('legal_source_sections', function (Blueprint $table) {
            $table->string('status', 20)->default('in_force')->comment('in_force | omitted | repealed');
            $table->date('effective_from')->nullable();
            $table->string('note', 500)->nullable()->comment('Amendment note, e.g. "Substituted by Act 22 of 2018"');
        });

        Schema::create('legal_source_amendments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('legal_source_id')->constrained()->cascadeOnDelete();
            $table->string('title', 250)->comment('The amending act');
            $table->string('act_number', 20)->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->date('enacted_on')->nullable();
            $table->date('effective_on')->nullable();
            $table->json('sections')->nullable()->comment('Section numbers the amendment changed');
            $table->text('note')->nullable();
            $table->string('source_url', 500)->nullable();
            $table->unsignedInteger('position');

            $table->index(['legal_source_id', 'position']);
        });

        Schema::create('legal_source_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('legal_source_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('legal_source_section_id')->nullable()->comment('Acts: the section the passage belongs to');
            $table->unsignedInteger('position');
            $table->text('content');
            $table->longText('embedding')->nullable()->comment('JSON float list; null = keyword search only');
            $table->string('embedding_model', 80)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['legal_source_id', 'position']);
        });

        Schema::create('legal_import_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('type', 30)->comment('file | catalogue | sc_open_data | hc_open_data | update_check | reindex');
            $table->json('params')->nullable();
            $table->string('status', 20)->default('queued')->comment('queued | running | completed | partial | failed');
            $table->unsignedInteger('requested')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('unchanged_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->json('errors')->nullable()->comment('[{item, code}] — never the text');
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_import_runs');
        Schema::dropIfExists('legal_source_chunks');
        Schema::dropIfExists('legal_source_amendments');

        Schema::table('legal_source_sections', function (Blueprint $table) {
            $table->dropColumn(['status', 'effective_from', 'note']);
        });

        Schema::table('legal_sources', function (Blueprint $table) {
            $table->dropIndex(['kind', 'title']);
            $table->dropIndex(['origin', 'external_id']);
            $table->dropIndex(['kind', 'text_status']);
            $table->dropColumn([
                'text_status', 'origin', 'external_id', 'remote_version', 'act_number', 'enacted_on', 'commenced_on', 'status',
                'repealed_on', 'repealed_by', 'status_note', 'case_number', 'bench', 'body', 'license', 'attribution', 'checksum',
                'version', 'fetched_at', 'verified_at', 'indexed_at',
            ]);
        });

        Schema::table('legal_sources', function (Blueprint $table) {
            $table->unique(['kind', 'title']);
        });
    }
};
