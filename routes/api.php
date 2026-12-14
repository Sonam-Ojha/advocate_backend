<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API routes
|--------------------------------------------------------------------------
|
| Every endpoint lives under a version prefix: /api/{version}/...
| Each supported version has its own route file in routes/api/ and its own
| controller namespace (App\Http\Controllers\Api\V1, ...\V2, ...).
|
| To introduce a new version:
|   1. Create routes/api/v2.php and App\Http\Controllers\Api\V2.
|   2. Add "v2" to config('legalworkspace.api.supported_versions').
|   3. Keep v1 working until clients have migrated.
|
*/

foreach (config('legalworkspace.api.supported_versions', ['v1']) as $version) {
    Route::prefix($version)
        ->name("api.{$version}.")
        ->group(base_path("routes/api/{$version}.php"));
}
