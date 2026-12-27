<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\Support\UserAttacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Role;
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
        $tenant = \MaaleArna\Arna\Core\Tenancy\Models\Tenant::factory()->create(['is_active' => true]);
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
        \Illuminate\Support\Facades\Notification::fake();
        config(['app.frontend_url' => 'https://app.maalearna.com.et']);
        $user = User::factory()->create([
            'email' => 'admin@maalearna.com.et',
            'is_active' => true,
        ]);
        $this->attachPlatformAdminRole($user);

        $this->artisan('arna:request-admin-password-reset')
            ->expectsOutputToContain('Laravel processed the password recovery notification. Email delivery is not confirmed')
            ->assertExitCode(0);

        \Illuminate\Support\Facades\Notification::assertSentTo(
            $user,
            \MaaleArna\Arna\Core\Auth\Models\CustomResetPasswordNotification::class,
            function ($notification) use ($user): bool {
                $resetUrl = $notification->toMail($user)->actionUrl;
                self::assertSame('https', parse_url($resetUrl, PHP_URL_SCHEME));
                self::assertSame('app.maalearna.com.et', parse_url($resetUrl, PHP_URL_HOST));
                self::assertMatchesRegularExpression('~^/reset-password/[^/]+$~', (string) parse_url($resetUrl, PHP_URL_PATH));

                parse_str((string) parse_url($resetUrl, PHP_URL_QUERY), $query);
                self::assertSame($user->email, $query['email'] ?? null);

                return true;
            },
        );
    }

    #[Test]
    public function admin_password_recovery_command_can_explicitly_print_a_configured_one_time_reset_url_without_sending_email(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        config(['app.url' => 'https://api.maalearna.com.et', 'app.temporary_account_recovery_enabled' => true]);
        $user = User::factory()->create([
            'email' => 'admin@maalearna.com.et',
            'is_active' => true,
        ]);
        $this->attachPlatformAdminRole($user);
        $originalHash = $user->password;

        $exitCode = \Illuminate\Support\Facades\Artisan::call('arna:request-admin-password-reset', [
            '--show-link' => true,
        ]);
        $output = \Illuminate\Support\Facades\Artisan::output();

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('https://api.maalearna.com.et/temporary-account-recovery?', $output);
        self::assertStringContainsString('Treat this one-time reset URL as a secret', $output);
        self::assertStringNotContainsString('http://localhost', $output);
        self::assertSame($originalHash, $user->fresh()->password);

        self::assertSame(1, preg_match('~https://api\.maalearna\.com\.et/temporary-account-recovery\?([^\s]+)~', $output, $matches));
        parse_str((string) parse_url('https://api.maalearna.com.et/temporary-account-recovery?' . $matches[1], PHP_URL_QUERY), $query);
        self::assertSame($user->email, $query['email'] ?? null);
        self::assertIsString($query['token'] ?? null);
        self::assertTrue(\Illuminate\Support\Facades\Password::broker('users')->tokenExists($user, $query['token']));
        \Illuminate\Support\Facades\Notification::assertNothingSent();
    }

    #[Test]
    public function temporary_recovery_link_requires_an_explicit_https_api_url_and_creates_no_token_when_missing(): void
    {
        config(['app.url' => null, 'app.temporary_account_recovery_enabled' => true]);
        $user = User::factory()->create([
            'email' => 'admin@maalearna.com.et',
            'is_active' => true,
        ]);
        $this->attachPlatformAdminRole($user);

        $this->artisan('arna:request-admin-password-reset', ['--show-link' => true])
            ->expectsOutputToContain('APP_URL must be exactly https://api.maalearna.com.et')
            ->assertExitCode(1);

        self::assertSame(0, \Illuminate\Support\Facades\DB::table('password_reset_tokens')->count());
        self::assertNotEmpty($user->fresh()->password);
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

    #[Test]
    public function temporary_recovery_rejects_an_invalid_token_without_changing_credentials_or_identifiers(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@maalearna.com.et',
            'username' => 'admin',
            'is_active' => true,
        ]);
        $originalPasswordHash = $user->password;

        $this->from('/temporary-account-recovery')
            ->post('/temporary-account-recovery', [
                'email' => $user->email,
                'token' => 'not-a-valid-broker-token-123456',
                'password' => 'A-New-Secure-Password-2026!',
                'password_confirmation' => 'A-New-Secure-Password-2026!',
                'new_email' => 'new-admin@example.com',
                'username' => 'new-admin',
            ])
            ->assertInvalid(['token']);

        self::assertSame($originalPasswordHash, $user->fresh()->password);
        self::assertSame('admin@maalearna.com.et', $user->fresh()->email);
        self::assertSame('admin', $user->fresh()->username);
    }

    #[Test]
    public function temporary_recovery_page_renders_only_for_a_valid_broker_token_and_disables_caching(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@maalearna.com.et',
            'is_active' => true,
        ]);
        $token = \Illuminate\Support\Facades\Password::broker('users')->createToken($user);
        $response = $this->get('/temporary-account-recovery?'.http_build_query([
            'token' => $token,
            'email' => $user->email,
        ]));

        $response->assertOk()
            ->assertSee('ARNA | Temporary Account Recovery')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $cacheControl = array_map('trim', explode(',', (string) $response->headers->get('Cache-Control')));
        self::assertEqualsCanonicalizing(['no-store', 'no-cache', 'must-revalidate', 'private'], $cacheControl);

        $this->get('/temporary-account-recovery?token=not-a-valid-token-123456&email='.$user->email)
            ->assertNotFound();
    }

    #[Test]
    public function recovery_tokens_for_other_users_are_blocked_until_admin_signs_in_after_recovery(): void
    {
        $admin = User::factory()->create([
            'email' => 'adminarna@gmail.com',
            'is_active' => true,
            'password_changed_at' => now()->subMinute(),
            'last_login_at' => null,
        ]);
        $this->attachPlatformAdminRole($admin);
        $target = User::factory()->create([
            'email' => 'member@example.com',
            'is_active' => true,
        ]);

        $this->artisan('arna:request-admin-password-reset', [
            '--email' => $target->email,
            '--show-link' => true,
        ])
            ->expectsOutputToContain('Stage one is incomplete')
            ->assertExitCode(1);

        self::assertSame(0, \Illuminate\Support\Facades\DB::table('password_reset_tokens')->count());
        self::assertNotEmpty($admin->fresh()->password);
    }

    #[Test]
    public function renamed_platform_administrator_can_request_its_own_recovery_link_before_first_successful_login(): void
    {
        config(['app.url' => 'https://api.maalearna.com.et', 'app.temporary_account_recovery_enabled' => true]);
        $admin = User::factory()->create([
            'email' => 'adminarna@gmail.com',
            'is_active' => true,
            'password_changed_at' => now(),
            'last_login_at' => null,
        ]);
        $this->attachPlatformAdminRole($admin);

        $exitCode = \Illuminate\Support\Facades\Artisan::call('arna:request-admin-password-reset', [
            '--email' => $admin->email,
            '--show-link' => true,
        ]);
        $output = \Illuminate\Support\Facades\Artisan::output();

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('https://api.maalearna.com.et/temporary-account-recovery?', $output);
        self::assertStringContainsString('email=adminarna%40gmail.com', $output);
        self::assertTrue(\Illuminate\Support\Facades\Password::broker('users')->tokenExists(
            $admin,
            (function () use ($output): string {
                preg_match('~[?&]token=([^&\\s]+)~', $output, $matches);
                return rawurldecode($matches[1] ?? '');
            })(),
        ));
    }

    private function attachPlatformAdminRole(User $user): void
    {
        $role = Role::query()->create([
            'name_am' => 'የመድረክ አስተዳዳሪ',
            'name_en' => 'Platform Administrator',
            'slug' => 'platform_admin',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $user->roles()->attach($role->getKey(), [
            'assigned_at' => now(),
            'assigned_by' => null,
        ]);
    }

    #[Test]
    public function recovery_tokens_for_other_users_are_allowed_after_admin_signs_in_with_new_credentials(): void
    {
        config(['app.url' => 'https://api.maalearna.com.et', 'app.temporary_account_recovery_enabled' => true]);
        $admin = User::factory()->create([
            'email' => 'adminarna@gmail.com',
            'is_active' => true,
            'password_changed_at' => now()->subMinutes(5),
            'last_login_at' => now(),
        ]);
        $this->attachPlatformAdminRole($admin);
        $target = User::factory()->create([
            'email' => 'member@example.com',
            'is_active' => true,
        ]);

        $this->artisan('arna:request-admin-password-reset', [
            '--email' => $target->email,
            '--show-link' => true,
        ])
            ->expectsOutputToContain('https://api.maalearna.com.et/temporary-account-recovery?')
            ->assertExitCode(0);
    }
}
