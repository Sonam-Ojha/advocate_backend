<?php

namespace Tests\Feature\Phase19\System;

use App\Models\AdminAuditLog;
use App\Models\DocumentVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 19 (docs/PHASE_19_PLAN.md D10): storage totals from the database, largest practices, a scan that only reports. */
class StorageTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, DocumentTestHelpers, PracticeTestHelpers, RefreshDatabase, SystemTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSystem();
        $this->setUpDocuments();
        foreach (['verification', 'support', 'reports', 'backups'] as $disk) {
            Storage::fake($disk);
        }
    }

    public function test_totals_by_area_largest_practices_and_volume_figures(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $this->uploadOne($this->bearer($advocate), $case);
        $this->uploadOne($this->bearer($advocate), $case);
        $bytes = (int) DocumentVersion::query()->sum('size_bytes');

        $this->asAdmin($this->adminWith(['system.view']));
        $data = $this->getJson('/api/v1/admin/system/storage')->assertOk()->json('data');
        $this->assertSame(['files' => 2, 'bytes' => $bytes], $data['areas']['documents']);
        $this->assertSame(['files' => 0, 'bytes' => 0], $data['areas']['chat_files']);
        $this->assertSame(['files' => 0, 'bytes' => 0], $data['areas']['backups']);
        $this->assertSame($bytes, $data['total_bytes']);
        $this->assertSame([['name' => $this->practiceOf($advocate)->name, 'documents' => 2, 'versions' => 2, 'bytes' => $bytes]], $data['largest_practices']);
        $this->assertSame(['total_bytes' => 100 * 1024 ** 3, 'free_bytes' => 50 * 1024 ** 3, 'used_bytes' => 50 * 1024 ** 3, 'free_percent' => 50], $data['volume']);
        $this->assertSame(4096, $data['logs_bytes']);
        $this->assertSame(25, $data['upload_limits']['documents']);
        $this->assertNull($data['last_scan']);
        $this->assertStringNotContainsString('documents/', json_encode($data['largest_practices']));
    }

    public function test_the_scan_reports_orphans_and_missing_files_and_deletes_nothing(): void
    {
        $advocate = $this->practiceOwner();
        $this->uploadOne($this->bearer($advocate), $this->caseOf($advocate));
        Storage::disk('documents')->put('stray/left-behind.pdf', str_repeat('x', 1000));
        Storage::disk('documents')->put('_ocr-work/abc/page-1.png', 'temporary');
        $missing = $this->uploadOne($this->bearer($advocate), $this->caseOf($advocate));
        $version = DocumentVersion::query()->latest('id')->first();
        Storage::disk('documents')->delete($version->path);
        $this->assertNotNull($missing);

        $admin = $this->systemAdmin();
        $this->asAdmin($admin);
        $result = $this->postJson('/api/v1/admin/system/storage/scan')->assertOk()->json('data');
        $this->assertSame(['files' => 2, 'orphans' => 1, 'orphan_bytes' => 1000, 'missing' => 1], $result['disks']['documents']);
        $this->assertSame(1, $result['orphans']);
        $this->assertSame(1, $result['missing']);
        Storage::disk('documents')->assertExists('stray/left-behind.pdf');
        Storage::disk('documents')->assertExists('_ocr-work/abc/page-1.png');
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'system.storage.scanned')->count());

        $this->getJson('/api/v1/admin/system/storage')->assertOk()->assertJsonPath('data.last_scan.orphans', 1);
        $this->artisan('legalworkspace:storage-scan')->assertSuccessful()->expectsOutput('Nothing was deleted.');
        Storage::disk('documents')->assertExists('stray/left-behind.pdf');

        $viewer = $this->adminWith(['system.view']);
        $this->asAdmin($viewer)->postJson('/api/v1/admin/system/storage/scan')->assertForbidden();
    }
}
