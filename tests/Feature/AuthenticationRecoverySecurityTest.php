<?php

declare(strict_types=1);

// Regression coverage for signed verification and target-bound administrator recovery.

namespace Tests\Feature;

use Database\Seeders\Support\UserAttacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Auth\Services\TotpMfaService;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AuthenticationRecoverySecurityTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function email_verification_rejects_unsigned_and_expired_links(): void
    {
        $user = User::factory()->create([
            'email' => 'signed-verification@example.test',
            'email_verified_at' => null,
        ]);

        $this->getJson('/api/verify-email/'.$user->id.'/'.sha1($user->email))
            ->assertForbidden();

        $expired = URL::temporarySignedRoute(
            'api.auth.verify-email',
            now()->subMinute(),
            ['id' => $user->id, 'hash' => sha1($user->email)],
        );

        $this->getJson($expired)->assertForbidden();
        $this->assertNull($user->fresh()->email_verified_at);
    }

    #[Test]
    public function a_valid_signed_email_verification_link_marks_the_address_verified(): void
    {
        $user = User::factory()->create([
            'email' => 'valid-verification@example.test',
            'email_verified_at' => null,
        ]);

        $url = URL::temporarySignedRoute(
            'api.auth.verify-email',
            now()->addMinutes(5),
            ['id' => $user->id, 'hash' => sha1($user->email)],
        );

        $this->getJson($url)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    #[Test]
    public function super_admin_can_issue_target_bound_single_use_recovery_token_after_two_factor_step_up(): void
    {
        // Freeze the TOTP counter so the two adjacent factors cannot cross a 30-second boundary.
        $this->travelTo(now()->startOfMinute()->addSeconds(30));

        $tenant = Tenant::factory()->create(['is_active' => true]);
        $admin = User::factory()->create([
            'email' => 'recovery-admin@example.test',
            'password' => Hash::make('AdminPassword!234'),
            'default_tenant_id' => $tenant->id,
            'email_verified_at' => now(),
        ]);
        $admin->tenants()->attach($tenant->id, ['joined_at' => now(), 'status' => 'active']);

        $role = Role::create([
            'name_am' => 'ከፍተኛ አስተዳዳሪ',
            'name_en' => 'Super Administrator',
            'slug' => 'super_admin',
            'description_am' => 'የፕላትፎርም አስተዳዳሪ',
            'description_en' => 'Platform administrator',
            'scope' => 'platform',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $admin->roles()->attach($role->id, ['assigned_at' => now(), 'assigned_by' => null]);

        $target = User::factory()->create([
            'email' => 'recovery-target@example.test',
            'default_tenant_id' => $tenant->id,
        ]);
        $target->tenants()->attach($tenant->id, ['joined_at' => now(), 'status' => 'active']);
        $target->createToken('pre-recovery-session', ['*']);

        $totp = app(TotpMfaService::class);
        $enrollment = $totp->beginEnrollment($admin);
        $this->assertNotNull($totp->confirmEnrollment($admin, $this->currentTotp($enrollment['secret'])));
        // Use a distinct TOTP time step for step-up so replay protection is tested deterministically.
        $this->travelTo(now()->addSeconds(30));
        $this->assertTrue($totp->isEnabled($admin->fresh()));

        $this->assertTrue(Hash::check('AdminPassword!234', $admin->fresh()->password));
        $this->actingAs($admin->fresh(), 'sanctum');

        $context = ['target_user_id' => (string) $target->id];
        $grant = $this->postJson('/api/auth/step-up/verify', [
            'action' => 'critical_admin_action',
            'context' => $context,
            'authenticator' => 'google_authenticator',
            'code' => $this->currentTotp($enrollment['secret']),
            'knowledge_factor_type' => 'password',
            'knowledge_proof' => 'AdminPassword!234',
        ])->assertOk()->json('data.step_up_token');

        $this->assertIsString($grant);

        $issued = $this->postJson('/api/admin/users/'.$target->id.'/password-recovery-token', [
            'step_up_token' => $grant,
        ])->assertOk()->assertJsonPath('data.single_use', true);

        $recoveryToken = $issued->json('data.recovery_token');
        $this->assertIsString($recoveryToken);
        $this->assertNotSame($admin->email, $issued->json('data.email'));

        $this->postJson('/api/password/admin-recovery', [
            'email' => $target->email,
            'token' => $recoveryToken,
            'password' => 'RecoveredPassword!234',
            'password_confirmation' => 'RecoveredPassword!234',
        ])->assertOk()->assertJsonPath('data.password_reset', true);

        $this->assertTrue(Hash::check('RecoveredPassword!234', $target->fresh()->password));
        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_type' => $target->getMorphClass(),
            'tokenable_id' => $target->id,
            'name' => 'pre-recovery-session',
        ]);

        $this->postJson('/api/password/admin-recovery', [
            'email' => $target->email,
            'token' => $recoveryToken,
            'password' => 'ReplayPassword!234',
            'password_confirmation' => 'ReplayPassword!234',
        ])->assertUnprocessable();

        $this->assertFalse(Hash::check('ReplayPassword!234', $target->fresh()->password));
    }

    #[Test]
    public function recovery_grant_for_one_target_cannot_be_reused_for_another_target(): void
    {
        // Freeze the TOTP counter so the two adjacent factors cannot cross a 30-second boundary.
        $this->travelTo(now()->startOfMinute()->addSeconds(30));

        $tenant = Tenant::factory()->create(['is_active' => true]);
        $admin = User::factory()->create([
            'password' => Hash::make('AdminPassword!234'),
            'default_tenant_id' => $tenant->id,
        ]);
        $admin->tenants()->attach($tenant->id, ['joined_at' => now(), 'status' => 'active']);

        $role = Role::create([
            'name_am' => 'ከፍተኛ አስተዳዳሪ',
            'name_en' => 'Super Administrator',
            'slug' => 'super_admin',
            'description_am' => 'የፕላትፎርም አስተዳዳሪ',
            'description_en' => 'Platform administrator',
            'scope' => 'platform',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $admin->roles()->attach($role->id, ['assigned_at' => now(), 'assigned_by' => null]);

        $firstTarget = User::factory()->create();
        $secondTarget = User::factory()->create();

        $totp = app(TotpMfaService::class);
        $enrollment = $totp->beginEnrollment($admin);
        $this->assertNotNull($totp->confirmEnrollment($admin, $this->currentTotp($enrollment['secret'])));
        $this->assertTrue($totp->isEnabled($admin->fresh()));
        // Use a distinct TOTP time step for step-up so replay protection is tested deterministically.
        $this->travelTo(now()->addSeconds(30));
        $this->actingAs($admin->fresh(), 'sanctum');

        $grant = $this->postJson('/api/auth/step-up/verify', [
            'action' => 'critical_admin_action',
            'context' => ['target_user_id' => (string) $firstTarget->id],
            'authenticator' => 'google_authenticator',
            'code' => $this->currentTotp($enrollment['secret']),
            'knowledge_factor_type' => 'password',
            'knowledge_proof' => 'AdminPassword!234',
        ])->assertOk()->json('data.step_up_token');

        $this->postJson('/api/admin/users/'.$secondTarget->id.'/password-recovery-token', [
            'step_up_token' => $grant,
        ])->assertForbidden();

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $secondTarget->email]);
    }

    private function currentTotp(string $secret, int $stepOffset = 0): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $buffer = 0;
        $bits = 0;
        $key = '';
        foreach (str_split($secret) as $char) {
            $buffer = ($buffer << 5) | strpos($alphabet, $char);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $key .= chr(($buffer >> $bits) & 0xff);
                $buffer &= (1 << $bits) - 1;
            }
        }

        $counter = intdiv(now()->timestamp, 30) + $stepOffset;
        $hash = hash_hmac('sha1', pack('N2', 0, $counter), $key, true);
        $offset = ord($hash[19]) & 0x0f;
        $binary = ((ord($hash[$offset]) & 0x7f) << 24)
            | ((ord($hash[$offset + 1]) & 0xff) << 16)
            | ((ord($hash[$offset + 2]) & 0xff) << 8)
            | (ord($hash[$offset + 3]) & 0xff);

        return str_pad((string) ($binary % 1_000_000), 6, '0', STR_PAD_LEFT);
    }
}
