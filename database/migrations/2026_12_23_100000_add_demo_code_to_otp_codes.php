<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Demo mode only: while codes are shown on screen instead of sent by SMS (OtpService::exposesTestCode(),
 * local/testing with the test adapter), the plain code is kept here so it can be looked up in the database.
 * Never filled in production; the pruned rows take it with them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('otp_codes', function (Blueprint $table) {
            $table->string('demo_code', 12)->nullable()->after('code_hash');
        });
    }

    public function down(): void
    {
        Schema::table('otp_codes', function (Blueprint $table) {
            $table->dropColumn('demo_code');
        });
    }
};
