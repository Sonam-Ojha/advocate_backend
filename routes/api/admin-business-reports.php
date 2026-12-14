<?php

/*
| Phase 17 group D2 (Super Admin): revenue dashboard, subscription metrics, scheduled reports. Required from routes/api/admin.php;
| every route uses `admin:<module>.<action>` + `throttle:admin-api`; exports and report downloads add `admin.reauth`.
| Contracts: docs/BUSINESS_ANALYTICS.md ("Revenue and subscription metrics"), docs/SCHEDULED_REPORTS.md.
*/

use App\Http\Controllers\Api\V1\Admin\BusinessMetrics\ReportScheduleController;
use App\Http\Controllers\Api\V1\Admin\BusinessMetrics\RevenueController;
use App\Http\Controllers\Api\V1\Admin\BusinessMetrics\SubscriptionMetricsController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware('throttle:admin-api')->group(function () {
    // ── Revenue dashboard (§17) and subscription metrics (§18) ──
    Route::prefix('analytics')->name('analytics.')->group(function () {
        Route::get('revenue', [RevenueController::class, 'show'])->middleware('admin:analytics.view')->name('revenue');
        Route::get('revenue/payments', [RevenueController::class, 'payments'])->middleware('admin:payments.view')->name('revenue.payments');
        Route::get('revenue/export', [RevenueController::class, 'export'])->middleware(['admin:analytics.export', 'admin.reauth'])->name('revenue.export');
        Route::get('subscription-metrics', [SubscriptionMetricsController::class, 'show'])->middleware('admin:analytics.view')->name('subscription-metrics');
        Route::get('subscription-metrics/export', [SubscriptionMetricsController::class, 'export'])->middleware(['admin:analytics.export', 'admin.reauth'])->name('subscription-metrics.export');
    });

    // ── Scheduled business reports (D18, §23) ──
    Route::prefix('reports')->name('reports.')->group(function () {
        Route::get('types', [ReportScheduleController::class, 'types'])->middleware('admin:reports.view')->name('types');
        Route::get('schedules', [ReportScheduleController::class, 'index'])->middleware('admin:reports.view')->name('schedules.index');
        Route::post('schedules', [ReportScheduleController::class, 'store'])->middleware('admin:reports.edit')->name('schedules.store');
        Route::get('schedules/{schedule}', [ReportScheduleController::class, 'show'])->whereUuid('schedule')->middleware('admin:reports.view')->name('schedules.show');
        Route::patch('schedules/{schedule}', [ReportScheduleController::class, 'update'])->whereUuid('schedule')->middleware('admin:reports.edit')->name('schedules.update');
        Route::delete('schedules/{schedule}', [ReportScheduleController::class, 'destroy'])->whereUuid('schedule')->middleware('admin:reports.edit')->name('schedules.archive');
        Route::post('schedules/{schedule}/run', [ReportScheduleController::class, 'run'])->whereUuid('schedule')->middleware('admin:reports.edit')->name('schedules.run');
        Route::get('runs', [ReportScheduleController::class, 'runs'])->middleware('admin:reports.view')->name('runs.index');
        Route::get('runs/{run}/download', [ReportScheduleController::class, 'download'])->whereUuid('run')->middleware(['admin:reports.view', 'admin.reauth'])->name('runs.download');
    });
});
