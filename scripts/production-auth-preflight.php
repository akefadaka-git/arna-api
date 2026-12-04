<?php

declare(strict_types=1);

/**
 * Read-only production authentication readiness check.
 *
 * Usage: php scripts/production-auth-preflight.php
 *
 * This script never migrates, seeds, creates users, changes passwords, or
 * writes application records. It reports only schema/configuration status
 * and aggregate account counts; no credentials or personal identifiers.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$failures = [];
$warnings = [];

$fail = static function (string $message) use (&$failures): void {
    $failures[] = $message;
};

try {
    DB::connection()->getPdo();
    fwrite(STDOUT, "Database connection: PASS\n");
} catch (Throwable) {
    fwrite(STDERR, "Database connection: FAIL\n");
    fwrite(STDERR, "The configured database is unreachable. Check the Plesk API .env database settings.\n");
    exit(1);
}

if (app()->environment() !== 'production') {
    $fail('APP_ENV must be production for this production readiness check.');
}
if ((bool) config('app.debug')) {
    $fail('APP_DEBUG must be false.');
}
if ((string) config('app.url') !== 'https://api.maalearna.com.et') {
    $fail('APP_URL must equal https://api.maalearna.com.et.');
}

$requiredTables = [
    'migrations',
    'users',
    'tenants',
    'tenant_memberships',
    'personal_access_tokens',
];
foreach ($requiredTables as $table) {
    if (! Schema::hasTable($table)) {
        $fail("Required database table is missing: {$table}.");
    }
}
if ((string) config('session.driver') === 'database' && ! Schema::hasTable('sessions')) {
    $fail('SESSION_DRIVER is database but the sessions table is missing.');
}

$requiredColumns = [
    'users' => ['username', 'email', 'password', 'is_active', 'default_tenant_id', 'last_login_at', 'password_changed_at'],
    'tenants' => ['slug', 'name_am', 'name_en', 'is_active'],
    'tenant_memberships' => ['tenant_id', 'user_id', 'status'],
];
foreach ($requiredColumns as $table => $columns) {
    if (! Schema::hasTable($table)) {
        continue;
    }
    foreach ($columns as $column) {
        if (! Schema::hasColumn($table, $column)) {
            $fail("Required database column is missing: {$table}.{$column}.");
        }
    }
}

try {
    if (Schema::hasTable('migrations')) {
        Artisan::call('migrate:status', ['--no-ansi' => true]);
        $migrationStatus = Artisan::output();
        if (preg_match('/\bPending\b/i', $migrationStatus) === 1) {
            $fail('One or more database migrations are pending. Apply only the separately approved migration plan.');
        }
    }
} catch (Throwable) {
    $fail('Migration status could not be read. The database schema is not ready for authentication.');
}

$statefulHosts = array_map(
    static fn ($host): string => strtolower(trim((string) $host)),
    (array) config('sanctum.stateful', []),
);
$allowedOrigins = array_map(
    static fn ($origin): string => rtrim(trim((string) $origin), '/'),
    (array) config('cors.allowed_origins', []),
);
if (! in_array('app.maalearna.com.et', $statefulHosts, true)) {
    $fail('SANCTUM_STATEFUL_DOMAINS must include app.maalearna.com.et.');
}
if (! in_array('https://app.maalearna.com.et', $allowedOrigins, true)) {
    $fail('CORS_ALLOWED_ORIGINS must include https://app.maalearna.com.et.');
}
if (config('cors.supports_credentials') !== true) {
    $fail('CORS supports_credentials must be true for the first-party SPA.');
}
if ((string) config('session.domain') !== '.maalearna.com.et') {
    $fail('SESSION_DOMAIN must equal .maalearna.com.et.');
}
if (config('session.secure') !== true) {
    $fail('SESSION_SECURE_COOKIE must be true.');
}
if (strtolower((string) config('session.same_site')) !== 'lax') {
    $fail('SESSION_SAME_SITE must be lax.');
}
if ((string) config('session.driver') !== 'database') {
    $fail('SESSION_DRIVER must be database as specified by the production environment contract.');
}

$routes = Route::getRoutes();
$hasRoute = static function (string $uri, string $method) use ($routes): bool {
    foreach ($routes as $route) {
        if (ltrim($route->uri(), '/') === $uri && in_array($method, $route->methods(), true)) {
            return true;
        }
    }
    return false;
};
if (! $hasRoute('api/login', 'POST')) {
    $fail('The public POST /api/login route is not registered.');
}
if (! $hasRoute('api/login/tenant', 'GET')) {
    $fail('The public GET /api/login/tenant route is not registered.');
}

$activeUsers = 0;
$activeMemberships = 0;
$mainTenantExists = false;
$initializedBootstrapCount = 0;

if (Schema::hasTable('users') && Schema::hasColumn('users', 'is_active')) {
    $activeUsers = DB::table('users')->where('is_active', true)->count();
    if ($activeUsers < 1) {
        $fail('No active user accounts exist. Complete the approved first-install seeding process.');
    }
}
if (Schema::hasTable('tenants')) {
    $mainTenantExists = DB::table('tenants')
        ->where('slug', 'main')
        ->where('is_active', true)
        ->exists();
    if (! $mainTenantExists) {
        $fail('The canonical active main tenant is missing. Complete the approved first-install seeding process.');
    }
}
if (
    Schema::hasTable('tenant_memberships')
    && Schema::hasTable('users')
    && Schema::hasTable('tenants')
    && Schema::hasColumn('tenant_memberships', 'status')
) {
    $activeMemberships = DB::table('tenant_memberships as membership')
        ->join('users', 'users.id', '=', 'membership.user_id')
        ->join('tenants', 'tenants.id', '=', 'membership.tenant_id')
        ->where('membership.status', 'active')
        ->where('users.is_active', true)
        ->where('tenants.is_active', true)
        ->count();
    if ($activeMemberships < 1) {
        $fail('No active user-to-tenant memberships exist. Verify the approved identity seeding process.');
    }
}
if (
    Schema::hasTable('users')
    && Schema::hasColumn('users', 'username')
    && Schema::hasColumn('users', 'last_login_at')
    && Schema::hasColumn('users', 'password_changed_at')
) {
    $bootstrapAccounts = DB::table('users')
        ->whereIn('username', ['superadmin', 'admin'])
        ->get(['last_login_at', 'password_changed_at']);
    foreach ($bootstrapAccounts as $account) {
        if ($account->last_login_at !== null || $account->password_changed_at !== null) {
            $initializedBootstrapCount++;
        }
    }
    if ($bootstrapAccounts->isEmpty()) {
        $fail('No seeded bootstrap administrator exists. Complete the approved first-install seeding process.');
    } elseif ($initializedBootstrapCount < 1) {
        $fail('No bootstrap administrator has initialized a personal password. Run php artisan arna:bootstrap-password superadmin from an interactive terminal.');
    }
}

fwrite(STDOUT, 'Active user accounts: '.$activeUsers."\n");
fwrite(STDOUT, 'Active tenant memberships: '.$activeMemberships."\n");
fwrite(STDOUT, 'Active canonical main tenant: '.($mainTenantExists ? 'yes' : 'no')."\n");
fwrite(STDOUT, 'Bootstrap administrators with initialized passwords: '.$initializedBootstrapCount."\n");

if ($warnings !== []) {
    fwrite(STDOUT, "Warnings:\n");
    foreach ($warnings as $warning) {
        fwrite(STDOUT, '- '.$warning."\n");
    }
}
if ($failures !== []) {
    fwrite(STDERR, "Production authentication preflight: FAIL\n");
    foreach (array_unique($failures) as $failure) {
        fwrite(STDERR, '- '.$failure."\n");
    }
    exit(1);
}

fwrite(STDOUT, "Production authentication preflight: PASS\n");
fwrite(STDOUT, "All checks were read-only. No database rows, users, passwords, sessions, migrations, or seed records were changed.\n");
