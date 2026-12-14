<?php

/*
| Phase 19: public system endpoints (client error reports) (docs/PHASE_19_PLAN.md). Required from routes/api/v1.php outside the auth group.
*/

use App\Http\Controllers\Api\V1\System\ClientErrorController;
use Illuminate\Support\Facades\Route;

// D9: crash reports from the website and the app (open during maintenance: EnsurePlatformAvailable OPEN_NAMES).
Route::post('client-errors', ClientErrorController::class)->middleware('throttle:client-errors')->name('client-errors');
