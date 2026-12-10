<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| ARNA Cross-Origin Resource Sharing (CORS)
|--------------------------------------------------------------------------
|
| Controls which browser origins may access the ARNA API.
|
| CORS is a browser access policy. It does not grant application access,
| business permissions, authentication, or authorization.
|
| Sanctum stateful authentication is controlled separately through
| SANCTUM_STATEFUL_DOMAINS and the application's session configuration.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | CORS Paths
    |--------------------------------------------------------------------------
    |
    | Apply CORS headers to API, authentication, CSRF, and health endpoints.
    |
    */

    'paths' => [
        'api/*',
        'sanctum/csrf-cookie',
        'login',
        'logout',
        'user',
        'up',
    ],

    /*
    |--------------------------------------------------------------------------
    | Allowed HTTP Methods
    |--------------------------------------------------------------------------
    |
    | Explicitly permit the methods required by the frontend applications.
    |
    */

    'allowed_methods' => [
        'GET',
        'HEAD',
        'POST',
        'PUT',
        'PATCH',
        'DELETE',
        'OPTIONS',
    ],

    /*
    |--------------------------------------------------------------------------
    | Allowed Origins
    |--------------------------------------------------------------------------
    |
    | Origins must contain a scheme and hostname, without a path,
    | query string, fragment, or trailing slash.
    |
    | CORS_ALLOWED_ORIGINS accepts a comma-separated list.
    |
    | The five ARNA frontend hosts are included as approved defaults.
    | Public website access does not enable public SSO.
    |
    */

    'allowed_origins' => (static function (): array {

        $defaults = [
            'https://app.maalearna.com.et',
            'https://portal.maalearna.com.et',
            'https://admin.maalearna.com.et',
            'https://finance.maalearna.com.et',
            'https://www.maalearna.com.et',
        ];

        $configured = array_filter(
            array_map(
                'trim',
                explode(
                    ',',
                    (string) env(
                        'CORS_ALLOWED_ORIGINS',
                        'http://localhost:5173,http://127.0.0.1:5173'
                    )
                )
            ),
            static fn (string $origin): bool => $origin !== ''
        );

        $origins = array_values(
            array_unique(
                array_merge($defaults, $configured)
            )
        );

        foreach ($origins as $origin) {

            $parts = parse_url($origin);

            if (
                $parts === false
                || ! isset($parts['scheme'], $parts['host'])
                || ! in_array(
                    strtolower($parts['scheme']),
                    ['http', 'https'],
                    true
                )
                || array_intersect(
                    ['user', 'pass', 'path', 'query', 'fragment'],
                    array_keys($parts)
                ) !== []
                || str_contains($origin, '*')
            ) {
                throw new \InvalidArgumentException(
                    'Invalid CORS origin configured: ' . $origin
                );
            }

            if (
                strtolower($parts['scheme']) === 'http'
                && ! in_array(
                    strtolower($parts['host']),
                    ['localhost', '127.0.0.1', '[::1]'],
                    true
                )
            ) {
                throw new \InvalidArgumentException(
                    'Non-local ARNA CORS origins must use HTTPS.'
                );
            }
        }

        return $origins;

    })(),

    /*
    |--------------------------------------------------------------------------
    | Allowed Origin Patterns
    |--------------------------------------------------------------------------
    |
    | Wildcard and regular-expression origin patterns are intentionally
    | disabled. Every permitted origin must be explicitly listed.
    |
    */

    'allowed_origins_patterns' => [],

    /*
    |--------------------------------------------------------------------------
    | Allowed Request Headers
    |--------------------------------------------------------------------------
    |
    | Explicit headers required by ARNA's frontend applications,
    | Sanctum authentication, and API request handling.
    |
    | X-Request-ID is required because the frontend sends it with API
    | requests. It must be allowed here for the browser preflight to pass.
    |
    */

    'allowed_headers' => [
        'Accept',
        'Authorization',
        'Content-Type',
        'Origin',
        'X-Requested-With',
        'X-Request-ID',
        'X-Tenant-ID',
        'X-CSRF-TOKEN',
        'X-XSRF-TOKEN',
        'Cache-Control',
        'Pragma',
    ],

    /*
    |--------------------------------------------------------------------------
    | Exposed Response Headers
    |--------------------------------------------------------------------------
    |
    | Headers that browser JavaScript may read.
    |
    | X-Request-ID is exposed so the frontend can inspect the API's
    | correlation identifier when it is returned in a response.
    |
    */

    'exposed_headers' => [
        'X-Request-ID',
    ],

    /*
    |--------------------------------------------------------------------------
    | Preflight Cache Duration
    |--------------------------------------------------------------------------
    |
    | Cache successful CORS preflight responses for one hour.
    |
    */

    'max_age' => 3600,

    /*
    |--------------------------------------------------------------------------
    | Credentialed Requests
    |--------------------------------------------------------------------------
    |
    | Required for first-party Sanctum cookie authentication.
    |
    | This does not independently authorize a request or make every
    | listed origin a Sanctum stateful authentication origin.
    |
    */

    'supports_credentials' => true,

];
