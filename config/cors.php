<?php

declare(strict_types=1);

/*
|---------------------------------------------------------------------------
| Cross-Origin Resource Sharing (CORS) Configuration
|---------------------------------------------------------------------------
|
| ARNA browser clients use credentialed requests for first-party
| authentication. Origins are explicit; wildcard origins are not permitted.
| The Admin Console origin is always included because its SSO cookie and
| Sanctum stateful request flow are part of the supported production login.
|
*/

$allowedOrigins = array_values(array_unique(array_filter(array_map(
    'trim',
    explode(',', (string) env(
        'CORS_ALLOWED_ORIGINS',
        'http://localhost:5173,http://127.0.0.1:5173'
    ))
))));

// Keep the production Admin Console in the exact-origin allow-list even when
// CORS_ALLOWED_ORIGINS is explicitly configured in the hosting environment.
$allowedOrigins[] = 'https://admin.maalearna.com.et';
$allowedOrigins = array_values(array_unique($allowedOrigins));

return [

    'paths' => [
        'api/*',
        'sanctum/csrf-cookie',
        'login',
        'logout',
        'user',
        'up',
    ],

    'allowed_methods' => ['*'],

    'allowed_origins' => $allowedOrigins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 3600,

    'supports_credentials' => true,

];
