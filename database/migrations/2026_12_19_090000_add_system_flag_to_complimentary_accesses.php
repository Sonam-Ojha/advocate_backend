<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner decision 2026-12-13 (KNOWN_ISSUES #184): no admin grants access to their own account. When the Owner Admin also
 * practises as an advocate, their access can be a **system entitlement**: a complimentary row made only on the server
 * (`legalworkspace:owner-entitlement`), never through the console. Additive: existing rows stay `false`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('complimentary_accesses', function (Blueprint $table) {
            $table->boolean('system')->default(false)->after('subscription_plan_id')
                ->comment('Made on the server (owner-entitlement command); the console cannot change it');
        });
    }

    public function down(): void
    {
        Schema::table('complimentary_accesses', function (Blueprint $table) {
            $table->dropColumn('system');
        });
    }
};
