<?php

namespace Tests\Feature\Phase19\System;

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
}
