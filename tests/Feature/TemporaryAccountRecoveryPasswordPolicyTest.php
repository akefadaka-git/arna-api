<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use MaaleArna\Arna\Core\Auth\Models\User;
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
