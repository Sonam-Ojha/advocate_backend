<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Phase 07: hearings (with outcome and adjournment history), advocate
     * tasks, hearing reminders and the notification delivery architecture.
     *
     * cases.next_hearing_date stays as a cache of the earliest scheduled
     * hearing (App\Services\Hearings\HearingSchedule::syncCase()); existing
     * dates are copied into `hearings` below. Status / type columns are
     * VARCHAR backed by App\Enums. Works on SQLite and MySQL 8.
     */
    public function up(): void
    {
        Schema::create('hearings', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('case_id')->constrained('cases')->cascadeOnDelete();
            $table->date('hearing_date');
            $table->time('hearing_time')->nullable()->comment('Local time in the practice timezone');
            $table->string('court_name', 200)->nullable();
            $table->string('courtroom', 100)->nullable();
            $table->string('judge_name', 150)->nullable();
            $table->string('purpose', 200)->nullable();
            $table->text('notes')->nullable()->comment('Advocate-only preparation notes');
            $table->string('status', 20)->default('scheduled')->comment('App\Enums\HearingStatus');
            $table->text('outcome')->nullable()->comment('What happened (client-visible)');
            $table->string('adjournment_reason', 300)->nullable();
            $table->foreignId('previous_hearing_id')->nullable()->constrained('hearings')->nullOnDelete()
                ->comment('The hearing this one was adjourned or continued from');
            $table->timestamp('outcome_recorded_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'hearing_date', 'status']);
            $table->index(['case_id', 'hearing_date']);
            $table->index(['status', 'hearing_date']);
        });

        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('case_id')->nullable()->constrained('cases')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->string('priority', 20)->default('normal')->comment('App\Enums\TaskPriority');
            $table->string('status', 20)->default('open')->comment('App\Enums\TaskStatus');
            $table->date('due_date')->nullable();
            $table->time('due_time')->nullable()->comment('Local time in the practice timezone');
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'status', 'due_date']);
            $table->index(['assigned_to', 'status', 'due_date']);
            $table->index(['created_by', 'status']);
            $table->index(['case_id', 'status']);
        });

        // Reminder timings per practice. No row = the defaults in config('legalworkspace.reminders').
        Schema::create('reminder_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('advocate_days')->comment('Days before a hearing, e.g. [4,3]');
            $table->json('client_days')->comment('Days before a hearing, e.g. [2,1]');
            $table->string('send_time', 5)->comment('HH:MM in the practice timezone');
            $table->boolean('client_reminders')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('hearing_reminders', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('hearing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete()->comment('Recipient');
            $table->string('audience', 20)->comment('advocate | client');
            $table->unsignedSmallInteger('days_before');
            $table->date('hearing_date')->comment('The hearing date this reminder was planned for');
            $table->timestamp('remind_at')->comment('UTC');
            $table->string('status', 20)->default('pending')->comment('App\Enums\ReminderStatus');
            // hearing + recipient + hearing date + days before: one reminder at most, ever.
            $table->string('dedupe_key', 120)->unique();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('skip_reason', 40)->nullable();
            $table->timestamps();

            $table->index(['status', 'remind_at']);
            $table->index(['hearing_id', 'status']);
            $table->index(['user_id', 'remind_at']);
        });

        // Per-user channel choices per category. No row = config('legalworkspace.notifications.defaults').
        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('category', 40)->comment('App\Enums\NotificationCategory');
            $table->string('channel', 20)->comment('App\Enums\NotificationChannel');
            $table->boolean('enabled');
            $table->timestamps();

            $table->unique(['user_id', 'category', 'channel']);
        });

        // One row per message handed to a channel. Never stores the text, address or token.
        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete()->comment('Recipient');
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('hearing_reminder_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category', 40);
            $table->string('kind', 80)->comment('lang notifications.<kind>');
            $table->json('params')->nullable()->comment('Replacement parameters for the translated title');
            $table->string('channel', 20);
            $table->string('provider', 40);
            $table->string('status', 20)->comment('App\Enums\DeliveryStatus');
            $table->string('error_code', 60)->nullable();
            $table->string('provider_message_id', 120)->nullable();
            // event + recipient + channel: a channel never gets the same message twice.
            $table->string('dedupe_key', 160)->unique();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['channel', 'status']);
            $table->index(['provider', 'provider_message_id']);
        });

        Schema::create('push_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token', 255)->unique()->comment('Expo / FCM device token');
            $table->string('platform', 20)->comment('ios | android');
            $table->string('device_name', 100)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });

        $this->copyCaseHearingDates();
    }

    /** Every existing case hearing date becomes a scheduled hearing (court from the case). */
    private function copyCaseHearingDates(): void
    {
        $now = Carbon::now();
        DB::table('cases')
            ->whereNotNull('next_hearing_date')
            ->orderBy('id')
            ->select(['id', 'organization_id', 'advocate_id', 'next_hearing_date', 'court_name', 'judge_name'])
            ->chunk(500, function ($cases) use ($now) {
                DB::table('hearings')->insert($cases->map(fn ($case) => [
                    'uuid' => (string) Str::uuid(),
                    'organization_id' => $case->organization_id,
                    'case_id' => $case->id,
                    'hearing_date' => substr((string) $case->next_hearing_date, 0, 10),
                    'court_name' => $case->court_name,
                    'judge_name' => $case->judge_name,
                    'status' => 'scheduled',
                    'created_by' => $case->advocate_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_tokens');
        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('hearing_reminders');
        Schema::dropIfExists('reminder_settings');
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('hearings');
    }
};
