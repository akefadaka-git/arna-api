<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\Route;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Authorization\\Models\\Permission;
use Tests\\TestCase;

final class AdminPlatformIntegrationInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_integration_inventory_is_platform_scoped_and_requires_its_own_permission(): void
    {
        $route = Route::getRoutes()->getByName('api.admin.platform.integrations.index');

        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        $this->assertContains('auth:sanctum', $middleware);
        $this->assertContains('auth.permission:app.admin.access', $middleware);
        $this->assertContains('auth.permission:platform.integrations.read', $middleware);
        $this->assertNotContains('tenant.membership', $middleware);
    }

    public function test_inventory_reports_catalogue_evidence_without_claiming_live_health_or_enabling_actions(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->grant($user, 'app.admin.access');
        $this->grant($user, 'platform.integrations.read');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/platform/integrations?per_page=10')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.items.0.connection_state', 'not_configured')
            ->assertJsonPath('data.items.0.health_state', 'not_observed')
            ->assertJsonPath('data.items.0.mutations_enabled', false)
            ->assertJsonPath('data.capabilities.live_health_probes_enabled', false)
            ->assertJsonPath('data.capabilities.credential_values_exposed', false)
            ->assertJsonPath('data.capabilities.provider_mutations_enabled', false)
            ->assertJsonPath('data.capabilities.configuration_writes_enabled', false);
    }

    public function test_search_and_category_filters_apply_to_catalogue(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->grant($user, 'app.admin.access');
        $this->grant($user, 'platform.integrations.read');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/platform/integrations?category=internal_service&search=intelligence')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.key', 'finance.intelligence_provider');
    }

    public function test_integration_inventory_denies_missing_specific_permission(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->grant($user, 'app.admin.access');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/platform/integrations')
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
