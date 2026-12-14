<?php

namespace Tests\Feature\Phase19\System;

use App\Enums\BackupStatus;
use App\Models\BackupRun;
use App\Models\ErrorGroup;
use App\Services\System\Backups;
use App\Services\System\ErrorMonitor;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 19 review fixes: backups never pruned to zero (M2), no practice data from database errors (M3). */
class ReviewFixesTest extends TestCase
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
    }

    protected function tearDown(): void
    {
        DB::purge('backup_source');
        @unlink($this->sourceFile);
        parent::tearDown();
    }

    public function test_the_newest_good_backups_are_kept_when_later_runs_fail(): void
    {
        $good = [];
        foreach (range(1, 4) as $ignored) {
            $good[] = app(Backups::class)->runScheduled(force: true)[0];
            $this->travel(1)->days();
        }
        // Backups start failing; a month later retention (14 days) runs after each failure.
        config(['legalworkspace.system.backups.connection' => 'missing_connection']);
        $this->travel(30)->days();
        $failed = app(Backups::class)->runScheduled(force: true)[0];
        $this->assertSame(BackupStatus::Failed, $failed->status);
        app(Backups::class)->prune();

        $this->assertNotNull($good[0]->refresh()->pruned_at, 'the oldest is removed');
        foreach (array_slice($good, 1) as $run) {
            $this->assertNull($run->refresh()->pruned_at);
            Storage::disk('backups')->assertExists($run->path);
        }
        $this->assertSame(5, BackupRun::query()->count());
    }

    public function test_changing_the_retention_needs_the_password_again(): void
    {
        $admin = $this->systemAdmin();
        $this->asAdmin($admin, reauth: false)->putJson('/api/v1/admin/system/settings/backups', ['values' => ['retention_days' => 2], 'reason' => 'Less disk'])
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($admin)->putJson('/api/v1/admin/system/settings/backups', ['values' => ['retention_days' => 2], 'reason' => 'Less disk'])->assertOk();
    }

    public function test_a_database_error_keeps_no_values_from_the_query(): void
    {
        try {
            DB::table('users')->insert(['id' => 1, 'name' => 'Ramesh Kumar v. State of Bihar', 'email' => null]);
            DB::table('users')->insert(['id' => 1, 'name' => 'Ramesh Kumar v. State of Bihar', 'email' => null]);
            $this->fail('expected a database error');
        } catch (QueryException $e) {
            $group = app(ErrorMonitor::class)->capture($e);
        }

        $this->assertNotNull($group);
        $this->assertStringStartsWith('Database error SQLSTATE[', $group->message);
        $this->assertStringNotContainsString('Ramesh', $group->message);
        $this->assertStringContainsString('insert into "users"', $group->message);
        $this->assertSame(1, ErrorGroup::query()->count());
    }
}
