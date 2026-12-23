<?php

/*
| Phase 16, module group D: legal knowledge workflow (admin side).
| Required from routes/api/admin.php inside the `auth:sanctum` + `active` group. Admin routes: prefix `admin/…`, middleware
| `admin:<permission>` + `throttle:admin-api` (+ `admin.reauth` for sensitive actions). User-side routes keep the usual
| `permission:portal.*.access` checks (and `subscription` / `feature:` where the module needs them).
*/

use App\Http\Controllers\Api\V1\Admin\LegalWorkflowController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware('throttle:admin-api')->group(function () {
    // ── Legal library workflow (the library routes themselves are in v1.php under admin/ai/library) ──
    Route::prefix('ai/library')->name('ai.library.')->group(function () {
        Route::get('categories', [LegalWorkflowController::class, 'categories'])->middleware('admin:legal.view')->name('categories');
        Route::post('import-previews', [LegalWorkflowController::class, 'preview'])->middleware('admin:legal.create')->name('previews.store');
        Route::get('import-previews/{preview}', [LegalWorkflowController::class, 'showPreview'])->whereUuid('preview')->middleware('admin:legal.create')->name('previews.show');
        Route::post('import-previews/{preview}/commit', [LegalWorkflowController::class, 'commit'])->whereUuid('preview')->middleware(['admin:legal.create', 'admin.reauth'])->name('previews.commit');
        Route::patch('{source}/details', [LegalWorkflowController::class, 'details'])->whereUuid('source')->middleware('admin:legal.edit')->name('details');
        Route::post('{source}/publish', [LegalWorkflowController::class, 'publish'])->whereUuid('source')->middleware('admin:legal.approve')->name('publish');
        Route::post('{source}/archive', [LegalWorkflowController::class, 'archive'])->whereUuid('source')->middleware('admin:legal.approve')->name('archive');
    });
});
