<?php

namespace Tests\Feature\Phase19\System;

use App\Enums\BackupStatus;
use App\Models\AdminAuditLog;
use App\Models\BackupRun;
use App\Services\System\Backups;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;
use ZipArchive;

/**
 * Phase 19 (docs/PHASE_19_PLAN.md D8, docs/BACKUPS.md): backups of a temporary SQLite database (never the dev database) to a fake
 * disk, verification, retention that keeps rows, MySQL without mysqldump failing honestly, the console endpoints.
 */
class SystemBackupTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase, SystemTestHelpers;

    private string $sourceFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSystem();
        Storage::fake('backups');
        $this->sourceFile = tempnam(sys_get_temp_dir(), 'lw-backup-source-').'.sqlite';
        touch($this->sourceFile);
        config([
            'database.connections.backup_source' => ['driver' => 'sqlite', 'database' => $this->sourceFile, 'prefix' => '', 'foreign_key_constraints' => true],
            'legalworkspace.system.backups.connection' => 'backup_source',
        ]);
        DB::connection('backup_source')->statement('create table matters (id integer primary key, title text)');
        DB::connection('backup_source')->table('matters')->insert([['title' => 'Bail application'], ['title' => 'Writ petition']]);
    }

    protected function tearDown(): void
    {
        DB::purge('backup_source');
        @unlink($this->sourceFile);
        parent::tearDown();
    }

    public function test_a_sqlite_backup_is_a_verified_copy_with_a_checksum(): void
    {
        $runs = app(Backups::class)->runScheduled(force: true);
        $this->assertCount(1, $runs);
        $run = $runs[0];
        $this->assertSame(BackupStatus::Succeeded, $run->status);
        $this->assertSame('sqlite', $run->driver);
        $this->assertStringStartsWith('database/', $run->path);
        Storage::disk('backups')->assertExists($run->path);
        $bytes = Storage::disk('backups')->get($run->path);
        $this->assertSame($run->checksum_sha256, hash('sha256', $bytes));
        $this->assertSame(strlen($bytes), $run->size_bytes);

        $copy = tempnam(sys_get_temp_dir(), 'lw-restore-');
        file_put_contents($copy, $bytes);
        $pdo = new PDO('sqlite:'.$copy);
        $this->assertSame(['Bail application', 'Writ petition'], $pdo->query('select title from matters order by id')->fetchAll(PDO::FETCH_COLUMN));
        $pdo = null;
        @unlink($copy);

        $this->assertSame('ok', app(Backups::class)->verify($run));
        Storage::disk('backups')->put($run->path, 'tampered');
        $this->assertSame('checksum_mismatch', app(Backups::class)->verify($run->refresh()));
        $this->artisan('legalworkspace:backup-verify', ['backup' => $run->uuid])->assertFailed();
    }

    public function test_back_up_now_needs_reauth_never_returns_a_path_and_is_audited(): void
    {
        $admin = $this->systemAdmin();
        $this->asAdmin($admin, reauth: false)->postJson('/api/v1/admin/system/backups')->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->assertSame(0, BackupRun::query()->count());

        $response = $this->asAdmin($admin)->postJson('/api/v1/admin/system/backups', ['reason' => 'Before the upgrade'])->assertStatus(202)
            ->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.type', 'database')->assertJsonPath('data.trigger', 'manual')
            ->assertJsonPath('data.triggered_by.uuid', $admin->uuid);
        $this->assertArrayNotHasKey('path', $response->json('data'));
        $this->assertArrayNotHasKey('disk', $response->json('data'));
        $run = BackupRun::query()->sole();
        $this->assertStringNotContainsString($run->path, $response->getContent());
        $this->assertSame('Before the upgrade', AdminAuditLog::query()->where('action', 'system.backup.requested')->sole()->reason);

        $list = $this->asAdmin($admin)->getJson('/api/v1/admin/system/backups')->assertOk()
            ->assertJsonPath('data.pagination.total', 1)->assertJsonPath('data.last_success.uuid', $run->uuid)
            ->assertJsonPath('data.in_progress', false)->assertJsonPath('data.settings.retention_days', 14);
        $this->assertStringNotContainsString($run->path, $list->getContent());

        $this->asAdmin($admin)->postJson("/api/v1/admin/system/backups/{$run->uuid}/verify")->assertOk()->assertJsonPath('data.verify_result', 'ok');

        // Only one backup at a time.
        BackupRun::query()->create(['status' => BackupStatus::Running, 'type' => 'database', 'trigger' => 'schedule', 'disk' => 'backups']);
        $this->asAdmin($admin)->postJson('/api/v1/admin/system/backups')->assertStatus(409)->assertJsonPath('code', 'backup_in_progress');

        // No download, no restore route exists.
        $this->asAdmin($admin)->getJson("/api/v1/admin/system/backups/{$run->uuid}")->assertNotFound();
        $this->asAdmin($admin)->getJson("/api/v1/admin/system/backups/{$run->uuid}/download")->assertNotFound();
        $this->asAdmin($admin)->postJson("/api/v1/admin/system/backups/{$run->uuid}/restore")->assertNotFound();

        $viewer = $this->adminWith(['system.view']);
        $this->asAdmin($viewer)->postJson('/api/v1/admin/system/backups')->assertForbidden();
    }

    public function test_retention_removes_old_files_and_keeps_every_row(): void
    {
        config(['legalworkspace.system.backups.keep_minimum' => 1]);
        $old = app(Backups::class)->runScheduled(force: true)[0];
        $this->travel(15)->days();
        $new = app(Backups::class)->runScheduled(force: true)[0];
        $this->assertNotNull($old->refresh()->pruned_at);
        Storage::disk('backups')->assertMissing($old->path);
        Storage::disk('backups')->assertExists($new->path);
        $this->assertNull($new->refresh()->pruned_at);
        $this->assertSame(2, BackupRun::query()->count());
        $this->assertSame('missing', app(Backups::class)->verify($old->refresh()));
    }

    public function test_mysql_without_mysqldump_fails_honestly_and_tells_the_system_admins(): void
    {
        $admin = $this->systemAdmin();
        config([
            'database.connections.fake_mysql' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'x', 'username' => 'x', 'password' => 'secret-value'],
            'legalworkspace.system.backups.connection' => 'fake_mysql',
        ]);
        $this->probe->executable = null;

        $run = app(Backups::class)->runScheduled(force: true)[0];
        $this->assertSame(BackupStatus::Failed, $run->status);
        $this->assertSame('mysqldump_unavailable', $run->error_code);
        $this->assertNull($run->path);
        $this->assertContains('exec:mysqldump', $this->probe->calls);
        $this->assertSame(1, $this->notices('system_backup_failed', $admin));

        $this->artisan('legalworkspace:backup')->assertFailed();
    }

    public function test_the_schedule_runs_once_a_day_at_the_configured_hour_and_not_when_off(): void
    {
        $backups = app(Backups::class);
        Carbon::setTestNow(Carbon::parse('2026-12-20 01:30', 'Asia/Kolkata'));
        $this->assertSame([], $backups->runScheduled());
        Carbon::setTestNow(Carbon::parse('2026-12-20 02:05', 'Asia/Kolkata'));
        $this->assertCount(1, $backups->runScheduled());
        Carbon::setTestNow(Carbon::parse('2026-12-20 02:45', 'Asia/Kolkata'));
        $this->assertSame([], $backups->runScheduled());
        $this->assertSame('schedule', BackupRun::query()->sole()->trigger);

        config(['legalworkspace.system.backups.enabled' => false]);
        Carbon::setTestNow(Carbon::parse('2026-12-21 02:05', 'Asia/Kolkata'));
        $this->assertSame([], $backups->runScheduled());
        $this->artisan('legalworkspace:backup --scheduled')->assertSuccessful()->expectsOutput('No backup due.');
        Carbon::setTestNow();
    }

    public function test_a_files_archive_is_made_when_enabled_without_temporary_work(): void
    {
        Storage::fake('documents');
        Storage::disk('documents')->put('org/1/file.pdf', '%PDF-1.4 test');
        Storage::disk('documents')->put('_ocr-work/abc/page-1.png', 'png');
        config(['legalworkspace.system.backups.include_files' => true, 'legalworkspace.system.backups.file_disks' => ['documents']]);

        $runs = app(Backups::class)->runScheduled(force: true);
        $this->assertSame(['database', 'files'], array_map(fn (BackupRun $r) => $r->type, $runs));
        $files = $runs[1];
        $this->assertSame(BackupStatus::Succeeded, $files->status);
        $zipPath = tempnam(sys_get_temp_dir(), 'lw-zip-');
        file_put_contents($zipPath, Storage::disk('backups')->get($files->path));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        @unlink($zipPath);
        $this->assertContains('documents/org/1/file.pdf', $names);
        $this->assertEmpty(array_filter($names, fn ($n) => str_contains($n, '_ocr-work')));
        $this->assertSame('ok', app(Backups::class)->verify($files));
    }
}
