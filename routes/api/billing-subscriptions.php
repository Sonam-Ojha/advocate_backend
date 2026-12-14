<?php

/*
| Phase 17 group A (advocate side): usage, plan changes, cancellation, trial. Inside the advocate billing group of v1.php (`auth:sanctum`, `active`, advocate portal; outside the `subscription` check).
| Contract: docs/SUBSCRIPTION_MANAGEMENT.md.
*/

use App\Http\Controllers\Api\V1\Billing\SubscriptionManagementController;
use Illuminate\Support\Facades\Route;

Route::controller(SubscriptionManagementController::class)->group(function () {
    Route::get('usage', 'usage')->name('usage');
    Route::get('subscription/history', 'history')->name('subscription.history');
    Route::get('plan-invitations', 'invitations')->name('plan-invitations.index');

    Route::middleware('throttle:billing-checkout')->group(function () {
        Route::post('plan-change/preview', 'preview')->name('plan-change.preview');
        Route::post('plan-change', 'schedule')->name('plan-change.store');
        Route::delete('plan-change', 'cancelScheduled')->name('plan-change.destroy');
        Route::post('cancel', 'cancel')->name('cancel.store');
        Route::delete('cancel', 'undoCancel')->name('cancel.destroy');
        Route::post('trial', 'trial')->name('trial.store');
        Route::post('free-plan', 'freePlan')->name('free-plan.store');
    });
});
