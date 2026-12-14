<?php

/*
| Phase 19: system operations: health, backups, errors, storage, rate and upload limits (docs/PHASE_19_PLAN.md). Required from routes/api/admin.php inside the `auth:sanctum` + `active` group. Admin routes: prefix `admin/…`, `admin:<permission>` + `throttle:admin-api` (+ `admin.reauth` for sensitive actions).
*/

use App\Http\Controllers\Api\V1\Admin\System\SystemBackupController;
use App\Http\Controllers\Api\V1\Admin\System\SystemErrorController;
use App\Http\Controllers\Api\V1\Admin\System\SystemHealthController;
use App\Http\Controllers\Api\V1\Admin\System\SystemSettingsController;
use App\Http\Controllers\Api\V1\Admin\System\SystemStorageController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/system')->name('admin.system.')->middleware('throttle:admin-api')->group(function () {
    // D7: health.
    Route::get('health', [SystemHealthController::class, 'index'])->middleware('admin:system.view')->name('health.index');
    Route::post('health/run', [SystemHealthController::class, 'run'])->middleware('admin:system.edit')->name('health.run');

    // D8: backups ("back up now" needs re-authentication; no download, no restore).
    Route::get('backups', [SystemBackupController::class, 'index'])->middleware('admin:system.view')->name('backups.index');
    Route::post('backups', [SystemBackupController::class, 'store'])->middleware(['admin:system.edit', 'admin.reauth'])->name('backups.store');
    Route::post('backups/{backup}/verify', [SystemBackupController::class, 'verify'])->whereUuid('backup')
        ->middleware('admin:system.edit')->name('backups.verify');

    // D9: errors.
    Route::get('errors', [SystemErrorController::class, 'index'])->middleware('admin:system.view')->name('errors.index');
    Route::get('errors/{error}', [SystemErrorController::class, 'show'])->whereUuid('error')->middleware('admin:system.view')->name('errors.show');
    Route::post('errors/{error}/status', [SystemErrorController::class, 'status'])->whereUuid('error')
        ->middleware('admin:system.edit')->name('errors.status');

    // D10: storage (the scan only reports).
    Route::get('storage', [SystemStorageController::class, 'index'])->middleware('admin:system.view')->name('storage.index');
    Route::post('storage/scan', [SystemStorageController::class, 'scan'])->middleware('admin:system.edit')->name('storage.scan');

    // D5, D6, D8: rate limits, upload limits, security thresholds, backup schedule (critical values need re-auth, checked in the controller).
    Route::get('settings/{group}', [SystemSettingsController::class, 'show'])->where('group', '[a-z_]+')
        ->middleware('admin:system.view')->name('settings.show');
    Route::put('settings/{group}', [SystemSettingsController::class, 'update'])->where('group', '[a-z_]+')
        ->middleware('admin:system.edit')->name('settings.update');
});
