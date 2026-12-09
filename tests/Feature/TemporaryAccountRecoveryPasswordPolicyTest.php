<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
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
    public function recovery_rejects_passwords_shorter_than_six_characters(): void
    {
        $user = User::factory()->create(['email' => 'temporary-recovery-short@example.test', 'is_active' => true]);\n        $originalPasswordHash = $user->password;\n\n        $response = $this->from('/temporary-account-recovery')->post('/temporary-account-recovery', [
            'email' => 'temporary-recovery-policy@example.test',
            'token' => str_repeat('a', 64),
            'password' => '12345',
            'password_confirmation' => '12345',
        ]);

        $response->assertRedirect('/temporary-account-recovery')
            ->assertSessionHasErrors(['password']);

        $this->assertSame($originalPasswordHash, $user->fresh()->password);
    }
}
