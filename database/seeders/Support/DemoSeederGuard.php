<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

use RuntimeException;

/**
 * Legacy fail-closed guard retained only for genuinely disposable fixture seeders.
 * Canonical production administrator and shareholder seeders must not call it.
 */
final class DemoSeederGuard
{
    public static function assertAllowed(): void
    {
        $environment = (string) config('app.env', 'production');
        $enabled = filter_var(
            config('app.demo_seeders_enabled', false),
            FILTER_VALIDATE_BOOL,
        );

        if (! in_array($environment, ['local', 'testing'], true) || ! $enabled) {
            throw new RuntimeException(
                'Demo/bootstrap seeding is disabled. It requires APP_ENV=local or testing '
                . 'and ARNA_ENABLE_DEMO_SEEDING=true. Never enable this for production data.'
            );
        }
    }
}
