<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\DomainCatalogueSeeder;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class AdminPlatformDomainInventoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_domain_inventory_is_platform_scoped_and_requires_its_own_read_permission(): void
    {
        $route = Route::getRoutes()->getByName('api.admin.platform.domains.index');

        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        $this->assertContains('auth:sanctum', $middleware);
        $this->assertContains('auth.permission:app.admin.access', $middleware);
        $this->assertContains('auth.permission:platform.domains.read', $middleware);
        $this->assertNotContains('tenant.membership', $middleware);
    }

    public function test_inventory_combines_application_and_tenant_domains_without_claiming_provider_health(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->grant($user, 'app.admin.access');
        $this->grant($user, 'platform.domains.read');

        // The MySQL full-suite run can begin this test with valid registry
        // records created by earlier integration tests. Capture that baseline
        // instead of assuming the application and tenant registries are empty.
        $existingApplicationDomains = PlatformApplication::query()
            ->whereNotNull('domain')
            ->where('domain', '<>', '')
            ->count();
        $existingTenantDomains = Tenant::query()
            ->whereNotNull('domain')
            ->where('domain', '<>', '')
            ->count();

        PlatformApplication::query()->create([
            'slug' => 'finance',
            'name_am' => 'ፋይናንስ',
            'name_en' => 'Finance',
            'domain' => 'FINANCE.example.test.',
            'is_active' => true,
            'is_frontend_ready' => false,
            'display_order' => 1,
        ]);
        Tenant::factory()->create([
            'slug' => 'maale',
            'name_am' => 'ማሌ',
            'name_en' => 'Maale',
            'domain' => 'tenant.example.test',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/platform/domains?per_page=100');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath(
                'data.pagination.total',
                $existingApplicationDomains + $existingTenantDomains + 2,
            )
            ->assertJsonPath('data.capabilities.persistent_domain_registry', false)
            ->assertJsonPath('data.capabilities.live_provider_mutations_enabled', false);

        $items = collect($response->json('data.items'));
        $application = $items->firstWhere('fqdn', 'finance.example.test');
        $tenant = $items->firstWhere('fqdn', 'tenant.example.test');

        $this->assertNotNull($application, 'The Finance application fixture must be present in the inventory.');
        $this->assertSame('application', $application['source']);
        $this->assertFalse($application['frontend_ready']);
        $this->assertSame('not_verified', $application['ownership_state']);
        $this->assertSame('not_observed', $application['dns_state']);

        $this->assertNotNull($tenant, 'The Maale tenant fixture must be present in the inventory.');
        $this->assertSame('tenant', $tenant['source']);

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_domain_inventory_search_and_source_filter_are_applied(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->grant($user, 'app.admin.access');
        $this->grant($user, 'platform.domains.read');

        PlatformApplication::query()->create([
            'slug' => 'admin',
            'name_am' => 'አስተዳደር',
            'name_en' => 'Administration',
            'domain' => 'admin.example.test',
            'is_active' => true,
            'is_frontend_ready' => true,
            'display_order' => 1,
        ]);
        Tenant::factory()->create([
            'slug' => 'tenant-one',
            'name_en' => 'Tenant One',
            'domain' => 'tenant.example.test',
            'is_active' => true,
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/platform/domains?source=tenant&search=tenant&per_page=5')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.source', 'tenant')
            ->assertJsonPath('data.items.0.slug', 'tenant-one');
    }

    public function test_domain_inventory_denies_missing_specific_permission(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->grant($user, 'app.admin.access');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/platform/domains')
            ->assertForbidden();
    }


    public function test_business_domain_catalogue_route_is_platform_scoped_and_permission_protected(): void
    {
        $route = Route::getRoutes()->getByName('api.admin.platform.business-domains.index');

        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        $this->assertContains('auth:sanctum', $middleware);
        $this->assertContains('auth.permission:app.admin.access', $middleware);
        $this->assertContains('auth.permission:platform.domains.read', $middleware);
        $this->assertNotContains('tenant.membership', $middleware);
    }

    public function test_business_domain_catalogue_api_returns_all_domains_and_separate_platform_capabilities(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->grant($user, 'app.admin.access');
        $this->grant($user, 'platform.domains.read');
        $this->seed(DomainCatalogueSeeder::class);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/platform/business-domains?per_page=100');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.catalogue.standard', 'ARNA-ESPPM-A1-SPEC-002')
            ->assertJsonPath('data.catalogue.version', '1.2.0')
            ->assertJsonPath('data.catalogue.business_domain_count', 30)
            ->assertJsonPath('data.domains.total', 30)
            ->assertJsonPath('data.summary.total_domains', 30)
            ->assertJsonPath('data.summary.partial', 10)
            ->assertJsonPath('data.summary.planned', 20);

        $this->assertCount(15, $response->json('data.platform_capabilities'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_business_domain_catalogue_search_filters_the_registered_domain_set(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->grant($user, 'app.admin.access');
        $this->grant($user, 'platform.domains.read');
        $this->seed(DomainCatalogueSeeder::class);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/platform/business-domains?search=D30&per_page=10')
            ->assertOk()
            ->assertJsonPath('data.domains.total', 1)
            ->assertJsonPath('data.domains.data.0.domain_code', 'D30');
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
