<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 19 group B2 (docs/PHASE_19_PLAN.md D7–D9, docs/SYSTEM_OPERATIONS.md): health check runs, backup runs, error groups and
 * their occurrences. New tables only. No row holds a path, a connection string, a secret, a request body, a user id or an IP.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('health_check_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('status', 20)->comment('App\Enums\HealthStatus (worst check)');
            $table->json('checks')->comment('{name: {status, code, value?}}: codes and numbers only');
            $table->string('trigger', 20)->comment('schedule | manual');
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->json('changes')->nullable()->comment('Checks whose status changed since the previous run');
            $table->timestamp('created_at')->index();
        });

        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('status', 20)->comment('App\Enums\BackupStatus');
            $table->string('type', 20)->comment('database | files');
            $table->string('driver', 20)->nullable()->comment('sqlite | mysql | files');
            $table->string('trigger', 20)->comment('schedule | manual');
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('disk', 40);
            $table->string('path', 500)->nullable()->comment('On the private backups disk; never returned by the API');
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->char('checksum_sha256', 64)->nullable();
            $table->string('error_code', 60)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('verify_result', 30)->nullable()->comment('ok | checksum_mismatch | missing | integrity_failed');
            $table->timestamp('pruned_at')->nullable()->comment('File removed by retention; the row is kept');
            $table->timestamps();
            $table->index(['status', 'finished_at']);
        });

        Schema::create('error_groups', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->char('fingerprint', 64)->unique();
            $table->string('source', 10)->comment('App\Enums\ErrorSource: server | web | app');
            $table->string('exception_class', 190)->nullable();
            $table->string('message', 500)->comment('Cleaned: no emails, numbers, tokens or query strings');
            $table->string('file', 255)->nullable()->comment('Relative to the project, or the first frame of a client stack');
            $table->unsignedInteger('line')->nullable();
            $table->string('route_name', 150)->nullable();
            $table->string('method', 10)->nullable();
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->string('release', 40)->nullable();
            $table->unsignedBigInteger('count')->default(0);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at')->index();
            $table->string('status', 20)->default('open')->comment('App\Enums\ErrorGroupStatus');
            $table->timestamp('status_changed_at')->nullable();
            $table->foreignId('status_changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status_note', 500)->nullable();
            $table->timestamp('regressed_at')->nullable();
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'last_seen_at']);
            $table->index('first_seen_at');
        });

        Schema::create('error_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('error_group_id')->constrained()->cascadeOnDelete();
            $table->timestamp('occurred_at')->index();
            $table->string('route_name', 150)->nullable();
            $table->string('method', 10)->nullable();
            $table->string('role', 20)->nullable()->comment('advocate | client | admin | guest');
            $table->string('platform', 10)->nullable()->comment('server | web | android | ios');
            $table->string('app_version', 40)->nullable();
            $table->index(['error_group_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_occurrences');
        Schema::dropIfExists('error_groups');
        Schema::dropIfExists('backup_runs');
        Schema::dropIfExists('health_check_runs');
    }
};
