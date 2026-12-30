<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * AuthenticationLifecycleTest
 *
 * Comprehensive test suite for the complete authentication lifecycle of the ARNA API.
 *
 * This suite verifies:
 * - Login with valid/invalid credentials and tenant access
 * - Logout and token revocation (including cache blacklist)
 * - Token refresh (including cache blacklist)
 * - Password reset request and reset with valid/invalid tokens
 * - Email verification (verify and resend)
 * - Account deactivation (inactive users cannot log in)
 * - Registration with automatic login and duplicate email handling
 * - Unauthenticated access to protected routes
 * - Authenticated profile access
 *
 * All tests use the `RefreshDatabase` trait to ensure a clean database state
 * for each test, and the `WithFaker` trait for generating test data.
 *
 * -----------------------------------------------------------------------------
 * Envelope contract (Phase 2A CR-003a / CR-021a)
 * -----------------------------------------------------------------------------
 * The `/api/user` endpoint returns the canonical ARNA envelope:
 *
 *     { "success": true, "data": { "id": …, "name": …, "email": …, … } }
 *
 * Individual user fields are nested under `data`. The assertion in
 * `a_user_can_login_with_valid_credentials()` uses `assertJsonPath('data.email', …)`
 * accordingly. This file was previously asserting a root-level `email` field;
 * CR-021a aligns it with the current envelope.
 *
 * -----------------------------------------------------------------------------
 * Password reset neutrality (v1.2.1)
 * -----------------------------------------------------------------------------
 * The two password-reset-request tests assert the endpoint's NEUTRAL
 * contract, documented in `AuthController`'s class docblock
 * §"Password reset neutrality":
 *
 *   - A request for a registered email returns 200 with the neutral
 *     message "If an account exists for that email address, a password
 *     reset link has been sent."
 *
 *   - A request for an UNREGISTERED email returns the SAME 200 with the
 *     SAME neutral message. It does NOT return 422, because a 422 keyed
 *     on `email` would leak whether the address is registered.
 *
 * The pair of tests together pins the invariant: identical response
 * shape and status across the two cases, distinguished only by the
 * server-side side effect (a row in `password_reset_tokens` exists only
 * for a registered email).
 *
 * -----------------------------------------------------------------------------
 * Covers authentication lifecycle and API response contracts.
 * @package Tests\Feature
 * @author  ARNA Development Team
 * @version 1.2.2
 */
final class AuthenticationLifecycleTest extends TestCase
{
    use RefreshDatabase;
    use WithFaker;

    /**
     * The tenant used for the primary test user.
     *
     * @var Tenant
     */
    private Tenant $tenant;

    /**
     * The primary test user, active and email-verified.
     *
     * @var User
     */
    private User $user;

    // =========================================================================
    // Setup
    // =========================================================================

    /**
     * Set up the test environment before each test.
     *
     * Creates a tenant and a user with known credentials, and attaches
     * the user to the tenant. This provides a consistent baseline for
     * all authentication tests.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Create an active tenant.
        $this->tenant = Tenant::factory()->create(['is_active' => true]);

        // Create a user with a known email, password, and active status.
        $this->user = User::factory()->create([
            'email'             => 'test@example.com',
            'password'          => Hash::make('Password123!'),
            'is_active'         => true,
            'email_verified_at' => now(),
        ]);

        // Attach the user to the tenant so they can log in with tenant context.
        $this->user->tenants()->attach($this->tenant->id);

        // Provide a verified phone recovery channel for OTP password-reset tests.
        $phone = '+251911123456';
        $this->user->forceFill([
            'phone' => $phone,
            'phone_verified_at' => now(),
            'phone_verified_phone_hash' => hash('sha256', $phone),
        ])->save();
    }

    private function fakeOtpDelivery(?string &$sentCode): void
    {
        Config::set('phone-verification.gateway_url', 'https://sms.example.test/send');
        Http::fake(function ($request) use (&$sentCode) {
            preg_match('/code is (\\d{6})/', (string) ($request->data()['message'] ?? ''), $matches);
            $sentCode = $matches[1] ?? null;
            return Http::response(['accepted' => true], 200);
        });
    }

    // =========================================================================
    // Login Tests
    // =========================================================================

    /**
     * Test that a user can log in with valid credentials and tenant context.
     *
     * Verifies:
     * - Response status is 200.
     * - Response structure includes user data, token, and token_type.
     * - Token is valid and can be used to access a protected route.
     *
     * @return void
     */
    #[Test]
    public function a_user_can_login_with_valid_credentials(): void
    {
        // Send login request with valid email, password, and tenant ID.
        $response = $this->postJson('/api/login', [
            'email'     => 'test@example.com',
            'password'  => 'Password123!',
            'tenant_id' => $this->tenant->id,
        ]);

        // Assert response status and structure.
        $response->assertStatus(200);
        $response->assertJsonStructure([
            'success',
            'data' => [
                'user' => ['id', 'name', 'email'],
                'token',
                'token_type',
            ],
        ]);
        $response->assertJson([
            'success' => true,
            'data'    => [
                'user'       => ['email' => 'test@example.com'],
                'token_type' => 'Bearer',
            ],
        ]);

        // Extract token and verify it can access a protected endpoint.
        $token = $response->json('data.token');
        $this->assertNotEmpty($token);

        $protectedResponse = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/user');

        $protectedResponse->assertStatus(200);

        // The `/api/user` endpoint returns the canonical ARNA envelope:
        // {success: true, data: {email: …}}. Assert on the nested path.
        $protectedResponse->assertJsonPath('data.email', 'test@example.com');
    }

    #[Test]
    public function authenticated_user_summary_returns_schema_compatible_active_tenant_summaries(): void
    {
        $this->tenant->forceFill([
            'name_am' => 'ዋና ማኅበር',
            'name_en' => 'Maale Arna Main',
        ])->save();

        $inactiveTenant = Tenant::factory()->create(['is_active' => true]);
        $this->user->tenants()->attach($inactiveTenant->id, [
            'joined_at' => now(),
            'status' => 'inactive',
        ]);

        $this->actingAs($this->user, 'sanctum');
        $response = $this->getJson('/api/user');

        $response->assertOk()
            ->assertJsonPath('data.tenants.0.id', $this->tenant->id)
            ->assertJsonPath('data.tenants.0.slug', $this->tenant->slug)
            ->assertJsonPath('data.tenants.0.name', 'ዋና ማኅበር')
            ->assertJsonPath('data.tenants.0.is_active', true);

        $this->assertCount(1, $response->json('data.tenants'));
    }

    /**
     * Test that a user cannot log in with an incorrect password.
     *
     * Expects a 401 Unauthorized response with the appropriate error code.
     *
     * @return void
     */
    /**
     * The actual login endpoint must resolve a username through the user's
     * active default tenant when neither tenant_id nor trusted tenant context
     * is supplied by the request.
     */
    #[Test]
    public function a_user_can_login_by_username_without_explicit_tenant_using_default_tenant(): void
    {
        $user = User::factory()->create([
            'email' => 'default-tenant-login@example.test',
            'username' => 'akefa',
            'password' => Hash::make('Password123!'),
            'default_tenant_id' => $this->tenant->id,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $user->tenants()->attach($this->tenant->id, [
            'joined_at' => now(),
            'status' => TenantMembership::STATUS_ACTIVE,
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'akefa',
            'password' => 'Password123!',
            'remember' => false,
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.user.id', $user->id);
        $response->assertJsonPath('data.user.email', 'default-tenant-login@example.test');
        $response->assertJsonPath('data.token_type', 'Bearer');
    }

    #[Test]
    public function trusted_request_tenant_cannot_be_overridden_by_login_body_tenant_id(): void
    {
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $this->user->tenants()->attach($otherTenant->id, [
            'joined_at' => now(),
            'status' => TenantMembership::STATUS_ACTIVE,
        ]);

        $response = $this->withHeader('X-Tenant-ID', (string) $this->tenant->id)
            ->postJson('/api/login', [
                'email' => 'test@example.com',
                'password' => 'Password123!',
                'tenant_id' => $otherTenant->id,
            ]);

        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'TENANT_MISMATCH')
            ->assertJsonMissingPath('data.token');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function trusted_tenant_subdomain_cannot_be_overridden_by_login_body_tenant_id(): void
    {
        $subdomainTenant = Tenant::factory()->create([
            'slug' => 'trusted-login-tenant',
            'is_active' => true,
        ]);
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $this->user->tenants()->attach($subdomainTenant->id, [
            'joined_at' => now(),
            'status' => TenantMembership::STATUS_ACTIVE,
        ]);
        $this->user->tenants()->attach($otherTenant->id, [
            'joined_at' => now(),
            'status' => TenantMembership::STATUS_ACTIVE,
        ]);

        // Match the repository's proven Laravel HTTP-host convention:
        // pass an absolute HTTPS URL so Symfony's Request::getHost() sees
        // the tenant subdomain during the real middleware pipeline.
        $response = $this->postJson('https://trusted-login-tenant.maalearna.com.et/api/login', [
            'email' => 'test@example.com',
            'password' => 'Password123!',
            'tenant_id' => $otherTenant->id,
        ]);

        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'TENANT_MISMATCH')
            ->assertJsonMissingPath('data.token');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function invalid_request_tenant_header_cannot_be_rescued_by_login_body_tenant_id(): void
    {
        $response = $this->withHeader('X-Tenant-ID', '999999999')
            ->postJson('/api/login', [
                'email' => 'test@example.com',
                'password' => 'Password123!',
                'tenant_id' => $this->tenant->id,
            ]);

        $response->assertStatus(400)
            ->assertJsonPath('error.code', 'TENANT_REQUIRED')
            ->assertJsonMissingPath('data.token');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function a_user_cannot_login_with_invalid_password(): void
    {
        $response = $this->postJson('/api/login', [
            'email'     => 'test@example.com',
            'password'  => 'WrongPassword!',
            'tenant_id' => $this->tenant->id,
        ]);

        $response->assertStatus(401);
        $response->assertJson([
            'success' => false,
            'error'   => ['code' => 'AUTH_INVALID_CREDENTIALS'],
        ]);
    }

    /**
     * Test that a user cannot log in with a non-existent email.
     *
     * Expects a 401 Unauthorized response with the same error code as invalid
     * credentials to avoid leaking user existence information.
     *
     * @return void
     */
    #[Test]
    public function a_user_cannot_login_with_nonexistent_email(): void
    {
        $response = $this->postJson('/api/login', [
            'email'     => 'nonexistent@example.com',
            'password'  => 'Password123!',
            'tenant_id' => $this->tenant->id,
        ]);

        $response->assertStatus(401);
        $response->assertJson([
            'success' => false,
            'error'   => ['code' => 'AUTH_INVALID_CREDENTIALS'],
        ]);
    }

    /**
     * Test that an inactive user cannot log in.
     *
     * A user with `is_active = false` should be denied access, even with
     * correct credentials. Expects a 401 with the same generic error code.
     *
     * @return void
     */
    #[Test]
    public function an_inactive_user_cannot_login(): void
    {
        // Create an inactive user.
        $inactiveUser = User::factory()->create([
            'email'             => 'inactive@example.com',
            'password'          => Hash::make('Password123!'),
            'is_active'         => false,
            'email_verified_at' => now(),
        ]);
        $inactiveUser->tenants()->attach($this->tenant->id);

        // Attempt login with the inactive user's credentials.
        $response = $this->postJson('/api/login', [
            'email'     => 'inactive@example.com',
            'password'  => 'Password123!',
            'tenant_id' => $this->tenant->id,
        ]);

        $response->assertStatus(401);
        $response->assertJson([
            'success' => false,
            'error'   => ['code' => 'AUTH_INVALID_CREDENTIALS'],
        ]);
    }

    /**
     * Test that a user cannot log in to a tenant they are not a member of.
     *
     * Even with valid credentials, if the user is not a member of the
     * specified tenant, access should be denied with a 403 Forbidden status
     * and a specific tenant access error code.
     *
     * @return void
     */
    #[Test]
    public function a_user_cannot_login_to_a_tenant_they_are_not_a_member_of(): void
    {
        // Create a different tenant that the user does not belong to.
        $otherTenant = Tenant::factory()->create(['is_active' => true]);

        // Attempt login with the user's credentials but the other tenant ID.
        $response = $this->postJson('/api/login', [
            'email'     => 'test@example.com',
            'password'  => 'Password123!',
            'tenant_id' => $otherTenant->id,
        ]);

        $response->assertStatus(403);
        $response->assertJson([
            'success' => false,
            'error'   => ['code' => 'AUTH_TENANT_ACCESS_DENIED'],
        ]);
    }

    // =========================================================================
    // Logout & Token Revocation
    // =========================================================================

    /**
     * Test that a user can log out and their tokens are revoked.
     *
     * After a successful login, the token should work. After logout,
     * the same token should be invalid (401). The token should also
     * be present in the cache blacklist.
     *
     * @return void
     */
    #[Test]
    public function a_user_can_logout_and_tokens_are_revoked(): void
    {
        // Login and obtain a token.
        $loginResponse = $this->postJson('/api/login', [
            'email'     => 'test@example.com',
            'password'  => 'Password123!',
            'tenant_id' => $this->tenant->id,
        ]);
        $token = $loginResponse->json('data.token');

        // Confirm token works before logout.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/user')
            ->assertStatus(200);

        // Logout using the same token.
        $logoutResponse = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/logout');

        $logoutResponse->assertStatus(200);
        $logoutResponse->assertJson([
            'success' => true,
            'message' => 'Successfully logged out.',
        ]);

        // Verify the token has been added to the cache blacklist.
        $hashedToken = hash('sha256', $token);
        $this->assertTrue(
            Cache::has('revoked_token:' . $hashedToken),
            'Token was not added to the revocation cache.'
        );

        // Verify the token is no longer accepted.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/user')
            ->assertStatus(401);
    }

    /**
     * Test that a user can refresh their token.
     *
     * A new token should be generated, the old token should become invalid,
     * and the new token should be usable. The old token should also be
     * blacklisted in the cache.
     *
     * @return void
     */
    #[Test]
    public function a_user_can_refresh_their_token(): void
    {
        // Login and obtain an initial token.
        $loginResponse = $this->postJson('/api/login', [
            'email'     => 'test@example.com',
            'password'  => 'Password123!',
            'tenant_id' => $this->tenant->id,
        ]);
        $oldToken = $loginResponse->json('data.token');

        // Request a token refresh.
        $refreshResponse = $this->withHeader('Authorization', 'Bearer ' . $oldToken)
            ->postJson('/api/token/refresh');

        $refreshResponse->assertStatus(200);
        $refreshResponse->assertJsonStructure([
            'success',
            'data' => ['token', 'token_type'],
        ]);

        $newToken = $refreshResponse->json('data.token');
        $this->assertNotEquals($oldToken, $newToken, 'New token should differ from old token.');

        // Verify the old token has been added to the cache blacklist.
        $hashedOldToken = hash('sha256', $oldToken);
        $this->assertTrue(
            Cache::has('revoked_token:' . $hashedOldToken),
            'Old token was not added to the revocation cache.'
        );

        // Old token should be revoked.
        $this->withHeader('Authorization', 'Bearer ' . $oldToken)
            ->getJson('/api/user')
            ->assertStatus(401);

        // New token should work.
        $this->withHeader('Authorization', 'Bearer ' . $newToken)
            ->getJson('/api/user')
            ->assertStatus(200);
    }

    // =========================================================================
    // Password Reset Tests
    // =========================================================================

    /**
     * Test that a user can request a password reset link.
     *
     * A valid email should trigger the creation of a password reset token
     * and return the neutral success response. The token should exist in
     * the database.
     *
     * The response message is the v1.1.0 NEUTRAL message, documented in
     * `AuthController`'s class docblock §"Password reset neutrality". The
     * endpoint does not disclose whether the email is registered; the
     * neutral message is the same for both cases, and only the server-side
     * side effect (a row in `password_reset_tokens`) distinguishes them.
     *
     * @return void
     */
    #[Test]
    public function a_user_can_request_a_password_recovery_otp(): void
    {
        $sentCode = null;
        $this->fakeOtpDelivery($sentCode);

        $response = $this->postJson('/api/password/email', [
            'identifier' => '+251911123456',
            'channel' => 'sms',
        ])->assertOk()
            ->assertJsonPath('data.challenge_required', true);

        $this->assertIsString($response->json('data.challenge_token'));
        $this->assertNotNull($sentCode);
        $this->assertDatabaseHas('auth_step_up_challenges', [
            'user_id' => $this->user->id,
            'action' => 'password_recovery',
            'challenge_hash' => hash('sha256', $response->json('data.challenge_token')),
        ]);
    }

    #[Test]
    public function a_password_recovery_request_for_a_nonexistent_identifier_is_indistinguishable(): void
    {
        $response = $this->postJson('/api/password/email', [
            'email' => 'nonexistent@example.com',
            'channel' => 'email',
        ])->assertOk()
            ->assertJsonPath('data.challenge_required', true);

        $this->assertIsString($response->json('data.challenge_token'));
        $this->assertDatabaseCount('auth_step_up_challenges', 0);
    }

    #[Test]
    public function a_user_can_reset_password_with_a_verified_otp(): void
    {
        $sentCode = null;
        $this->fakeOtpDelivery($sentCode);

        $challenge = $this->postJson('/api/password/email', [
            'identifier' => '+251911123456',
            'channel' => 'sms',
        ])->assertOk();

        $newPassword = 'NewPassword456!';
        $this->postJson('/api/password/reset', [
            'identifier' => '+251911123456',
            'authenticator' => 'otp',
            'code' => $sentCode,
            'challenge_token' => $challenge->json('data.challenge_token'),
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ])->assertOk()->assertJsonPath('data.password_reset', true);

        $this->user->refresh();
        $this->assertTrue(Hash::check($newPassword, $this->user->password));
        $this->assertFalse(Hash::check('Password123!', $this->user->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'test@example.com']);
    }

    #[Test]
    public function a_user_cannot_reset_password_with_an_invalid_otp_challenge(): void
    {
        $response = $this->postJson('/api/password/reset', [
            'identifier' => '+251911123456',
            'authenticator' => 'otp',
            'code' => '000000',
            'challenge_token' => str_repeat('a', 64),
            'password' => 'NewPassword456!',
            'password_confirmation' => 'NewPassword456!',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['identifier']);
    }

    // =========================================================================
    // Email Verification Tests
    // =========================================================================

    /**
     * Test that a user can verify their email with a valid hash.
     *
     * The hash is the SHA1 of the user's email. On success, `email_verified_at`
     * should be set to the current timestamp.
     *
     * @return void
     */
    #[Test]
    public function a_user_can_verify_their_email_with_valid_hash(): void
    {
        // Create an unverified user.
        $unverifiedUser = User::factory()->create([
            'email'             => 'unverified@example.com',
            'email_verified_at' => null,
            'password'          => Hash::make('Password123!'),
            'is_active'         => true,
        ]);
        $unverifiedUser->tenants()->attach($this->tenant->id);

        // Calculate the expected hash.
        $hash = sha1($unverifiedUser->getEmailForVerification());

        // The verification route requires the expiring signed URL sent by ARNA.
        $url = URL::temporarySignedRoute(
            'api.auth.verify-email',
            now()->addMinutes(5),
            ['id' => $unverifiedUser->id, 'hash' => $hash],
        );
        $response = $this->getJson($url);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'message' => 'Email verified successfully.',
        ]);

        // Confirm that email_verified_at is now set.
        $unverifiedUser->refresh();
        $this->assertNotNull($unverifiedUser->email_verified_at);
    }

    /**
     * Test that a user cannot verify their email with an invalid hash.
     *
     * An incorrect hash should result in a 401 Unauthorized response with
     * the appropriate error code.
     *
     * @return void
     */
    #[Test]
    public function a_user_cannot_verify_email_with_invalid_hash(): void
    {
        $unverifiedUser = User::factory()->create([
            'email'             => 'unverified@example.com',
            'email_verified_at' => null,
            'password'          => Hash::make('Password123!'),
            'is_active'         => true,
        ]);

        // Sign the URL correctly but tamper with the email digest.
        $url = URL::temporarySignedRoute(
            'api.auth.verify-email',
            now()->addMinutes(5),
            ['id' => $unverifiedUser->id, 'hash' => 'invalid-hash'],
        );
        $response = $this->getJson($url);

        $response->assertStatus(401);
        $response->assertJson([
            'success' => false,
            'error'   => ['code' => 'AUTH_INVALID_VERIFICATION_TOKEN'],
        ]);
    }

    /**
     * Test that a user can resend the verification email.
     *
     * For an unverified user, a resend request should succeed and return
     * a success message.
     *
     * @return void
     */
    #[Test]
    public function a_user_can_resend_verification_email(): void
    {
        $unverifiedUser = User::factory()->create([
            'email'             => 'unverified@example.com',
            'email_verified_at' => null,
            'password'          => Hash::make('Password123!'),
            'is_active'         => true,
        ]);

        $response = $this->postJson('/api/verify-email/resend', [
            'email' => 'unverified@example.com',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'message' => 'Verification email resent successfully.',
        ]);
    }

    /**
     * Test that a user cannot resend verification email if already verified.
     *
     * A user whose email is already verified should receive a 400 Bad Request
     * with an appropriate error code.
     *
     * @return void
     */
    #[Test]
    public function a_user_cannot_resend_verification_email_for_already_verified_user(): void
    {
        // The primary user `test@example.com` is already verified.
        $response = $this->postJson('/api/verify-email/resend', [
            'email' => 'test@example.com',
        ]);

        $response->assertStatus(400);
        $response->assertJson([
            'success' => false,
            'error'   => ['code' => 'AUTH_EMAIL_ALREADY_VERIFIED'],
        ]);
    }

    // =========================================================================
    // Protected Route Access
    // =========================================================================

    /**
     * Test that an unauthenticated user cannot access protected routes.
     *
     * A request to a protected endpoint without a valid token should result
     * in a 401 Unauthorized response with the canonical ARNA error code
     * `AUTH_UNAUTHENTICATED`.
     *
     * Prior to D-15, the middleware threw Laravel's own
     * `Illuminate\Auth\AuthenticationException`, which the canonical
     * renderer mapped to the code `UNAUTHENTICATED`. That string had no
     * `AUTH_` prefix and was the only 401 code in the platform not drawn
     * from the `MaaleArna\Arna\Core\Exceptions\AuthenticationException`
     * taxonomy. D-15 aligned the middleware's exception family with the
     * rest of ARNA, so both this HTTP-layer path and the application-
     * layer paths now produce canonical `AUTH_*` codes. See the class
     * docblock §"Revision history" for the full rationale.
     *
     * @return void
     */
    #[Test]
    public function unauthenticated_user_cannot_access_protected_routes(): void
    {
        $response = $this->getJson('/api/user');
        $response->assertStatus(401);
        $response->assertJson([
            'success' => false,
            'error'   => ['code' => 'AUTH_UNAUTHENTICATED'],
        ]);
    }

    /**
     * Test that an authenticated user can access their profile.
     *
     * A valid token should grant access to the `/api/profile` endpoint,
     * returning the full user profile including tenants, roles, and permissions.
     *
     * @return void
     */
    #[Test]
    public function authenticated_user_can_access_their_profile(): void
    {
        // Login and get token.
        $loginResponse = $this->postJson('/api/login', [
            'email'     => 'test@example.com',
            'password'  => 'Password123!',
            'tenant_id' => $this->tenant->id,
        ]);
        $token = $loginResponse->json('data.token');

        // Access profile with the token.
        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/profile');

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data'    => [
                'email' => 'test@example.com',
                'name'  => $this->user->name,
            ],
        ]);
        $response->assertJsonStructure([
            'success',
            'data' => [
                'id',
                'name',
                'email',
                'locale',
                'default_tenant_id',
                'is_active',
                'email_verified_at',
                'created_at',
                'updated_at',
                'tenants',
                'roles',
                'permissions',
            ],
        ]);
    }

    // =========================================================================
    // Registration Tests
    // =========================================================================

    /**
     * Test that a user can register and automatically log in.
     *
     * A valid registration request should:
     * - Create the user in the database.
     * - Assign the user to the given tenant.
     * - Return a token for automatic login.
     * - Allow the token to access protected routes.
     *
     * @return void
     */
    #[Test]
    public function a_user_can_register_and_automatically_log_in(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);

        $response = $this->postJson('/api/register', [
            'name'                  => 'New User',
            'email'                 => 'newuser@example.com',
            'password'              => 'Password123!',
            'password_confirmation' => 'Password123!',
            'tenant_id'             => $tenant->id,
        ]);

        $response->assertStatus(201);
        $response->assertJson([
            'success' => true,
            'message' => 'Registration successful.',
        ]);
        $response->assertJsonStructure([
            'success',
            'message',
            'data' => [
                'user' => ['id', 'name', 'email'],
                'token',
                'token_type',
            ],
        ]);

        // Verify user creation and tenant membership.
        $this->assertDatabaseHas('users', ['email' => 'newuser@example.com']);
        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id' => $tenant->id,
            // user_id is not known until we retrieve the user.
        ]);

        // Verify token works.
        $token = $response->json('data.token');
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/user')
            ->assertStatus(200);
    }

    /**
     * Test that registration fails with a duplicate email.
     *
     * If the email is already taken, the server should return a 409 Conflict
     * response with the error code 'AUTH_EMAIL_TAKEN'.
     *
     * @return void
     */
    #[Test]
    public function registration_fails_with_duplicate_email(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);

        $response = $this->postJson('/api/register', [
            'name'                  => 'Duplicate User',
            'email'                 => 'test@example.com', // Already exists.
            'password'              => 'Password123!',
            'password_confirmation' => 'Password123!',
            'tenant_id'             => $tenant->id,
        ]);

        $response->assertStatus(409);
        $response->assertJson([
            'success' => false,
            'error'   => ['code' => 'AUTH_EMAIL_TAKEN'],
        ]);
    }

    /**
     * Test that registration fails when the password and confirmation do not match.
     *
     * A password mismatch should trigger a 422 validation error on the password field.
     *
     * @return void
     */
    #[Test]
    public function registration_fails_with_password_mismatch(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);

        $response = $this->postJson('/api/register', [
            'name'                  => 'New User',
            'email'                 => 'newuser@example.com',
            'password'              => 'Password123!',
            'password_confirmation' => 'DifferentPassword!',
            'tenant_id'             => $tenant->id,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['password']);
    }

    /**
     * A suspended membership must not authenticate even when credentials are valid.
     */
    #[Test]
    public function a_suspended_membership_cannot_be_used_to_login(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create([
            'email' => 'suspended-login@example.com',
            'password' => bcrypt('Password123!'),
            'is_active' => true,
        ]);
        $user->tenants()->attach($tenant->id, [
            'joined_at' => now(),
            'status' => TenantMembership::STATUS_SUSPENDED,
        ]);

        $response = $this->withHeaders(['X-Tenant-ID' => (string) $tenant->id])
            ->postJson('/api/login', [
                'email' => 'suspended-login@example.com',
                'password' => 'Password123!',
                'tenant_id' => $tenant->id,
            ]);

        $response->assertStatus(403);
        $response->assertJsonPath('error.code', 'AUTH_TENANT_ACCESS_DENIED');
        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $user->id,
        ]);
    }
}