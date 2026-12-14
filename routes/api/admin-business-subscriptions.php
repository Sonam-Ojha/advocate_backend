<?php

/*
| Phase 17 group A (Super Admin): plan builder, subscriptions, trials, free launch. Required from routes/api/admin.php; every route uses `admin:<module>.<action>` + `throttle:admin-api`.
| Contract: docs/SUBSCRIPTION_MANAGEMENT.md. Account-level data only.
*/

use App\Http\Controllers\Api\V1\Admin\Business\PlanAdminController;
use App\Http\Controllers\Api\V1\Admin\Business\SubscriptionAdminController;
use App\Http\Controllers\Api\V1\Admin\Business\SubscriptionSettingsController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware('throttle:admin-api')->group(function () {
    // ── Plan builder (D1, D2) ──
    Route::prefix('plans')->name('plans.')->controller(PlanAdminController::class)->group(function () {
        Route::get('/', 'index')->middleware('admin:plans.view')->name('index');
        Route::post('/', 'store')->middleware('admin:plans.edit')->name('store');
        Route::get('{plan}', 'show')->whereUuid('plan')->middleware('admin:plans.view')->name('show');
        Route::patch('{plan}', 'update')->whereUuid('plan')->middleware('admin:plans.edit')->name('update');
        Route::post('{plan}/duplicate', 'duplicate')->whereUuid('plan')->middleware('admin:plans.edit')->name('duplicate');
        Route::post('{plan}/status', 'status')->whereUuid('plan')->middleware('admin:plans.edit')->name('status');
        Route::post('{plan}/archive', 'archive')->whereUuid('plan')->middleware(['admin:plans.edit', 'admin.reauth'])->name('archive');
        Route::get('{plan}/versions', 'versions')->whereUuid('plan')->middleware('admin:plans.view')->name('versions');
        Route::get('{plan}/invitations', 'invitations')->whereUuid('plan')->middleware('admin:plans.view')->name('invitations.index');
        Route::post('{plan}/invitations', 'invite')->whereUuid('plan')->middleware('admin:plans.edit')->name('invitations.store');
        Route::delete('{plan}/invitations/{invitation}', 'revokeInvitation')->whereUuid(['plan', 'invitation'])
            ->middleware('admin:plans.edit')->name('invitations.destroy');
    });

    // ── Subscriptions, trials, expiring (D6, D7) ──
    Route::prefix('subscriptions')->name('subscriptions.')->controller(SubscriptionAdminController::class)->group(function () {
        Route::get('/', 'index')->middleware('admin:subscriptions.view')->name('index');
        Route::get('trials', 'trials')->middleware('admin:subscriptions.view')->name('trials');
        Route::get('expiring', 'expiring')->middleware('admin:subscriptions.view')->name('expiring');
        Route::get('{subscription}', 'show')->whereUuid('subscription')->middleware('admin:subscriptions.view')->name('show');
        Route::post('{subscription}/suspend', 'suspend')->whereUuid('subscription')->middleware(['admin:subscriptions.edit', 'admin.reauth'])->name('suspend');
        Route::post('{subscription}/unsuspend', 'unsuspend')->whereUuid('subscription')->middleware(['admin:subscriptions.edit', 'admin.reauth'])->name('unsuspend');
        Route::post('{subscription}/trial/extend', 'extendTrial')->whereUuid('subscription')->middleware('admin:subscriptions.edit')->name('trial.extend');
    });

    // ── Free launch and subscription settings (D4, D7) ──
    Route::prefix('subscription-settings')->name('subscription-settings.')->controller(SubscriptionSettingsController::class)->group(function () {
        Route::get('/', 'show')->middleware('admin:billing.view')->name('show');
        Route::put('/', 'update')->middleware('admin:billing.edit')->name('update');
        Route::post('paid-mode', 'schedulePaidMode')->middleware(['admin:billing.edit', 'admin.reauth'])->name('paid-mode.store');
        Route::delete('paid-mode', 'cancelPaidMode')->middleware(['admin:billing.edit', 'admin.reauth'])->name('paid-mode.destroy');
    });
});
