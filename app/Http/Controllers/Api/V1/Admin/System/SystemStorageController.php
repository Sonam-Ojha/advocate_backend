<?php

namespace App\Http\Controllers\Api\V1\Admin\System;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminAudit;
use App\Services\System\StorageReport;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

/** Storage in the console (Phase 19, D10): space, totals by area, largest practices (name, counts, bytes) and a report-only scan. */
class SystemStorageController extends Controller
{
    public function __construct(private readonly StorageReport $storage, private readonly AdminAudit $audit) {}

    /** GET /api/v1/admin/system/storage */
    public function index(): JsonResponse
    {
        return ApiResponse::success($this->storage->overview());
    }

    /** POST /api/v1/admin/system/storage/scan — reports orphans and missing files; deletes nothing. */
    public function scan(): JsonResponse
    {
        $result = $this->storage->scan();
        $this->audit->record('system.storage.scanned', 'system', ['type' => 'storage_scan', 'uuid' => null],
            after: ['orphans' => $result['orphans'], 'missing' => $result['missing']]);

        return ApiResponse::success($result, __('system.storage_scanned'));
    }
}
