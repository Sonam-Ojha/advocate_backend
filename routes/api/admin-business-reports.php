<?php

/*
| Phase 17 group D2 (Super Admin): revenue dashboard. Required from routes/api/admin.php;
| every route uses `admin:<module>.<action>` + `throttle:admin-api`; exports add `admin.reauth`.
*/

use App\Http\Controllers\Api\V1\Admin\BusinessMetrics\RevenueController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware('throttle:admin-api')->group(function () {
    // ── Revenue dashboard (§17) ──
    Route::prefix('analytics')->name('analytics.')->group(function () {
        Route::get('revenue', [RevenueController::class, 'show'])->middleware('admin:analytics.view')->name('revenue');
        Route::get('revenue/payments', [RevenueController::class, 'payments'])->middleware('admin:payments.view')->name('revenue.payments');
        Route::get('revenue/export', [RevenueController::class, 'export'])->middleware(['admin:analytics.export', 'admin.reauth'])->name('revenue.export');
    });
});
