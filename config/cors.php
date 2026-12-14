<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing (CORS)
|--------------------------------------------------------------------------
|
| Only the configured frontend origins (FRONTEND_URLS) may call the API from
| a browser. Credentials are allowed so Sanctum SPA cookie authentication
| works for the web app. Native mobile apps are not subject to CORS.
|
*/

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // Same source as config('legalworkspace.frontend.urls'); parsed here because
    // config files must not read other config files while loading.
    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('FRONTEND_URLS', 'http://localhost:5173')),
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['Content-Language', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'Retry-After'],

    'max_age' => 600,

    'supports_credentials' => true,

];
