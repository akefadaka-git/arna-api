<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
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

        $exitCode = Artisan::call('arna:diagnose-admin-login-lookup');

        self::assertSame(0, $exitCode, Artisan::output());
        self::assertStringContainsString('raw_query_found: yes', Artisan::output());
        self::assertStringContainsString('raw_user_id: ' . $user->id, Artisan::output());
        self::assertStringContainsString('eloquent_query_found: yes', Artisan::output());
        self::assertStringContainsString('eloquent_user_id: ' . $user->id, Artisan::output());
        self::assertStringContainsString('authentication_lookup_found: yes', Artisan::output());
        self::assertStringContainsString('authentication_user_id: ' . $user->id, Artisan::output());
        self::assertStringNotContainsString($user->password, Artisan::output());
    }

    #[Test]
    public function it_distinguishes_inactive_and_soft_deleted_accounts_without_mutating_them(): void
    {
        $inactive = User::factory()->create([
            'email' => 'admin@maalearna.com.et',
            'is_active' => false,
        ]);

        $exitCode = Artisan::call('arna:diagnose-admin-login-lookup');

        self::assertSame(0, $exitCode, Artisan::output());
        self::assertStringContainsString('raw_query_found: yes', Artisan::output());
        self::assertStringContainsString('eloquent_query_found: yes', Artisan::output());
        self::assertStringContainsString('authentication_lookup_found: no', Artisan::output());
        self::assertStringContainsString('authentication_user_id: null', Artisan::output());
        self::assertNull($inactive->fresh()->deleted_at);

        $inactive->delete();

        $exitCode = Artisan::call('arna:diagnose-admin-login-lookup');

        self::assertSame(0, $exitCode, Artisan::output());
        self::assertStringContainsString('raw_query_found: yes', Artisan::output());
        self::assertStringContainsString('eloquent_query_found: no', Artisan::output());
        self::assertStringContainsString('authentication_lookup_found: no', Artisan::output());
    }
}
