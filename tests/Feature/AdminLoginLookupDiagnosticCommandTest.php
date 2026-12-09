<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use PHPUnit\\Framework\\Attributes\\Test;
use Tests\\TestCase;

final class AdminLoginLookupDiagnosticCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_reports_the_same_active_user_through_raw_eloquent_and_authentication_lookups(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@maalearna.com.et',
            'is_active' => true,
        ]);

        $this->artisan('arna:diagnose-admin-login-lookup')
            ->expectsOutputToContain('raw_query_found: yes')
            ->expectsOutputToContain('raw_user_id: ' . $user->id)
            ->expectsOutputToContain('eloquent_query_found: yes')
            ->expectsOutputToContain('eloquent_user_id: ' . $user->id)
            ->expectsOutputToContain('authentication_lookup_found: yes')
            ->expectsOutputToContain('authentication_user_id: ' . $user->id)
            ->assertExitCode(0);
    }

    #[Test]
    public function it_distinguishes_inactive_and_soft_deleted_accounts_without_mutating_them(): void
    {
        $inactive = User::factory()->create([
            'email' => 'admin@maalearna.com.et',
            'is_active' => false,
        ]);

        $this->artisan('arna:diagnose-admin-login-lookup')
            ->expectsOutputToContain('raw_query_found: yes')
            ->expectsOutputToContain('eloquent_query_found: yes')
            ->expectsOutputToContain('authentication_lookup_found: no')
            ->expectsOutputToContain('authentication_user_id: null')
            ->assertExitCode(0);

        self::assertNull($inactive->fresh()->deleted_at);

        $inactive->delete();

        $this->artisan('arna:diagnose-admin-login-lookup')
            ->expectsOutputToContain('raw_query_found: yes')
            ->expectsOutputToContain('eloquent_query_found: no')
            ->expectsOutputToContain('authentication_lookup_found: no')
            ->assertExitCode(0);
    }
}
