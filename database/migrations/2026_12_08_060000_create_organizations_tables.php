<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Organizations are the tenant boundary. Every advocate works inside one:
     * a solo advocate gets an "individual_practice" organization on sign-up;
     * firms and chambers can hold many members. All practice data (clients,
     * cases, hearings, documents, invoices) will carry organization_id.
     */
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('type', 30)->default('individual_practice')->comment('App\Enums\OrganizationType');
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('email')->nullable();
            $table->string('phone', 20)->nullable();
            $table->char('country_code', 2)->default('IN');
            $table->string('timezone', 64)->default('Asia/Kolkata');
            $table->string('default_locale', 10)->default('en');
            $table->string('status', 20)->default('active')->index()->comment('App\Enums\OrganizationStatus');
            $table->json('settings')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('organization_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 30)->default('advocate')->comment('App\Enums\MembershipRole');
            $table->string('status', 20)->default('active')->comment('App\Enums\MembershipStatus');
            $table->timestamp('joined_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_user');
        Schema::dropIfExists('organizations');
    }
};
