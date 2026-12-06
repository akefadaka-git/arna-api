<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use MaaleArna\Arna\Core\Auth\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AccountOnboardingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function first_login_user_is_blocked_from_normal_authenticated_routes(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
            'onboarding_required' => true,
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/auth/sessions');

        $response->assertForbidden()
            ->assertJsonPath('error.code', 'AUTH_ONBOARDING_REQUIRED');
    }

    #[Test]
    public function first_login_user_can_read_and_complete_their_own_profile(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
            'onboarding_required' => true,
            'first_name_en' => 'Existing',
            'father_name_en' => 'Value',
            'first_name_am' => null,
            'father_name_am' => null,
            'address' => null,
            'phone' => '+251911000001',
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/onboarding/profile')
            ->assertOk()
            ->assertJsonPath('data.onboarding_required', true)
            ->assertJsonPath('data.profile.first_name_en', 'Existing');

        $this->postJson('/api/onboarding/profile', [
            'first_name_en' => 'Attempted overwrite',
            'first_name_am' => 'የመጀመሪያ ስም',
            'father_name_am' => 'የአባት ስም',
            'address' => 'Maale',
            'phone' => '+251900000000',
        ])->assertOk()
            ->assertJsonPath('data.onboarding_required', false);

        $user->refresh();
        $this->assertSame('Existing', $user->first_name_en);
        $this->assertSame('የመጀመሪያ ስም', $user->first_name_am);
        $this->assertSame('የአባት ስም', $user->father_name_am);
        $this->assertSame('Maale', $user->address);
        $this->assertSame('+251911000001', $user->phone);
        $this->assertFalse($user->onboarding_required);
    }

    #[Test]
    public function incomplete_required_name_fields_do_not_clear_onboarding(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
            'onboarding_required' => true,
            'first_name_am' => null,
            'first_name_en' => null,
            'father_name_am' => null,
            'father_name_en' => null,
        ]);

        Sanctum::actingAs($user);

        $this->postJson('/api/onboarding/profile', [
            'first_name_am' => 'Only first name',
        ])->assertUnprocessable();

        $this->assertTrue($user->fresh()->onboarding_required);
    }
}
