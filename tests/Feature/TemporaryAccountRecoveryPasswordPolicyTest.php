<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Hash;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class TemporaryAccountRecoveryPasswordPolicyTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function recovery_page_advertises_six_character_minimum_and_independent_visibility_controls(): void
    {
        $user = User::factory()->create([
            'email' => 'temporary-recovery-policy@example.test',
            'is_active' => true,
        ]);
        $token = Password::broker('users')->createToken($user);

        $response = $this->get('/temporary-account-recovery?'.http_build_query([
            'token' => $token,
            'email' => $user->email,
        ]));

        $response->assertOk()
            ->assertSee('minlength="6"', false)
            ->assertSee('New password', false)
            ->assertSee('data-toggle="password"', false)
            ->assertSee('data-toggle="password_confirmation"', false)
            ->assertDontSee('minlength="12"', false)
            ->assertDontSee('12+ characters', false);
    }

    #[Test]
    public function recovery_accepts_a_six_character_password_before_token_verification(): void
    {
        $user = User::factory()->create([
            'email' => 'temporary-recovery-six@example.test',
            'is_active' => true,
        ]);

        $response = $this->post('/temporary-account-recovery', [
            'email' => $user->email,
            'token' => 'invalid-token-for-policy-test-123456',
            'password' => 'abc123',
            'password_confirmation' => 'abc123',
        ]);

        // The six-character password passes request validation; the deliberately
        // invalid token is the only reason recovery is rejected.
        $response->assertUnprocessable()
            ->assertInvalid(['token'])
            ->assertJsonMissingPath('errors.password');
    }

    #[Test]
    public function a_password_set_through_temporary_recovery_authenticates_through_the_normal_login_endpoint(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create([
            'email' => 'recovered-login@example.test',
            'default_tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $user->tenants()->attach($tenant->id, [
            'joined_at' => now(),
            'status' => 'active',
        ]);
        $token = Password::broker('users')->createToken($user);
        $newPassword = 'RecoveredLogin2026!';

        $this->post('/temporary-account-recovery', [
            'email' => $user->email,
            'token' => $token,
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ])->assertRedirect(route('temporary-account-recovery.complete'));

        self::assertTrue(Hash::check($newPassword, $user->fresh()->password));

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => $newPassword,
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.token_type', 'Bearer');
    }

    #[Test]
    public function recovery_rejects_passwords_shorter_than_six_characters(): void
    {
        $user = User::factory()->create([
            'email' => 'temporary-recovery-short@example.test',
            'is_active' => true,
        ]);
        $originalPasswordHash = $user->password;

        $response = $this->post('/temporary-account-recovery', [
            'email' => $user->email,
            'token' => str_repeat('a', 64),
            'password' => '12345',
            'password_confirmation' => '12345',
        ]);

        $response->assertUnprocessable()
            ->assertInvalid(['password']);

        $this->assertSame($originalPasswordHash, $user->fresh()->password);
    }
}
