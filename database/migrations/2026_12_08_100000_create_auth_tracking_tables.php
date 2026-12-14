<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Authentication and SMS tracking for Super Admin analytics
 * (docs/SUPER_ADMIN_REQUIREMENTS.md, section 6).
 *
 * Nothing here ever holds an OTP code, a password or a token. Phone numbers
 * and email addresses are stored only as keyed hashes (HMAC with APP_KEY),
 * which can count unique identifiers but cannot be reversed.
 *
 * Portable column types only (SQLite now, MySQL in production).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('type', 40)->comment('App\Enums\AuthEventType');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('method', 20)->nullable()->comment('App\Enums\AuthMethod: password | otp');
            $table->string('channel', 10)->nullable()->comment('App\Enums\AuthChannel: web | app');
            $table->string('portal', 10)->nullable()->comment('user | admin');
            $table->string('otp_purpose', 20)->nullable()->comment('App\Enums\OtpPurpose');
            $table->uuid('otp_tracking_id')->nullable()->comment('Links the events and deliveries of one OTP code');
            $table->string('reason', 40)->nullable()->comment('Why a sign-in or OTP step failed or was refused');
            $table->string('identifier_hash', 64)->nullable()->comment('HMAC of the phone or email entered; never the value itself');
            $table->json('properties')->nullable()->comment('Small structured details, e.g. {"resend":true}; never secrets');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['type', 'occurred_at']);
            $table->index(['user_id', 'type', 'occurred_at']);
            $table->index(['otp_tracking_id']);
            $table->index('occurred_at');
        });

        Schema::create('sms_deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('purpose', 30)->comment('e.g. otp_login, otp_register');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('otp_tracking_id')->nullable();
            $table->string('phone_hash', 64)->comment('HMAC of the phone number; never the number itself');
            $table->string('country_code', 6)->nullable()->comment('Calling code, e.g. +91 (for cost reporting)');
            $table->string('provider', 40)->comment('OTP driver name, e.g. log');
            $table->string('provider_message_id', 100)->nullable();
            $table->string('status', 20)->comment('App\Enums\SmsDeliveryStatus');
            $table->string('error_code', 60)->nullable();
            $table->unsignedSmallInteger('segments')->nullable();
            $table->decimal('cost_amount', 12, 6)->nullable()->comment('Actual cost reported by the provider; null when not reported');
            $table->char('cost_currency', 3)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->index(['provider', 'created_at']);
            $table->index(['status', 'created_at']);
            $table->index(['provider', 'provider_message_id']);
            $table->index('otp_tracking_id');
        });

        Schema::table('otp_codes', function (Blueprint $table) {
            $table->uuid('tracking_id')->nullable()->after('id');
            $table->string('outcome', 20)->nullable()->after('consumed_at')
                ->comment('verified | superseded | attempts_exceeded | expired (set once the code is closed)');
            $table->index(['outcome', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::table('otp_codes', function (Blueprint $table) {
            $table->dropIndex(['outcome', 'expires_at']);
            $table->dropColumn(['tracking_id', 'outcome']);
        });
        Schema::dropIfExists('sms_deliveries');
        Schema::dropIfExists('auth_events');
    }
};
