<?php

return [

    /*
    |--------------------------------------------------------------------------
    | CORS Configuration
    |--------------------------------------------------------------------------
    |
    | Allowed origins are loaded from environment variables so each deployment
    | can configure its own frontend origins without touching this file.
    |
    | CORS_ALLOWED_ORIGINS  — comma-separated list, e.g.:
    |     http://localhost:5173,http://localhost:3000,tauri://localhost
    |
    | Tauri v2 uses the scheme "tauri://localhost" for file-based requests.
    | Tauri v1 uses "tauri://localhost" as well for custom-protocol builds.
    | React (Vite) dev server typically runs on http://localhost:5173.
    |
    | Never use wildcard (*) with credentials — browsers will block it.
    |
    */

    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_filter(
        array_map(
            'trim',
            explode(',', env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173,http://localhost:3000,tauri://localhost'))
        )
    ),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [
        'Content-Disposition', // required for file downloads (Excel/PDF)
    ],

    'max_age' => 3600,

    'supports_credentials' => false,

];
