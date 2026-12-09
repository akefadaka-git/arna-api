<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Hash;
use Illuminate\\Support\\Facades\\Mail;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Auth\\Services\\DeviceSessionService;
use MaaleArna\\Arna\\Core\\Domains\\Shareholder\\Models\\Shareholder;
use MaaleArna\\Arna\\Core\\Tenancy\\Models\\Tenant;
use PHPUnit\\Framework\\Attributes\\DataProvider;
use PHPUnit\\Framework\\Attributes\\Test;
use Tests\\TestCase;

/**
 * End-to-end compatibility coverage for every supported login identifier
 * across password, recognized-device PIN, and OTP authenticator login.
 *
 * The legacy shareholder number is exercised as a compatibility alias of
 * the shareholder-number identifier, not as an independent identifier type.
 */
final class LoginIdentifierAuthenticationMethodsTest extends TestCase
{
    use RefreshDatabase;

    public static function supportedIdentifiers(): array
    {
        return [
            'email' => ['email'],
            'username' => ['username'],
            'phone' => ['phone'],
            'shareholder number' => ['shareholder_number'],
            'legacy shareholder alias' => ['shareholder_legacy_alias'],
            'employee number' => ['employee_number'],
            'wallet account number' => ['wallet_account_number'],
        ];
    }

    #[Test]
    #[DataProvider('supportedIdentifiers')]
    public function password_login_accepts_each_supported_identifier(string $kind): void
    {
        [$user, $tenant, $identifier] = $this->makeIdentity($kind);

        $this->postJson('/api/login', [
            'email' => $identifier,
            'password' => 'Password123!',
            'tenant_id' => $tenant->id,
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.token_type', 'Bearer');
    }

    #[Test]
    #[DataProvider('supportedIdentifiers')]
    public function recognized_device_pin_login_accepts_each_supported_identifier(string $kind): void
    {
        [$user, $tenant, $identifier] = $this->makeIdentity($kind);

        $installationId = 'android-installation-' . str_pad(substr($kind, 0, 8), 8, 'x');
        $initial = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Password123!',
            'tenant_id' => $tenant->id,
            'client_type' => 'android',
            'device_installation_id' => $installationId,
            'device_label' => 'ARNA Android test',
            'app_version' => 'test',
        ])->assertOk();

        $sessionId = $initial->json('data.session_id');
        self::assertIsString($sessionId);
        app(DeviceSessionService::class)->enrollPin($user->fresh(), $sessionId, '482951');

        $this->postJson('/api/login/pin', [
            'identifier' => $identifier,
            'pin' => '482951',
            'device_installation_id' => $installationId,
            'tenant_id' => $tenant->id,
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.session_id', $sessionId)
            ->assertJsonPath('data.token_type', 'Bearer');
    }

    #[Test]
    #[DataProvider('supportedIdentifiers')]
    public function otp_authenticator_login_accepts_each_supported_identifier(string $kind): void
    {
        [$user, $tenant, $identifier] = $this->makeIdentity($kind);
        Mail::fake();

        $challenge = $this->postJson('/api/login/otp/challenge', [
            'identifier' => $identifier,
            'tenant_id' => $tenant->id,
            'channel' => 'email',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.challenge_required', true);

        $challengeToken = $challenge->json('data.challenge_token');
        self::assertIsString($challengeToken);
        self::assertSame(64, strlen($challengeToken));

        // Mail is faked; replace only the stored digest with a deterministic
        // test code so the actual verifier, one-time grant, and login endpoint
        // are exercised without exposing or logging a real OTP.
        DB::table('auth_step_up_challenges')
            ->where('challenge_hash', hash('sha256', $challengeToken))
            ->update(['code_hash' => Hash::make('123456')]);

        $this->postJson('/api/login/authenticator', [
            'identifier' => $identifier,
            'tenant_id' => $tenant->id,
            'authenticator' => 'otp',
            'code' => '123456',
            'challenge_token' => $challengeToken,
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.token_type', 'Bearer');
    }

    /**
     * Create a tenant member with all core identity fields and one additional
     * domain identity record for the requested identifier category.
     *
     * @return array{0: User, 1: Tenant, 2: string}
     */
    private function makeIdentity(string $kind): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $suffix = str_replace('_', '-', $kind);
        $user = User::factory()->create([
            'email' => 'auth-' . $suffix . '@example.test',
            'username' => 'auth-' . $suffix,
            'phone' => '+251911234567',
            'password' => Hash::make('Password123!'),
            'default_tenant_id' => $tenant->id,
            'is_active' => true,
            'email_verified_at' => now(),
            'last_login_at' => now()->subDay(),
        ]);
        $user->tenants()->attach($tenant->id, [
            'joined_at' => now(),
            'status' => 'active',
        ]);

        $identifier = match ($kind) {
            'email' => $user->email,
            'username' => $user->username,
            'phone' => $user->phone,
            'shareholder_number' => 'SH-AUTH-000001',
            'shareholder_legacy_alias' => 'SH-AUTH-0001',
            'employee_number' => 'EMP-AUTH-000001',
            'wallet_account_number' => 'WAL-AUTH-000001',
            default => throw new \\InvalidArgumentException('Unsupported test identifier.'),
        };

        if (in_array($kind, ['shareholder_number', 'shareholder_legacy_alias', 'wallet_account_number'], true)) {
            $shareholder = Shareholder::create([
                'tenant_id' => $tenant->id,
                'shareholder_type' => 'individual',
                'first_name_en' => 'Authentication Test',
                'user_id' => $user->id,
                'is_active' => true,
            ]);

            if ($kind === 'shareholder_number') {
                $shareholder->forceFill(['shareholder_number' => $identifier])->save();
            } elseif ($kind === 'shareholder_legacy_alias') {
                $shareholder->forceFill(['shareholder_number' => 'SH-AUTH-000001'])->save();
                DB::table('shareholder_legacy_aliases')->insert([
                    'tenant_id' => $tenant->id,
                    'legacy_number' => $identifier,
                    'legacy_number_key' => $identifier,
                    'source_system' => 'authentication-test',
                    'source_record_key' => (string) $shareholder->id,
                    'shareholder_id' => $shareholder->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $walletId = (int) DB::table('wallets')->insertGetId([
                    'tenant_id' => $tenant->id,
                    'shareholder_id' => $shareholder->id,
                    'currency' => 'ETB',
                    'current_balance' => '0.0000',
                    'is_active' => true,
                    'opened_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('wallet_account_identifiers')->insert([
                    'tenant_id' => $tenant->id,
                    'wallet_id' => $walletId,
                    'account_number' => $identifier,
                    'is_active' => true,
                    'deleted_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if ($kind === 'employee_number') {
            DB::table('employees')->insert([
                'tenant_id' => $tenant->id,
                'employee_number' => $identifier,
                'user_id' => $user->id,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return [$user, $tenant, $identifier];
    }
}
