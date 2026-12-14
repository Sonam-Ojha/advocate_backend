<?php

namespace App\Console\Commands;

use App\Services\System\StorageReport;
use Illuminate\Console\Command;

/** Phase 19 (D10): compares the private disks with their records and reports orphans and missing files. Deletes nothing. */
class SystemStorageScan extends Command
{
    protected $signature = 'legalworkspace:storage-scan';

    protected $description = 'Report files without a record (orphans) and records without a file; nothing is deleted';

    public function handle(StorageReport $storage): int
    {
        $result = $storage->scan();
        $rows = [];
        foreach ($result['disks'] as $disk => $r) {
            $rows[] = [$disk, $r['files'], $r['orphans'], $r['orphan_bytes'], $r['missing'], $r['error'] ?? ''];
        }
        $this->table(['Disk', 'Files', 'Orphans', 'Orphan bytes', 'Missing', 'Error'], $rows);
        $this->line('Nothing was deleted.');

        return self::SUCCESS;
    }
}
