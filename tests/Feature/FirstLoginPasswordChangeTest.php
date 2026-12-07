<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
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

        $user = User::factory()->create([
            'password' => Hash::make('Arna@2019'),
            'must_change_password' => true,
        ]);
        $token = $user->createToken('first-login-existing-token');
        DB::table('sessions')->insert([
            'id' => 'first-login-password-change-session',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => 'first-login-session-payload',
            'last_activity' => time(),
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/auth/password/change', [
                'current_password' => 'Arna@2019',
                'password' => 'New@26',
                'password_confirmation' => 'New@26',
            ])
            ->assertOk()
            ->assertJsonPath('data.must_change_password', false)
            ->assertJsonPath('data.login_required', true);

        $user->refresh();

        $this->assertFalse((bool) $user->must_change_password);
        $this->assertTrue(Hash::check('New@26', $user->password));
        $this->assertFalse(Hash::check('Arna@2019', $user->password));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertDatabaseMissing('sessions', ['id' => 'first-login-password-change-session']);
    }

    #[Test]
    public function bulk_reset_command_rotates_all_non_deleted_users_and_revokes_sessions(): void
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
        Config::set('arna_security.initial_temporary_password', 'Arna@2019');

        $user = User::factory()->create([
            'password' => Hash::make('OldIndividualPassword!2026'),
            'must_change_password' => false,
        ]);
        $token = $user->createToken('existing-session');

        DB::table('sessions')->insert([
            'id' => 'first-login-reset-test-session',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => 'test-session-payload',
            'last_activity' => time(),
        ]);

        $exitCode = Artisan::call('arna:users:reset-passwords-for-first-login', [
            '--apply' => true,
            '--force' => true,
        ]);

        $this->assertSame(0, $exitCode, Artisan::output());

        $user->refresh();
        $this->assertTrue((bool) $user->must_change_password);
        $this->assertTrue(Hash::check('Arna@2019', $user->password));
        $this->assertFalse(Hash::check('OldIndividualPassword!2026', $user->password));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertDatabaseMissing('sessions', ['id' => 'first-login-reset-test-session']);
    }

    #[Test]
    public function a_six_character_new_password_is_accepted(): void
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

        $user = User::factory()->create([
            'password' => Hash::make('Arna@2019'),
            'must_change_password' => true,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/auth/password/change', [
                'current_password' => 'Arna@2019',
                'password' => 'New@26',
                'password_confirmation' => 'New@26',
            ])
            ->assertOk();

        $user->refresh();
        $this->assertTrue(Hash::check('New@26', $user->password));
    }

    #[Test]
    public function passwords_shorter_than_six_characters_are_rejected(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('Arna@2019'),
            'must_change_password' => true,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/auth/password/change', [
                'current_password' => 'Arna@2019',
                'password' => 'Ab@12',
                'password_confirmation' => 'Ab@12',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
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
                'password' => 'New@26',
                'password_confirmation' => 'New@26',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'AUTH_INVALID_CREDENTIALS');

        $user->refresh();

        $this->assertTrue((bool) $user->must_change_password);
        $this->assertTrue(Hash::check('Arna@2019', $user->password));
    }
}
