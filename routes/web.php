<?php

use Illuminate\Support\Facades\Route;

/*
| The backend is API-only. The web UI lives in /frontend and the mobile app
| in /app. The root URL only identifies the service and points to the API.
*/

Route::get('/', fn () => response()->json([
    'name' => config('legalworkspace.branding.app_name'),
    'service' => 'api',
    'api' => url('/api/'.config('legalworkspace.api.current_version')),
    'health' => url('/api/'.config('legalworkspace.api.current_version').'/health'),
]))->name('home');
