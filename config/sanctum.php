<?php

declare(strict_types=1);

use Laravel\\Sanctum\\Sanctum;

/*
| Sanctum authentication configuration.
| Stateful SPA hosts include the ARNA Admin Console, Workspace and
| Shareholder Portal. CORS origins are configured separately.
| The User model is configured in auth.php; Sanctum has no user_model key.
| Rate limits use Laravel RateLimiter and route throttle middleware.
| Cookie SPA auth requires statefulApi() in bootstrap/app.php.
| Token expiration covers personal access tokens; session/device lifecycle
| is enforced by application services and middleware.
| @package ARNA
| @version 1.0.1
*/

$statefulDomains = array_values(array_unique(array_filter(array_map(
    'trim',
    explode(',', (string) env('SANCTUM_STATEFUL_DOMAINS', sprintf(
        '%s%s',
        'localhost,localhost:3000,127.0.0.1,127.0.0.1:8000,::1,app.maalearna.com.et,portal.maalearna.com.et,',
        Sanctum::currentApplicationUrlWithPort()
    )))
))));

// The Admin Console is a first-party SPA and must remain stateful even when
// SANCTUM_STATEFUL_DOMAINS is explicitly set for other deployment hosts.
$statefulDomains[] = 'admin.maalearna.com.et';
$statefulDomains = array_values(array_unique($statefulDomains));

return [

    'stateful' => $statefulDomains,

    'guard' => ['web'],

    'expiration' => (int) env('SANCTUM_TOKEN_EXPIRATION', 60 * 24 * 7),

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    'middleware' => [
        'authenticate_session' => Laravel\\Sanctum\\Http\\Middleware\\AuthenticateSession::class,
        'encrypt_cookies'      => Illuminate\\Cookie\\Middleware\\EncryptCookies::class,
        'validate_csrf_token'  => Illuminate\\Foundation\\Http\\Middleware\\ValidateCsrfToken::class,
    ],

];
