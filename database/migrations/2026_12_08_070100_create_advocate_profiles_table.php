<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Professional details of an advocate. Verification is optional: advocates
 * register directly and start as "unverified".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advocate_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('enrollment_number', 50)->nullable();
            $table->string('bar_council', 120)->nullable();
            $table->string('verification_status', 20)->default('unverified');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advocate_profiles');
    }
};
