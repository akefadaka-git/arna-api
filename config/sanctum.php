<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| ARNA Sanctum Authentication Configuration
|--------------------------------------------------------------------------
|
| Stateful SPA hosts:
| - Workspace
| - Shareholder Portal
| - Administration
| - Finance
|
| The public website is deliberately excluded.
|
| CORS, session-cookie scope, CSRF protection, and application access
| authorization are configured separately.
|
*/

$productionHosts = [
    'app.maalearna.com.et',
    'portal.maalearna.com.et',
    'admin.maalearna.com.et',
    'finance.maalearna.com.et',
];

$localHosts = [
    'localhost',
    'localhost:3000',
    '127.0.0.1',
    '127.0.0.1:8000',
    '::1',
];

/*
|--------------------------------------------------------------------------
| Stateful Host Configuration
|--------------------------------------------------------------------------
|
| An explicit SANCTUM_STATEFUL_DOMAINS value is authoritative. When it is
| absent or empty, use the four approved production hosts. Local hosts are
| added only outside production.
|
| Values are hostnames with optional ports, never URL schemes or paths.
|
*/

$configuredHosts = trim(
    (string) env('SANCTUM_STATEFUL_DOMAINS', '')
);

if ($configuredHosts === '') {
    $configuredHosts = implode(
        ',',
        // Config files are evaluated before the application container is booted.
        // Read APP_ENV directly instead of resolving app()->environment() here.
        (env('APP_ENV', 'production') === 'production')
            ? $productionHosts
            : array_merge($productionHosts, $localHosts)
    );
}

$statefulHosts = array_values(array_unique(array_filter(
    array_map(
        static fn (string $host): string => strtolower(trim($host)),
        explode(',', $configuredHosts)
    ),
    static function (string $host): bool {
        if ($host === '') {
            return false;
        }

        /*
         * Never enable the public website for Sanctum stateful SPA auth.
         * Also reject its explicit HTTPS default-port spelling.
         */
        if (
            $host === 'www.maalearna.com.et'
            || $host === 'www.maalearna.com.et:80'
            || $host === 'www.maalearna.com.et:443'
        ) {
            return false;
        }

        /*
         * Reject URL-shaped entries. Sanctum expects host[:port], not
         * schemes, credentials, paths, query strings, or fragments.
         */
        if (
            str_contains($host, '://')
            || str_contains($host, '/')
            || str_contains($host, '?')
            || str_contains($host, '#')
            || str_contains($host, '@')
        ) {
            throw new InvalidArgumentException(
                'Invalid SANCTUM_STATEFUL_DOMAINS entry: ' . $host
            );
        }

        return true;
    }
)));

return [

    /*
    |--------------------------------------------------------------------------
    | Stateful Domains
    |--------------------------------------------------------------------------
    |
    | These hosts are eligible for Sanctum's first-party SPA cookie
    | authentication. Include ports for local development when needed.
    |
    */

    'stateful' => $statefulHosts,

    /*
    |--------------------------------------------------------------------------
    | Authentication Guard
    |--------------------------------------------------------------------------
    |
    | The web guard uses the authoritative ARNA User model configured
    | in config/auth.php.
    |
    */

    'guard' => [
        'web',
    ],

    /*
    |--------------------------------------------------------------------------
    | Personal Access Token Expiration
    |--------------------------------------------------------------------------
    |
    | Seven days by default. This applies to personal access tokens,
    | not browser session lifetime or application device-session policy.
    |
    */

    'expiration' => (int) env(
        'SANCTUM_TOKEN_EXPIRATION',
        10080
    ),

    /*
    |--------------------------------------------------------------------------
    | Token Prefix
    |--------------------------------------------------------------------------
    |
    | Optional prefix for newly issued personal access tokens.
    | This helps secret-scanning tools identify leaked tokens.
    |
    */

    'token_prefix' => env(
        'SANCTUM_TOKEN_PREFIX',
        'arna_'
    ),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Middleware
    |--------------------------------------------------------------------------
    |
    | Preserve the Laravel 12 / Sanctum middleware configuration.
    |
    */

    'middleware' => [

        'authenticate_session' =>
            Laravel\Sanctum\Http\Middleware\AuthenticateSession::class,

        'encrypt_cookies' =>
            Illuminate\Cookie\Middleware\EncryptCookies::class,

        'validate_csrf_token' =>
            Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,

    ],

];
