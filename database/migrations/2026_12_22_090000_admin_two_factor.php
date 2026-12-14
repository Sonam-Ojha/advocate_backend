<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 19 (docs/PHASE_19_PLAN.md D1, D2): two-factor authentication for every console admin. The TOTP secret is stored
 * encrypted (model cast), recovery codes only as SHA-256 hashes, the last used time step against replay, and the number of
 * wrong codes in a row (five raise a security alert). Additive: new nullable columns, nothing else changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_admins', function (Blueprint $table) {
            $table->text('two_factor_secret')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->unsignedBigInteger('two_factor_last_step')->nullable();
            $table->unsignedSmallInteger('two_factor_failures')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('platform_admins', function (Blueprint $table) {
            $table->dropColumn(['two_factor_secret', 'two_factor_confirmed_at', 'two_factor_recovery_codes', 'two_factor_last_step', 'two_factor_failures']);
        });
    }
};
