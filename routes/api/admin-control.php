<?php

/*
| Phase 18: remote configuration and platform control (docs/PHASE_18_PLAN.md). Required from routes/api/admin.php inside the
| `auth:sanctum` + `active` group. Admin routes: prefix `admin/…`, `admin:<permission>` + `throttle:admin-api` (+ `admin.reauth`
| for sensitive actions; app settings check re-authentication per value in the controller). User-side routes keep the usual
| portal permission checks.
*/

use App\Enums\Permission;
use App\Http\Controllers\Api\V1\Admin\Control\AppSettingsController;
use App\Http\Controllers\Api\V1\Admin\Control\CampaignAdminController;
use App\Http\Controllers\Api\V1\Admin\Control\FeatureBoardAdminController;
use App\Http\Controllers\Api\V1\Admin\Control\FeatureMatrixController;
use App\Http\Controllers\Api\V1\Admin\Control\IntegrationAdminController;
use App\Http\Controllers\Api\V1\Platform\FeatureBoardController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware('throttle:admin-api')->group(function () {
    // App control (D3–D6).
    Route::get('app-settings', [AppSettingsController::class, 'index'])->middleware('admin:app_control.view')->name('app-settings.index');
    Route::put('app-settings/{group}', [AppSettingsController::class, 'update'])->where('group', '[a-z]+')
        ->middleware('admin:app_control.edit')->name('app-settings.update');

    // Feature board (D7) and the plan x feature view (D8).
    Route::prefix('feature-board')->name('feature-board.')->controller(FeatureBoardAdminController::class)->group(function () {
        Route::get('/', 'index')->middleware('admin:feature_board.view')->name('index');
        Route::post('/', 'store')->middleware('admin:feature_board.edit')->name('store');
        Route::get('{item}', 'show')->whereUuid('item')->middleware('admin:feature_board.view')->name('show');
        Route::patch('{item}', 'update')->whereUuid('item')->middleware('admin:feature_board.edit')->name('update');
        Route::post('{item}/status', 'status')->whereUuid('item')->middleware('admin:feature_board.edit')->name('status');
        Route::post('{item}/merge', 'merge')->whereUuid('item')->middleware('admin:feature_board.edit')->name('merge');
    });
    Route::post('feedback/{feedback}/promote', [FeatureBoardAdminController::class, 'promote'])->whereUuid('feedback')
        ->middleware('admin:feature_board.edit')->name('feedback.promote');
    Route::get('features-matrix', FeatureMatrixController::class)->middleware('admin:features.view')->name('features.matrix');

    // Notification campaigns and templates (D9). Sending or scheduling needs re-auth.
    Route::prefix('campaigns')->name('campaigns.')->controller(CampaignAdminController::class)->group(function () {
        Route::get('/', 'index')->middleware('admin:notifications.view')->name('index');
        Route::post('/', 'store')->middleware('admin:notifications.create')->name('store');
        Route::post('audience', 'audience')->middleware('admin:notifications.view')->name('audience');
        Route::get('people', 'people')->middleware('admin:notifications.create')->name('people');
        Route::get('{campaign}', 'show')->whereUuid('campaign')->middleware('admin:notifications.view')->name('show');
        Route::patch('{campaign}', 'update')->whereUuid('campaign')->middleware('admin:notifications.create')->name('update');
        Route::post('{campaign}/send', 'send')->whereUuid('campaign')->middleware(['admin:notifications.send', 'admin.reauth'])->name('send');
        Route::post('{campaign}/cancel', 'cancel')->whereUuid('campaign')->middleware('admin:notifications.send')->name('cancel');
    });
    Route::prefix('notification-templates')->name('notification-templates.')->controller(CampaignAdminController::class)->group(function () {
        Route::get('/', 'templates')->middleware('admin:notifications.view')->name('index');
        Route::post('/', 'storeTemplate')->middleware('admin:notifications.create')->name('store');
        Route::patch('{template}', 'updateTemplate')->whereUuid('template')->middleware('admin:notifications.create')->name('update');
        Route::post('{template}/archive', 'archiveTemplate')->whereUuid('template')->middleware('admin:notifications.create')->name('archive');
    });

    // Integrations (D10): every write needs re-auth; credentials are write-only.
    Route::prefix('integrations')->name('integrations.')->controller(IntegrationAdminController::class)->group(function () {
        Route::get('/', 'index')->middleware('admin:integrations.view')->name('index');
        Route::put('{category}', 'update')->where('category', '[a-z]+')->middleware(['admin:integrations.edit', 'admin.reauth'])->name('update');
        Route::put('{category}/{provider}', 'updateProvider')->where(['category' => '[a-z]+', 'provider' => '[a-z0-9_]+'])
            ->middleware(['admin:integrations.edit', 'admin.reauth'])->name('provider');
        Route::post('{category}/check', 'check')->where('category', '[a-z]+')->middleware('admin:integrations.edit')->name('check');
    });
});

// The feature board for advocates and clients (D7): web for advocates, the app for both.
Route::middleware(['permission:'.Permission::AccessAdvocatePortal->value.'|'.Permission::AccessClientPortal->value])
    ->prefix('feature-board')->name('feature-board.')->controller(FeatureBoardController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('{item}/vote', 'vote')->whereUuid('item')->middleware('throttle:30,1')->name('vote');
        Route::delete('{item}/vote', 'unvote')->whereUuid('item')->middleware('throttle:30,1')->name('unvote');
    });
