<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Identifies first-party SPA requests eligible for cross-subdomain SSO.
 *
 * Both allow-lists are required. The public website is denied independently
 * of configuration so an accidental allow-list entry cannot enable SSO there.
 */
final class FirstPartySpaOrigin
{
    public static function isTrusted(Request $request): bool
    {
        $origin = $request->headers->get('Origin');

        if (! is_string($origin) || $origin === '') {
            return false;
        }

        $origin = rtrim($origin, '/');
        $scheme = parse_url($origin, PHP_URL_SCHEME);
        $host = parse_url($origin, PHP_URL_HOST);
        $port = parse_url($origin, PHP_URL_PORT);

        $approvedHosts = [
            'app.maalearna.com.et',
            'portal.maalearna.com.et',
            'admin.maalearna.com.et',
            'finance.maalearna.com.et',
        ];

        if (
            $scheme !== 'https'
            || ! is_string($host)
            || ! in_array(strtolower($host), $approvedHosts, true)
        ) {
            return false;
        }

        $allowedOrigins = array_map(
            static fn ($value): string => rtrim((string) $value, '/'),
            (array) config('cors.allowed_origins', []),
        );

        if (! in_array($origin, $allowedOrigins, true)) {
            return false;
        }

        $statefulDomains = array_map(
            static fn ($value): string => trim((string) $value),
            (array) config('sanctum.stateful', []),
        );
        $hostWithPort = $port === null ? $host : $host.':'.$port;

        return in_array($hostWithPort, $statefulDomains, true)
            || in_array($host, $statefulDomains, true);
    }
}
