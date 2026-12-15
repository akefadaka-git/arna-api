<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use Tests\TestCase;

final class AdminPlatformReadOnlyApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_platform_routes_are_application_and_permission_gated_without_tenant_membership(): void
    {
        $overview = Route::getRoutes()->getByName('api.admin.platform.overview');
        $applications = Route::getRoutes()->getByName('api.admin.platform.applications.index');

        $this->assertNotNull($overview);
        $this->assertNotNull($applications);

        foreach ([$overview, $applications] as $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth:sanctum', $middleware);
            $this->assertContains('auth.permission:app.admin.access', $middleware);
            $this->assertNotContains('tenant.membership', $middleware);
        }

        $this->assertContains('auth.permission:platform.overview.read', $overview->gatherMiddleware());
        $this->assertContains('auth.permission:platform.applications.read', $applications->gatherMiddleware());
    }

    public function test_overview_returns_global_aggregates_without_a_tenant_header(): void
    {
        // Shared MySQL integration runs can retain fixture rows from other
        // suites. Capture the global aggregates first, then assert this test's
        // exact deltas instead of assuming an empty platform database.
        $baseline = [
            'users' => User::query()->count(),
            'active_users' => User::query()->where('is_active', true)->count(),
            'tenants' => Tenant::query()->count(),
            'active_tenants' => Tenant::query()->where('is_active', true)->count(),
            'applications' => PlatformApplication::query()->count(),
            'active_applications' => PlatformApplication::query()->where('is_active', true)->count(),
            'active_memberships' => TenantMembership::query()->where('status', TenantMembership::STATUS_ACTIVE)->count(),
            'permissions' => Permission::query()->count(),
        ];

        $user = User::factory()->create(['is_active' => true]);
        $this->grant($user, 'app.admin.access');
        $this->grant($user, 'platform.overview.read');

        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user->tenants()->attach($tenant->id, [
            'joined_at' => now(),
            'status' => TenantMembership::STATUS_ACTIVE,
        ]);
        PlatformApplication::query()->create([
            'slug' => 'admin',
            'name_am' => 'አስተዳደር',
            'name_en' => 'Administration',
            'domain' => 'admin.example.test',
            'is_active' => true,
            'is_frontend_ready' => true,
            'display_order' => 1,
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/platform/overview');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.counts.users', $baseline['users'] + 1)
            ->assertJsonPath('data.counts.active_users', $baseline['active_users'] + 1)
            ->assertJsonPath('data.counts.tenants', $baseline['tenants'] + 1)
            ->assertJsonPath('data.counts.active_tenants', $baseline['active_tenants'] + 1)
            ->assertJsonPath('data.counts.applications', $baseline['applications'] + 1)
            ->assertJsonPath('data.counts.active_applications', $baseline['active_applications'] + 1)
            ->assertJsonPath('data.counts.active_memberships', $baseline['active_memberships'] + 1)
            ->assertJsonPath('data.counts.permissions', $baseline['permissions'] + 2);

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_application_registry_is_searchable_filterable_and_does_not_claim_host_health(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->grant($user, 'app.admin.access');
        $this->grant($user, 'platform.applications.read');

        PlatformApplication::query()->create([
            'slug' => 'finance',
            'name_am' => 'ፋይናንስ',
            'name_en' => 'Finance',
            'domain' => 'finance.example.test',
            'category' => 'operations',
            'is_active' => true,
            'is_frontend_ready' => true,
            'display_order' => 4,
        ]);
        PlatformApplication::query()->create([
            'slug' => 'retired',
            'name_am' => 'የቆየ',
            'name_en' => 'Retired',
            'domain' => 'retired.example.test',
            'category' => 'legacy',
            'is_active' => false,
            'is_frontend_ready' => false,
            'display_order' => 9,
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/platform/applications?search=finance&status=active&per_page=10');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.slug', 'finance')
            ->assertJsonPath('data.data.0.frontend_ready', true)
            ->assertJsonMissingPath('data.data.0.dns_state')
            ->assertJsonMissingPath('data.data.0.tls_state')
            ->assertJsonMissingPath('data.data.0.hosting_state');
    }

    public function test_platform_endpoint_denies_users_without_the_specific_platform_permission(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->grant($user, 'app.admin.access');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/platform/overview')
            ->assertForbidden();
    }

    private function grant(User $user, string $slug): Permission
    {
        $permission = Permission::factory()->create([
            'slug' => $slug,
            'scope' => 'global',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
            'is_system' => false,
        ]);

        $user->permissions()->attach($permission->id, [
            'assigned_at' => now(),
            'assigned_by' => $user->id,
        ]);

        return $permission;
    }
}
