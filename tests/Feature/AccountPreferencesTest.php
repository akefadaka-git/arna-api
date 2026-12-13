<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Auth\Models\User;
use Tests\TestCase;

final class AccountPreferencesTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_receives_notification_preference_defaults(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/preferences')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.preferences.notifications.in_app_unread_only', false)
            ->assertJsonPath('data.preferences.density', 'comfortable');
    }

    public function test_unread_only_preference_is_persisted_and_other_preferences_are_preserved(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/preferences', [
                'preferences' => [
                    'notifications' => ['in_app_unread_only' => true],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.preferences.notifications.in_app_unread_only', true)
            ->assertJsonPath('data.preferences.notifications.email', true)
            ->assertJsonPath('data.preferences.notifications.push', true)
            ->assertJsonPath('data.preferences.density', 'comfortable');

        $this->assertDatabaseHas('user_preferences', [
            'user_id' => $user->id,
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/preferences')
            ->assertOk()
            ->assertJsonPath('data.preferences.notifications.in_app_unread_only', true);
    }

    public function test_notification_preferences_are_isolated_per_authenticated_user(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->actingAs($first, 'sanctum')
            ->patchJson('/api/preferences', [
                'preferences' => [
                    'notifications' => ['in_app_unread_only' => true],
                ],
            ])
            ->assertOk();

        $this->actingAs($second, 'sanctum')
            ->getJson('/api/preferences')
            ->assertOk()
            ->assertJsonPath('data.preferences.notifications.in_app_unread_only', false);
    }

    public function test_unread_only_preference_requires_a_boolean(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/preferences', [
                'preferences' => [
                    'notifications' => ['in_app_unread_only' => 'yes'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('preferences.notifications.in_app_unread_only');
    }

    public function test_preferences_require_authentication(): void
    {
        $this->getJson('/api/preferences')->assertUnauthorized();
        $this->patchJson('/api/preferences', [
            'preferences' => ['notifications' => ['in_app_unread_only' => true]],
        ])->assertUnauthorized();
    }
}
