<?php

/*
| Phase 19: security center: security alerts, sessions overview (docs/PHASE_19_PLAN.md). Required from routes/api/admin.php inside the `auth:sanctum` + `active` group. Admin routes: prefix `admin/…`, `admin:<permission>` + `throttle:admin-api` (+ `admin.reauth` for sensitive actions).
*/

use App\Http\Controllers\Api\V1\Admin\Security\SecurityAlertController;
use App\Http\Controllers\Api\V1\Admin\Security\SecuritySessionController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->middleware('throttle:admin-api')->group(function () {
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
