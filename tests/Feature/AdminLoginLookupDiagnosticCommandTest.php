<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Auth\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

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

    #[Test]
    public function resolver_diagnostic_reports_tenant_safe_admin_resolution_without_emitting_the_identifier(): void
    {
        $tenant = \\MaaleArna\\Arna\\Core\\Tenancy\\Models\\Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create([
            'email' => 'admin@maalearna.com.et',
            'default_tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $user->tenants()->attach($tenant->id, ['status' => 'active']);

        $this->artisan('arna:diagnose-login-resolver', [
            'identifier' => 'admin@maalearna.com.et',
            '--tenant' => (string) $tenant->id,
        ])
            ->expectsOutputToContain('resolver_found: yes')
            ->expectsOutputToContain('resolved_user_id: ' . $user->id)
            ->expectsOutputToContain('resolved_tenant_id: ' . $tenant->id)
            ->expectsOutputToContain('active_membership_exists: yes')
            ->expectsOutputToContain('No identifier value')
            ->doesntExpectOutputToContain('admin@maalearna.com.et')
            ->assertExitCode(0);
    }

    #[Test]
    public function admin_password_recovery_command_sends_the_existing_single_use_reset_notification(): void
    {
        \\Illuminate\\Support\\Facades\\Notification::fake();
        $user = User::factory()->create([
            'email' => 'admin@maalearna.com.et',
            'is_active' => true,
        ]);

        $this->artisan('arna:request-admin-password-reset')
            ->expectsOutputToContain('Password recovery link requested')
            ->expectsOutputToContain('no password was changed')
            ->assertExitCode(0);

        \\Illuminate\\Support\\Facades\\Notification::assertSentTo(
            $user,
            \\MaaleArna\\Arna\\Core\\Auth\\Models\\CustomResetPasswordNotification::class,
        );
    }

    #[Test]
    public function admin_password_recovery_command_rejects_an_invalid_target_without_mutating_accounts(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@maalearna.com.et',
            'is_active' => true,
        ]);
        $originalHash = $user->password;

        $this->artisan('arna:request-admin-password-reset', ['--email' => 'not-an-email'])
            ->expectsOutputToContain('A valid target email is required')
            ->assertExitCode(2);

        self::assertSame($originalHash, $user->fresh()->password);
    }

}
