<?php

/*
| Phase 16: public, read-only endpoints (published CMS pages). Required from routes/api/v1.php outside the auth group.
| Never return drafts, internal notes or anything account-specific here.
*/

use App\Enums\CmsPageKey;
use App\Http\Controllers\Api\V1\Content\PageController;
use Illuminate\Support\Facades\Route;

Route::prefix('pages')->name('pages.')->middleware('throttle:120,1')->group(function () {
    Route::get('/', [PageController::class, 'index'])->name('index');
    Route::get('{key}', [PageController::class, 'show'])->where('key', implode('|', CmsPageKey::values()))->name('show');
});
