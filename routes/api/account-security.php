<?php

/*
| Phase 19: account sessions and devices (docs/PHASE_19_PLAN.md). Required from routes/api/v1.php inside the `auth:sanctum` + `active` group.
| GET account/devices (v1.php) lists app tokens (`kind: app`) and website sessions (`kind: web`); a website session ends here.
*/

use App\Http\Controllers\Api\V1\Account\AccountSessionController;
use Illuminate\Support\Facades\Route;

Route::delete('account/sessions/{session}', [AccountSessionController::class, 'destroy'])
    ->whereUuid('session')->middleware('throttle:account-sessions')->name('account.sessions.destroy');
