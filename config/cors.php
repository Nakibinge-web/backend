<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Allows the React frontend to communicate with this API.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_unique(array_filter(array_merge(
        array_map('trim', explode(',', env('CORS_ALLOWED_ORIGINS', ''))),
        [
            'http://localhost:3000',
            'http://localhost:3001',
            'http://localhost:3002',
            'http://localhost:3003',
            'http://127.0.0.1:3000',
            'http://127.0.0.1:3001',
            'http://127.0.0.1:3002',
            'http://127.0.0.1:3003',
            'https://catalog-plus-frontend.nakibingecollins1.workers.dev',
            'https://catalogplus.app',
            'https://www.catalogplus.app',
        ]
    )))),

    'allowed_origins_patterns' => [
        '#^http://(localhost|127\.0\.0\.1):(300[0-9]|517[0-9])$#',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['Content-Disposition', 'Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-Correlation-ID'],

    'max_age' => 86400,

    'supports_credentials' => true,

];