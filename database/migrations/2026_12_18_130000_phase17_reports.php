<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 17 group D2 — scheduled business reports (docs/SCHEDULED_REPORTS.md, docs/PHASE_17_PLAN.md D18).
 *
 * Additive only (MySQL 8 and SQLite). The revenue dashboard and subscription metrics read existing tables (payments, invoices,
 * subscriptions, subscription_events, complimentary_accesses) and need no table of their own; this migration adds one index
 * on `payments.created_at` for the payment attempt counts.
 *
 * `report_runs` is unique per schedule + period, so a period is generated once however often the hourly command or a
 * "run now" asks for it. Period dates are stored as plain `Y-m-d` strings in DATE columns (no casts) so the unique key
 * compares the same values on both databases. Files live on the private reports disk; no public URL exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_schedules', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('name', 120);
            $table->string('type', 30)->comment('App\Enums\ReportType');
            $table->string('frequency', 20)->comment('App\Enums\ReportFrequency');
            $table->json('days_of_week')->nullable()->comment('ISO days 1 (Mon) … 7 (Sun): weekly / custom');
            $table->json('days_of_month')->nullable()->comment('1 … 31 (clamped to the month\'s last day): monthly / custom');
            $table->char('run_time', 5)->default('07:00')->comment('HH:MM in the schedule timezone');
            $table->string('timezone', 64);
            $table->json('recipients')->comment('Admin user uuids; the permission is checked again at delivery');
            $table->string('format', 10)->comment('App\Enums\ReportFormat');
            $table->json('metrics')->nullable()->comment('Column keys of the report type; null = all');
            $table->json('filters')->nullable()->comment('Type options (plan code, days ahead)');
            $table->string('channel', 20)->comment('App\Enums\ReportChannel');
            $table->boolean('active')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamp('next_run_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable()->comment('Archived instead of deleted: its runs stay');
            $table->timestamps();

            $table->index(['active', 'archived_at']);
        });

        Schema::create('report_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('report_schedule_id')->constrained()->restrictOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->string('trigger', 20)->comment('schedule | manual');
            $table->string('status', 20)->comment('App\Enums\ReportRunStatus');
            $table->string('format', 10);
            $table->string('file_path', 255)->nullable()->comment('Path on the private reports disk');
            $table->unsignedBigInteger('file_size')->nullable();
            $table->unsignedInteger('row_count')->nullable();
            $table->string('error_code', 60)->nullable()->comment('Stable code, never a message or a stack trace');
            $table->unsignedSmallInteger('recipients_notified')->default(0);
            $table->unsignedSmallInteger('recipients_skipped')->default(0);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['report_schedule_id', 'period_start', 'period_end']);
            $table->index(['status', 'created_at']);
        });

        if (! $this->hasIndex('payments', 'payments_created_at_index')) {
            Schema::table('payments', fn (Blueprint $table) => $table->index('created_at'));
        }
    }

    public function down(): void
    {
        if ($this->hasIndex('payments', 'payments_created_at_index')) {
            Schema::table('payments', fn (Blueprint $table) => $table->dropIndex(['created_at']));
        }
        Schema::dropIfExists('report_runs');
        Schema::dropIfExists('report_schedules');
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn (array $index) => $index['name'] === $name);
    }
};
