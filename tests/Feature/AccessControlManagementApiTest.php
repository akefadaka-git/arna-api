<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use Tests\TestCase;

final class AccessControlManagementApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_access_management_routes_are_registered_and_permission_gated(): void
    {
        $expected = [
            'api.admin.access.permissions.index' => 'platform.applications.read',
            'api.admin.access.applications.update' => 'platform.applications.manage',
            'api.admin.access.data-scopes.index' => 'platform.applications.read',
            'api.admin.access.data-scopes.store' => 'platform.applications.manage',
            'api.admin.access.data-scopes.revoke' => 'platform.applications.manage',
            'api.admin.access.permissions.store' => 'platform.applications.manage',
            'api.admin.access.roles.index' => 'platform.applications.read',
            'api.admin.access.roles.store' => 'platform.applications.manage',
            'api.admin.access.roles.update' => 'platform.applications.manage',
            'api.admin.access.roles.permissions.update' => 'platform.applications.manage',
            'api.admin.access.users.access' => 'platform.applications.read',
            'api.admin.access.users.roles.assign' => 'platform.applications.manage',
            'api.admin.access.users.roles.revoke' => 'platform.applications.manage',
            'api.admin.access.users.overrides.store' => 'platform.applications.manage',
            'api.admin.access.overrides.revoke' => 'platform.applications.manage',
            'api.admin.access.audit.index' => 'platform.applications.read',
        ];

        foreach ($expected as $name => $permission) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth:sanctum', $middleware);
            $this->assertContains('auth.permission:app.admin.access', $middleware);
            $this->assertContains('auth.permission:' . $permission, $middleware);
        }
    }

    public function test_launcher_is_authenticated_and_tenant_scoped_but_not_gated_by_launcher_permission(): void
    {
        $route = Route::getRoutes()->getByName('api.launcher');
        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        $this->assertContains('auth:sanctum', $middleware);
        $this->assertContains('tenant.membership', $middleware);
        $this->assertNotContains('auth.permission:app.launcher.access', $middleware);
    }

    public function test_role_catalogue_endpoint_requires_management_read_authority(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->grant($user, 'app.admin.access');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/access/roles')
            ->assertForbidden();
    }

    public function test_authorized_administrator_can_read_role_catalogue(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->grant($user, 'app.admin.access');
        $this->grant($user, 'platform.applications.read');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/access/roles')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    private function grant(User $user, string $slug): void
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
    }
}
