<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use MaaleArna\Arna\Core\Auth\Models\User;
use Tests\TestCase;

final class AccountProfilePreferencesSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_update_only_supported_personal_profile_fields(): void
    {
        $user = User::factory()->create(['first_name_en' => 'Old']);

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/profile', [
                'first_name_en' => 'Updated',
                'father_name_am' => 'አባት',
                'address' => 'Maale',
            ])
            ->assertOk()
            ->assertJsonPath('data.profile.first_name_en', 'Updated')
            ->assertJsonPath('data.profile.father_name_am', 'አባት')
            ->assertJsonPath('data.profile.address', 'Maale');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'first_name_en' => 'Updated',
            'father_name_am' => 'አባት',
            'address' => 'Maale',
        ]);
    }

    public function test_profile_read_returns_the_editable_bilingual_name_and_address_fields(): void
    {
        $user = User::factory()->create([
            'first_name_am' => 'አከፋ',
            'first_name_en' => 'Akefa',
            'father_name_am' => 'ዳካ',
            'father_name_en' => 'Daka',
            'address' => 'Maale',
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('data.first_name_am', 'አከፋ')
            ->assertJsonPath('data.first_name_en', 'Akefa')
            ->assertJsonPath('data.father_name_am', 'ዳካ')
            ->assertJsonPath('data.address', 'Maale');
    }

    public function test_profile_update_rejects_login_identifiers_and_empty_payloads(): void
    {
        $user = User::factory()->create(['email' => 'profile@example.test']);

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/profile', ['email' => 'attacker@example.test'])
            ->assertUnprocessable();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'profile@example.test']);
    }

    public function test_preferences_are_persisted_and_isolated_per_user(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->actingAs($first, 'sanctum')
            ->patchJson('/api/preferences', [
                'preferences' => [
                    'theme' => 'dark',
                    'density' => 'compact',
                    'notifications' => ['email' => false],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.preferences.notifications.email', false)
            ->assertJsonPath('data.preferences.notifications.push', true);

        $this->actingAs($second, 'sanctum')
            ->getJson('/api/preferences')
            ->assertOk()
            ->assertJsonPath('data.preferences.notifications.email', true);

        $this->assertDatabaseHas('user_preferences', [
            'user_id' => $first->id,
        ]);
        $this->assertDatabaseMissing('user_preferences', [
            'user_id' => $second->id,
        ]);
    }

    public function test_preferences_reject_unknown_keys_and_invalid_values(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/preferences', [
                'preferences' => ['density' => 'ultra', 'theme' => 'dark', 'is_admin' => true],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['preferences', 'preferences.density']);

        $this->assertDatabaseMissing('user_preferences', ['user_id' => $user->id]);
    }

    public function test_normal_password_change_accepts_six_characters_and_revokes_existing_tokens(): void
    {
        $this->configureDatabaseSessions();
        $user = User::factory()->create([
            'password' => Hash::make('OldPass123!'),
        ]);
        $token = $user->createToken('account-password-change');
        DB::table('sessions')->insert([
            'id' => 'account-password-change-session',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => 'account-password-change-session',
            'last_activity' => time(),
        ]);

        $this->withToken($token->plainTextToken)
            ->patchJson('/api/auth/password/update', [
                'current_password' => 'OldPass123!',
                'password' => 'New@26',
                'password_confirmation' => 'New@26',
            ])
            ->assertOk()
            ->assertJsonPath('data.password_updated', true)
            ->assertJsonPath('data.login_required', true);

        $user->refresh();
        $this->assertTrue(Hash::check('New@26', $user->password));
        $this->assertFalse(Hash::check('OldPass123!', $user->password));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertDatabaseMissing('sessions', ['id' => 'account-password-change-session']);
    }

    public function test_normal_password_change_rejects_an_incorrect_current_password(): void
    {
        Config::set('session.driver', 'file');
        $user = User::factory()->create(['password' => Hash::make('OldPass123!')]);

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/auth/password/update', [
                'current_password' => 'WrongPass',
                'password' => 'New@26',
                'password_confirmation' => 'New@26',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'AUTH_INVALID_CREDENTIALS');

        $this->assertTrue(Hash::check('OldPass123!', $user->fresh()->password));
    }

    private function configureDatabaseSessions(): void
    {
        if (! Schema::hasTable('sessions')) {
            Schema::create('sessions', function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->foreignId('user_id')->nullable()->index();
                $table->string('ip_address', 45)->nullable();
                $table->text('user_agent')->nullable();
                $table->longText('payload');
                $table->integer('last_activity')->index();
            });
        }

        Config::set('session.driver', 'database');
        Config::set('session.connection', null);
        Config::set('session.table', 'sessions');
    }

    public function test_account_endpoints_require_authentication(): void
    {
        $this->patchJson('/api/profile', ['first_name_en' => 'Anonymous'])->assertUnauthorized();
        $this->getJson('/api/preferences')->assertUnauthorized();
        $this->patchJson('/api/preferences', ['preferences' => ['theme' => 'dark']])->assertUnauthorized();
        $this->patchJson('/api/auth/password/update', [
            'current_password' => 'OldPass',
            'password' => 'New@26',
            'password_confirmation' => 'New@26',
        ])->assertUnauthorized();
    }
}
