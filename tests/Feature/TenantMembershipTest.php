<?php

declare(strict_types=1);

namespace Tests\Feature;

use MaaleArna\Arna\Core\Tenancy\Services\RequestTenantResolver;
use MaaleArna\Arna\Core\Tenancy\Middleware\TenantMembershipMiddleware;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Facades\Config;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use Tests\TestCase;

/**
 * TenantMembershipTest
 *
 * Tests the TenantMembershipMiddleware to ensure it correctly verifies
 * that the authenticated user is a member of the resolved tenant.
 *
 * These tests use the real TenantContextMiddleware and TenantMembershipMiddleware
 * with a real resolver (header-based) to test the full flow.
 *
 * -----------------------------------------------------------------------------
 * Covers tenant membership enforcement and unauthenticated access.
 * @package Tests\Feature
 * @version 1.0.1
 */
final class TenantMembershipTest extends TestCase
{
    use RefreshDatabase;
    use WithFaker;

    /**
     * Set up the test environment.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('arna.tenant.context_resolver', RequestTenantResolver::class);
        Config::set('arna.tenant.isolation_enabled', true);

        // Register the tenant membership middleware alias for testing.
        // In real app, it's registered in bootstrap/app.php.
        $this->app['router']->aliasMiddleware('tenant.membership', TenantMembershipMiddleware::class);
    }

    /**
     * Test that a user who is a member of the tenant can access the route.
     *
     * @return void
     */
    public function test_member_can_access_tenant_route(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'test-tenant']);
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id);

        $this->actingAs($user, 'sanctum');

        // Create a test route that requires tenant membership.
        $this->app['router']->get('/test-membership', function () {
            return response()->json(['success' => true]);
        })->middleware(['auth:sanctum', 'tenant.membership']);

        // Send request with the tenant header.
        $response = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/test-membership');

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    /**
     * Test that a user who is NOT a member of the tenant is denied access.
     *
     * @return void
     */
    public function test_non_member_denied_access(): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'tenant-a']);
        $tenantB = Tenant::factory()->create(['slug' => 'tenant-b']);

        $user = User::factory()->create();
        $user->tenants()->attach($tenantA->id); // Only member of tenant A.

        $this->actingAs($user, 'sanctum');

        $this->app['router']->get('/test-membership', function () {
            return response()->json(['success' => true]);
        })->middleware(['auth:sanctum', 'tenant.membership']);

        // Attempt to access with tenant B header.
        $response = $this->withHeader('X-Tenant-ID', (string) $tenantB->id)
            ->getJson('/test-membership');

        $response->assertStatus(403);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'TENANT_ACCESS_DENIED',
            ],
        ]);
    }

    /**
     * A suspended membership must not satisfy the tenant access gate.
     */
    public function test_suspended_member_is_denied_access(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'suspended-tenant']);
        $user = User::factory()->create(['is_active' => true]);
        $user->tenants()->attach($tenant->id, [
            'status' => TenantMembership::STATUS_SUSPENDED,
        ]);

        $this->app['router']->get('/test-membership-suspended', function () {
            return response()->json(['success' => true]);
        })->middleware(['auth:sanctum', 'tenant.membership']);

        $response = $this->actingAs($user, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/test-membership-suspended');

        $response->assertStatus(403);
        $response->assertJsonPath('error.code', 'TENANT_ACCESS_DENIED');
    }

    /**
     * A revoked membership must remain denied by the HTTP tenant gate.
     */
    public function test_revoked_member_is_denied_access(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'revoked-tenant', 'is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $user->tenants()->attach($tenant->id, [
            'status' => TenantMembership::STATUS_REVOKED,
        ]);

        $this->app['router']->get('/test-membership-revoked', function () {
            return response()->json(['success' => true]);
        })->middleware(['auth:sanctum', 'tenant.membership']);

        $response = $this->actingAs($user, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/test-membership-revoked');

        $response->assertStatus(403);
        $response->assertJsonPath('error.code', 'TENANT_ACCESS_DENIED');
    }

    /**
     * Test that a user without any tenant membership is denied access.
     *
     * @return void
     */
    public function test_user_without_membership_denied(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(); // No membership.

        $this->actingAs($user, 'sanctum');

        $this->app['router']->get('/test-membership', function () {
            return response()->json(['success' => true]);
        })->middleware(['auth:sanctum', 'tenant.membership']);

        $response = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/test-membership');

        $response->assertStatus(403);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'TENANT_ACCESS_DENIED',
            ],
        ]);
    }

    /**
     * Test that the middleware requires a tenant if not present.
     *
     * @return void
     */
    public function test_tenant_required_if_missing(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user, 'sanctum');

        $this->app['router']->get('/test-membership', function () {
            return response()->json(['success' => true]);
        })->middleware(['auth:sanctum', 'tenant.membership']);

        // No tenant header sent.
        $response = $this->getJson('/test-membership');

        $response->assertStatus(400);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'TENANT_REQUIRED',
            ],
        ]);
    }

    /**
     * Test that the middleware can skip tenant requirement when parameter is false.
     *
     * @return void
     */
    public function test_tenant_not_required_when_parameter_false(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user, 'sanctum');

        // Register a route with parameter 'false' to skip tenant requirement.
        $this->app['router']->get('/test-membership-optional', function () {
            return response()->json(['success' => true]);
        })->middleware(['auth:sanctum', 'tenant.membership:false']);

        $response = $this->getJson('/test-membership-optional');

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    /**
     * Test that unauthenticated users are rejected.
     *
     * A request that reaches `tenant.membership` without an authenticated
     * user is rejected with the canonical ARNA authentication code
     * `AUTH_UNAUTHENTICATED` and HTTP status 401.
     *
     * Prior to R-18 the middleware produced the ad-hoc code
     * `AUTH_REQUIRED`; that string was not a constant on any ARNA
     * exception class and duplicated the semantic that
     * `AuthenticationException::ERROR_UNAUTHENTICATED` already
     * represents. See the class docblock §"Revision history" for the
     * full rationale.
     *
     * @return void
     */
    public function test_unauthenticated_user_rejected(): void
    {
        $tenant = Tenant::factory()->create();

        $this->app['router']->get('/test-membership', function () {
            return response()->json(['success' => true]);
        })->middleware(['tenant.membership']);

        $response = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/test-membership');

        $response->assertStatus(401);
        $response->assertJson([
            'success' => false,
            'error' => [
                'code' => 'AUTH_UNAUTHENTICATED',
            ],
        ]);
    }
}