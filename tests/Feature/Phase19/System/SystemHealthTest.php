<?php

namespace Tests\Feature\Phase19\System;

use App\Enums\BackupStatus;
use App\Models\AdminAuditLog;
use App\Models\BackupRun;
use App\Models\ErrorGroup;
use App\Models\HealthCheckRun;
use App\Models\PlatformAdmin;
use App\Services\System\SystemHealth;
use App\Services\System\SystemHeartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 19 (docs/PHASE_19_PLAN.md D7): health checks, runs, state-change alerts and recoveries, the console endpoints. */
class SystemHealthTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase, SystemTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSystem();
        config(['queue.default' => 'database', 'broadcasting.default' => 'reverb', 'reverb.servers.reverb.port' => 6001]);
        config(['legalworkspace.system.backups.enabled' => false]);
        app(SystemHeartbeat::class)->beat();
    }

    public function test_every_check_answers_with_a_status_and_a_code_and_never_a_secret(): void
    {
        $checks = app(SystemHealth::class)->checks();
        $this->assertSame(SystemHealth::CHECKS, array_keys($checks));
        $this->assertSame('ok', $checks['database']['status']);
        $this->assertSame('ok', $checks['cache']['status']);
        $this->assertSame(['status' => 'not_configured', 'code' => 'not_used'], $checks['redis']);
        $this->assertSame('ok', $checks['queue']['status']);
        $this->assertSame('heartbeat_recent', $checks['scheduler']['code']);
        $this->assertSame(['status' => 'ok', 'code' => 'free_space', 'value' => 50.0], $checks['disk']);
        $this->assertSame(['status' => 'ok', 'code' => 'listening'], $checks['realtime']);
        $this->assertSame(['status' => 'not_configured', 'code' => 'development_only'], $checks['mail']);
        $this->assertSame(['status' => 'not_configured', 'code' => 'disabled'], $checks['backups']);
        $this->assertSame('ok', $checks['errors']['status']);
        $this->assertContains('port:6001', $this->probe->calls);

        $json = json_encode($checks);
        $this->assertStringNotContainsString(storage_path(), (string) $json);
        $this->assertStringNotContainsString('127.0.0.1', (string) $json);
    }

    public function test_problems_are_found(): void
    {
        $this->probe->disk = ['free' => 3, 'total' => 100];
        $this->probe->port = false;
        $this->probe->redis = false;
        config(['cache.default' => 'array', 'session.driver' => 'redis']);
        DB::table('failed_jobs')->insert(['uuid' => 'a', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);
        config(['legalworkspace.system.backups.enabled' => true]);
        ErrorGroup::query()->create(['fingerprint' => str_repeat('a', 64), 'source' => 'server', 'message' => 'Boom', 'count' => 1,
            'first_seen_at' => now(), 'last_seen_at' => now(), 'status' => 'open']);
        $this->travel(20)->minutes();

        $checks = app(SystemHealth::class)->checks();
        $this->assertSame(['status' => 'critical', 'code' => 'low_space', 'value' => 3.0], $checks['disk']);
        $this->assertSame(['status' => 'warning', 'code' => 'unreachable'], $checks['realtime']);
        $this->assertSame(['status' => 'critical', 'code' => 'unreachable'], $checks['redis']);
        $this->assertSame(['status' => 'warning', 'code' => 'failed_jobs', 'value' => 1], $checks['queue']);
        $this->assertSame(['status' => 'critical', 'code' => 'heartbeat_late', 'value' => 20], $checks['scheduler']);
        $this->assertSame(['status' => 'warning', 'code' => 'no_backup_yet'], $checks['backups']);
        $this->assertSame(['status' => 'warning', 'code' => 'new_errors', 'value' => 1], $checks['errors']);

        BackupRun::query()->create(['status' => BackupStatus::Succeeded, 'type' => 'database', 'trigger' => 'schedule', 'disk' => 'backups', 'finished_at' => now()->subHours(30)]);
        $this->assertSame(['status' => 'warning', 'code' => 'backup_old', 'value' => 30], app(SystemHealth::class)->checks()['backups']);
    }

    public function test_a_state_change_alerts_the_system_admins_once_and_recovery_is_announced(): void
    {
        $admin = $this->systemAdmin();
        $viewer = $this->adminWith(['system.view']);
        $other = $this->adminWith(['app_control.view']);
        $owner = PlatformAdmin::query()->where('owner_slot', 1)->first()->user;
        $advocate = $this->practiceOwner();
        $health = app(SystemHealth::class);

        $first = $health->run();
        $this->assertSame('ok', $first->status->value);
        $this->assertSame(0, $this->notices('system_health_alert'));

        $this->probe->disk = ['free' => 10, 'total' => 100];
        $second = $health->run();
        $this->assertSame('warning', $second->status->value);
        $this->assertSame(['disk' => ['from' => 'ok', 'to' => 'warning']], $second->changes);
        $this->assertSame(1, $this->notices('system_health_alert', $admin));
        $this->assertSame(1, $this->notices('system_health_alert', $viewer));
        $this->assertSame(1, $this->notices('system_health_alert', $owner));
        $this->assertSame(0, $this->notices('system_health_alert', $other));
        $this->assertSame(0, $this->notices('system_health_alert', $advocate));

        // Same state again: no new alert.
        $health->run();
        $this->assertSame(3, $this->notices('system_health_alert'));

        // Worse: critical is a new alert.
        $this->probe->disk = ['free' => 1, 'total' => 100];
        $health->run();
        $this->assertSame(6, $this->notices('system_health_alert'));

        // Recovery.
        $this->probe->disk = ['free' => 80, 'total' => 100];
        $recovered = $health->run();
        $this->assertSame(['disk' => ['from' => 'critical', 'to' => 'ok']], $recovered->changes);
        $this->assertSame(1, $this->notices('system_health_recovered', $admin));
        $this->assertSame(5, HealthCheckRun::query()->count());
    }

    public function test_console_shows_the_latest_run_and_runs_on_demand_with_an_audit_entry(): void
    {
        $this->asAdmin($this->systemAdmin());
        $this->getJson('/api/v1/admin/system/health')->assertOk()->assertJsonPath('data.latest', null)
            ->assertJsonPath('data.checks', SystemHealth::CHECKS);

        $response = $this->postJson('/api/v1/admin/system/health/run')->assertOk()
            ->assertJsonPath('data.latest.status', 'ok')->assertJsonPath('data.latest.trigger', 'manual')
            ->assertJsonPath('data.latest.checks.database.status', 'ok');
        $this->assertCount(1, $response->json('data.history'));
        $this->assertNotNull($response->json('data.heartbeat_at'));
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'system.health.run')->count());

        $viewer = $this->adminWith(['system.view']);
        $this->asAdmin($viewer)->getJson('/api/v1/admin/system/health')->assertOk();
        $this->asAdmin($viewer)->postJson('/api/v1/admin/system/health/run')->assertForbidden();
    }

    public function test_commands_beat_check_and_prune(): void
    {
        Carbon::setTestNow(now()->subMinutes(10));
        $this->artisan('legalworkspace:heartbeat')->assertSuccessful();
        Carbon::setTestNow();
        $this->assertSame('heartbeat_late', app(SystemHealth::class)->checks()['scheduler']['code']);
        $this->artisan('legalworkspace:heartbeat')->assertSuccessful();
        $this->artisan('legalworkspace:health-check')->assertSuccessful();
        $this->assertSame('schedule', HealthCheckRun::query()->sole()->trigger);

        $this->travel(31)->days();
        $this->artisan('legalworkspace:health-check')->assertSuccessful();
        $this->artisan('legalworkspace:prune-system-records')->assertSuccessful();
        $this->assertSame(1, HealthCheckRun::query()->count());
    }
}
