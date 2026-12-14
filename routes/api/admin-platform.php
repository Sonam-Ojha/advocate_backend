<?php

/*
| Phase 16, module group B: feature control, complimentary access list, AI usage and provider additions (admin and user side).
| Required from routes/api/admin.php inside the `auth:sanctum` + `active` group. Admin routes: prefix `admin/…`, middleware
| `admin:<permission>` + `throttle:admin-api` (+ `admin.reauth` for sensitive actions). User-side routes keep the usual
| `permission:portal.*.access` checks (and `subscription` / `feature:` where the module needs them).
| Contracts: docs/FEATURE_CONTROL.md, docs/COMPLIMENTARY_ACCESS.md, docs/AI_MANAGEMENT.md.
*/

use App\Enums\Permission;
use App\Http\Controllers\Api\V1\Admin\Platform\AiManagementController;
use App\Http\Controllers\Api\V1\Admin\Platform\ComplimentaryListController;
use App\Http\Controllers\Api\V1\Admin\Platform\FeatureControlController;
use App\Http\Controllers\Api\V1\Ai\AiUsageStatusController;
use Illuminate\Support\Facades\Route;

// ── An advocate's own AI usage and what is left (web and app) ──
Route::middleware(['permission:'.Permission::UseAiAssistant->value, 'subscription'])
    ->get('ai/usage', [AiUsageStatusController::class, 'show'])->name('ai.usage');

Route::prefix('admin')->name('admin.')->middleware('throttle:admin-api')->group(function () {
    // Feature control (D5). Static paths before {feature}.
    Route::prefix('features')->name('features.')->group(function () {
        Route::get('/', [FeatureControlController::class, 'index'])->middleware('admin:features.view')->name('index');
        Route::get('history', [FeatureControlController::class, 'history'])->middleware('admin:features.view')->name('history');
        Route::get('preview', [FeatureControlController::class, 'preview'])->middleware('admin:features.view')->name('preview');
        Route::delete('overrides/{override}', [FeatureControlController::class, 'destroyOverride'])->whereUuid('override')
            ->middleware(['admin:features.edit', 'admin.reauth'])->name('overrides.destroy');
        Route::patch('{feature}', [FeatureControlController::class, 'update'])->where('feature', '[a-z_]+')
            ->middleware(['admin:features.edit', 'admin.reauth'])->name('update');
        Route::get('{feature}/overrides', [FeatureControlController::class, 'overrides'])->where('feature', '[a-z_]+')
            ->middleware('admin:features.view')->name('overrides.index');
        Route::post('{feature}/overrides', [FeatureControlController::class, 'storeOverride'])->where('feature', '[a-z_]+')
            ->middleware(['admin:features.edit', 'admin.reauth'])->name('overrides.store');
    });

    // Complimentary access list (grant / change / revoke / reactivate: admin/billing/subscribers/{user}/complimentary).
    Route::get('complimentary', [ComplimentaryListController::class, 'index'])->middleware('admin:complimentary.view')->name('complimentary.index');
    Route::get('complimentary/stats', [ComplimentaryListController::class, 'stats'])->middleware('admin:complimentary.view')->name('complimentary.stats');

    // AI management additions (providers, settings, usage report, per-user limits: routes/api/v1.php, Phase 09).
    Route::prefix('ai')->name('ai.')->group(function () {
        Route::get('health', [AiManagementController::class, 'health'])->middleware('admin:ai.view')->name('health');
        Route::get('complimentary-limits', [AiManagementController::class, 'complimentaryLimits'])->middleware('admin:ai.view')->name('complimentary-limits.show');
        Route::put('complimentary-limits', [AiManagementController::class, 'updateComplimentaryLimits'])
            ->middleware(['admin:ai.edit', 'admin.reauth'])->name('complimentary-limits.update');
        Route::get('users/{user}/usage', [AiManagementController::class, 'userUsage'])->whereUuid('user')->middleware('admin:ai.view')->name('users.usage');
        Route::post('users/{user}/adjustments', [AiManagementController::class, 'storeAdjustment'])->whereUuid('user')
            ->middleware('admin:ai.edit')->name('users.adjustments.store');
        Route::post('adjustments/{adjustment}/cancel', [AiManagementController::class, 'cancelAdjustment'])->whereUuid('adjustment')
            ->middleware('admin:ai.edit')->name('adjustments.cancel');
    });
});
