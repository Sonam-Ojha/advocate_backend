<?php

/*
| Phase 17 group D (Super Admin): revenue, subscription metrics, feature usage, AI cost, business expenses, profitability, scheduled reports. Required from routes/api/admin.php.
|
| Group D1 (docs/BUSINESS_ANALYTICS.md, docs/AI_COST_MANAGEMENT.md): user growth, engagement, feature usage, AI cost (+ rates),
| profitability, analytics export, business expenses. Every route: `admin:<module>.<action>` + `throttle:admin-api`; exports add
| `admin.reauth`. AI price / infrastructure / threshold writes need `ai.edit`.
*/

use App\Http\Controllers\Api\V1\Admin\Analytics\AiCostController;
use App\Http\Controllers\Api\V1\Admin\Analytics\BusinessAnalyticsController;
use App\Http\Controllers\Api\V1\Admin\Analytics\ExpenseController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware('throttle:admin-api')->group(function () {
    // ── Group D1: growth, engagement, feature usage, AI cost, profitability ──
    Route::prefix('analytics')->name('analytics.')->group(function () {
        Route::get('growth', [BusinessAnalyticsController::class, 'growth'])->middleware('admin:analytics.view')->name('growth');
        Route::get('engagement', [BusinessAnalyticsController::class, 'engagement'])->middleware('admin:analytics.view')->name('engagement');
        Route::get('features', [BusinessAnalyticsController::class, 'features'])->middleware('admin:analytics.view')->name('features');
        Route::get('profitability', [BusinessAnalyticsController::class, 'profitability'])->middleware('admin:analytics.view')->name('profitability');
        Route::get('export', [BusinessAnalyticsController::class, 'export'])->middleware(['admin:analytics.export', 'admin.reauth'])->name('export');

        Route::prefix('ai-cost')->name('ai-cost.')->group(function () {
            Route::get('/', [AiCostController::class, 'report'])->middleware('admin:analytics.view')->name('report');
            Route::get('rates', [AiCostController::class, 'rates'])->middleware('admin:analytics.view')->name('rates');
            Route::post('prices', [AiCostController::class, 'storePrice'])->middleware('admin:ai.edit')->name('prices.store');
            Route::post('prices/{price}/end', [AiCostController::class, 'endPrice'])->whereUuid('price')->middleware('admin:ai.edit')->name('prices.end');
            Route::post('infrastructure', [AiCostController::class, 'storeInfrastructure'])->middleware('admin:ai.edit')->name('infrastructure.store');
            Route::post('infrastructure/{cost}/end', [AiCostController::class, 'endInfrastructure'])->whereUuid('cost')->middleware('admin:ai.edit')->name('infrastructure.end');
            Route::put('settings', [AiCostController::class, 'updateSettings'])->middleware('admin:ai.edit')->name('settings.update');
        });
    });

    // ── Group D1: business expenses (no PATCH / DELETE: corrections are void + replace) ──
    Route::prefix('expenses')->name('expenses.')->group(function () {
        Route::get('/', [ExpenseController::class, 'index'])->middleware('admin:expenses.view')->name('index');
        Route::post('/', [ExpenseController::class, 'store'])->middleware('admin:expenses.edit')->name('store');
        Route::get('summary', [ExpenseController::class, 'summary'])->middleware('admin:expenses.view')->name('summary');
        Route::get('export', [ExpenseController::class, 'export'])->middleware(['admin:expenses.export', 'admin.reauth'])->name('export');
        Route::get('{expense}', [ExpenseController::class, 'show'])->whereUuid('expense')->middleware('admin:expenses.view')->name('show');
        Route::post('{expense}/void', [ExpenseController::class, 'void'])->whereUuid('expense')->middleware('admin:expenses.edit')->name('void');
        Route::post('{expense}/replace', [ExpenseController::class, 'replace'])->whereUuid('expense')->middleware('admin:expenses.edit')->name('replace');
    });

    // ── Group D2 (revenue dashboard, subscription metrics, scheduled reports): add its routes below this line. ──
    // TODO(D2): admin/analytics/revenue…, admin/analytics/subscriptions…, admin/reports… (docs/PHASE_17_PLAN.md D15, D18).
});
