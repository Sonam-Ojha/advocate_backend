<?php

/*
| Phase 17 group D (Super Admin): user growth and engagement. Required from routes/api/admin.php.
| Every route: `admin:<module>.<action>` + `throttle:admin-api`; exports add `admin.reauth`.
*/

use App\Http\Controllers\Api\V1\Admin\Analytics\BusinessAnalyticsController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware('throttle:admin-api')->group(function () {
    // ── Group D1: growth and engagement ──
    Route::prefix('analytics')->name('analytics.')->group(function () {
        Route::get('growth', [BusinessAnalyticsController::class, 'growth'])->middleware('admin:analytics.view')->name('growth');
        Route::get('engagement', [BusinessAnalyticsController::class, 'engagement'])->middleware('admin:analytics.view')->name('engagement');
        Route::get('export', [BusinessAnalyticsController::class, 'export'])->middleware(['admin:analytics.export', 'admin.reauth'])->name('export');
    });
});
