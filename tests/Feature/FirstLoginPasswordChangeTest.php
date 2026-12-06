<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class FirstLoginPasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_user_can_login_with_the_temporary_password_and_receives_the_change_required_flag(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create([
            'password' => Hash::make('Arna@2019'),
            'default_tenant_id' => $tenant->id,
            'must_change_password' => true,
        ]);
        $user->tenants()->attach($tenant->id);

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Arna@2019',
            'tenant_id' => $tenant->id,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.must_change_password', true)
            ->assertJsonPath('data.token_type', 'Bearer');

        $token = $response->json('data.token');
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/profile')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'AUTH_PASSWORD_CHANGE_REQUIRED');
    }

    #[Test]
    public function temporary_password_accounts_are_blocked_from_normal_api_routes(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('Arna@2019'),
            'must_change_password' => true,
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/profile')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'AUTH_PASSWORD_CHANGE_REQUIRED');
    }

    #[Test]
    public function first_login_password_change_updates_password_and_clears_the_flag(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('Arna@2019'),
            'must_change_password' => true,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/auth/password/change', [
                'current_password' => 'Arna@2019',
                'password' => 'MaaleArna!Secure2026',
                'password_confirmation' => 'MaaleArna!Secure2026',
            ])
            ->assertOk()
            ->assertJsonPath('data.must_change_password', false)
            ->assertJsonPath('data.login_required', true);

        $user->refresh();

        $this->assertFalse((bool) $user->must_change_password);
        $this->assertTrue(Hash::check('MaaleArna!Secure2026', $user->password));
        $this->assertFalse(Hash::check('Arna@2019', $user->password));
    }

    #[Test]
    public function incorrect_temporary_password_does_not_change_account_credentials(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('Arna@2019'),
            'must_change_password' => true,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/auth/password/change', [
                'current_password' => 'incorrect',
                'password' => 'MaaleArna!Secure2026',
                'password_confirmation' => 'MaaleArna!Secure2026',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'AUTH_INVALID_CREDENTIALS');

        $user->refresh();

        $this->assertTrue((bool) $user->must_change_password);
        $this->assertTrue(Hash::check('Arna@2019', $user->password));
    }
}
