<?php

/*
| Phase 16, module group D: legal knowledge workflow, court master data (admin and user side).
| Required from routes/api/admin.php inside the `auth:sanctum` + `active` group. Admin routes: prefix `admin/…`, middleware
| `admin:<permission>` + `throttle:admin-api` (+ `admin.reauth` for sensitive actions). User-side routes keep the usual
| `permission:portal.*.access` checks (and `subscription` / `feature:` where the module needs them).
*/

use App\Http\Controllers\Api\V1\Admin\CourtMasterController;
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

    // ── Court master data (admin-typed or CSV; never fetched from a court website) ──
    Route::prefix('courts/master')->name('courts.master.')->group(function () {
        Route::get('/', [CourtMasterController::class, 'index'])->middleware('admin:courts.view')->name('index');
        Route::get('hierarchy', [CourtMasterController::class, 'hierarchy'])->middleware('admin:courts.view')->name('hierarchy');
        Route::post('/', [CourtMasterController::class, 'store'])->middleware('admin:courts.create')->name('store');
        Route::post('import-previews', [CourtMasterController::class, 'preview'])->middleware('admin:courts.create')->name('previews.store');
        Route::get('import-previews/{preview}', [CourtMasterController::class, 'showPreview'])->whereUuid('preview')->middleware('admin:courts.create')->name('previews.show');
        Route::post('import-previews/{preview}/commit', [CourtMasterController::class, 'commit'])->whereUuid('preview')->middleware(['admin:courts.create', 'admin.reauth'])->name('previews.commit');
        Route::get('{court}', [CourtMasterController::class, 'show'])->whereUuid('court')->middleware('admin:courts.view')->name('show');
        Route::patch('{court}', [CourtMasterController::class, 'update'])->whereUuid('court')->middleware('admin:courts.edit')->name('update');
        Route::post('{court}/status', [CourtMasterController::class, 'status'])->whereUuid('court')->middleware('admin:courts.edit')->name('status');
        Route::delete('{court}', [CourtMasterController::class, 'destroy'])->whereUuid('court')->middleware(['admin:courts.edit', 'admin.reauth'])->name('destroy');
    });
});
