<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 15 (D11): indexes for lookups the dashboards and the universal search run on every
 * request. MySQL already indexes a foreign key column on its own; SQLite does not, so these were
 * full table scans there. Indexes only; no data or column changes.
 *
 *  - clients (user_id, archived_at): the client portal scope (ClientPortalAccess: the client
 *    records linked to an account that are not archived), used by the client dashboard, every
 *    client list and the client's search.
 *  - conversations (case_id): case threads of the cases a person may open (the messages widget
 *    and chat search keep a case thread only while its case is still in scope).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('clients', ['user_id', 'archived_at'])) {
            Schema::table('clients', fn (Blueprint $table) => $table->index(['user_id', 'archived_at']));
        }
        if (! Schema::hasIndex('conversations', ['case_id'])) {
            Schema::table('conversations', fn (Blueprint $table) => $table->index('case_id'));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('clients', 'clients_user_id_archived_at_index')) {
            Schema::table('clients', fn (Blueprint $table) => $table->dropIndex(['user_id', 'archived_at']));
        }
        if (Schema::hasIndex('conversations', 'conversations_case_id_index')) {
            Schema::table('conversations', fn (Blueprint $table) => $table->dropIndex(['case_id']));
        }
    }
};
