<?php

/*
| Phase 19: security center: two-factor, security alerts, sessions overview (docs/PHASE_19_PLAN.md). Required from routes/api/admin.php inside the `auth:sanctum` + `active` group. Admin routes: prefix `admin/…`, `admin:<permission>` + `throttle:admin-api` (+ `admin.reauth` for sensitive actions).
| `admin:pending` admits a signed-in web admin whose two-factor step is still open (the console is not open yet).
*/

use App\Http\Controllers\Api\V1\Admin\Security\SecurityAlertController;
use App\Http\Controllers\Api\V1\Admin\Security\SecuritySessionController;
use App\Http\Controllers\Api\V1\Admin\Security\TwoFactorController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware('throttle:admin-api')->group(function () {
    // Two-factor (D1, D2): the step after the password, setup, recovery codes; the Owner Admin resets another admin's.
    Route::get('two-factor', [TwoFactorController::class, 'show'])->middleware('admin:pending')->name('two-factor.show');
    Route::post('two-factor/setup', [TwoFactorController::class, 'setup'])->middleware(['admin:pending', 'throttle:admin-2fa'])->name('two-factor.setup');
    Route::post('two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware(['admin:pending', 'throttle:admin-2fa'])->name('two-factor.confirm');
    Route::post('two-factor/verify', [TwoFactorController::class, 'verify'])->middleware(['admin:pending', 'throttle:admin-2fa'])->name('two-factor.verify');
    Route::post('two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->middleware(['admin:any', 'admin.reauth'])->name('two-factor.recovery-codes');
    Route::post('admins/{admin}/reset-two-factor', [TwoFactorController::class, 'reset'])->whereUuid('admin')->middleware(['admin:any', 'admin.reauth'])->name('admins.reset-two-factor');

    // Security alerts (D4).
    Route::get('security/alerts', [SecurityAlertController::class, 'index'])->middleware('admin:security.view')->name('security.alerts.index');
    Route::get('security/alerts/{alert}', [SecurityAlertController::class, 'show'])->whereUuid('alert')->middleware('admin:security.view')->name('security.alerts.show');
    Route::post('security/alerts/{alert}/acknowledge', [SecurityAlertController::class, 'acknowledge'])->whereUuid('alert')->middleware('admin:security.edit')->name('security.alerts.acknowledge');
    Route::post('security/alerts/{alert}/resolve', [SecurityAlertController::class, 'resolve'])->whereUuid('alert')->middleware('admin:security.edit')->name('security.alerts.resolve');

    // Sessions (D3): the admin sessions overview, and the sessions of one advocate or client.
    Route::get('security/sessions', [SecuritySessionController::class, 'admins'])->middleware('admin:security.view')->name('security.sessions.index');
    Route::post('security/sessions/{session}/end', [SecuritySessionController::class, 'endAdmin'])->whereUuid('session')->middleware(['admin:security.edit', 'admin.reauth'])->name('security.sessions.end');
    Route::get('people/{user}/sessions', [SecuritySessionController::class, 'person'])->whereUuid('user')->middleware('admin:security.view')->name('people.sessions.index');
    Route::post('people/{user}/sessions/{session}/end', [SecuritySessionController::class, 'endPerson'])->whereUuid('user')
        ->where('session', '[0-9]+|[0-9a-fA-F-]{36}')->middleware('admin:security.edit')->name('people.sessions.end');
});
