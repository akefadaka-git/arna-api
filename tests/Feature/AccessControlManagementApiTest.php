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
            'api.admin.access.permissions.index' => 'platform.access.permissions.read',
            'api.admin.access.applications.update' => 'platform.access.applications.manage',
            'api.admin.access.data-scopes.index' => 'platform.access.data_scopes.read',
            'api.admin.access.data-scopes.store' => 'platform.access.data_scopes.manage',
            'api.admin.access.data-scopes.revoke' => 'platform.access.data_scopes.manage',
            'api.admin.access.permissions.store' => 'platform.access.permissions.manage',
            'api.admin.access.roles.index' => 'platform.access.roles.read',
            'api.admin.access.roles.store' => 'platform.access.roles.manage',
            'api.admin.access.roles.update' => 'platform.access.roles.manage',
            'api.admin.access.roles.permissions.update' => 'platform.access.roles.manage',
            'api.admin.access.users.access' => 'platform.access.assignments.read',
            'api.admin.access.users.roles.assign' => 'platform.access.assignments.manage',
            'api.admin.access.users.assignments.revoke' => 'platform.access.assignments.manage',
            'api.admin.access.users.overrides.store' => 'platform.access.overrides.manage',
            'api.admin.access.overrides.revoke' => 'platform.access.overrides.manage',
            'api.admin.access.audit.index' => 'platform.access.audit.read',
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
        $this->grant($user, 'platform.access.roles.read');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/access/roles')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_non_superadmin_cannot_delegate_platform_administrator_roles(): void
    {
        $actor = User::factory()->create(['is_active' => true]);
        $target = User::factory()->create(['is_active' => true]);
        $this->grant($actor, 'app.admin.access');
        $this->grant($actor, 'platform.access.assignments.manage');
        $role = \MaaleArna\Arna\Core\Authorization\Models\Role::query()->create([
            'slug' => 'platform_admin',
            'name_en' => 'Platform Administrator',
            'scope' => 'platform',
            'is_active' => true,
        ]);

        $this->actingAs($actor, 'sanctum')
            ->putJson('/api/admin/access/users/' . $target->id . '/roles', [
                'role_ids' => [$role->id],
                'reason' => 'Delegation ceiling regression.',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('user_role_assignments', [
            'user_id' => $target->id,
            'role_id' => $role->id,
        ]);
    }

    public function test_last_active_superadmin_assignment_cannot_be_revoked(): void
    {
        $actor = User::factory()->create(['is_active' => true]);
        $this->grant($actor, 'app.admin.access');
        $this->grant($actor, 'platform.access.assignments.manage');
        $role = \MaaleArna\Arna\Core\Authorization\Models\Role::query()->create([
            'slug' => 'super_admin',
            'name_en' => 'Super Administrator',
            'scope' => 'platform',
            'is_active' => true,
        ]);
        $actor->roles()->attach($role->id, [
            'assigned_at' => now(),
            'assigned_by' => $actor->id,
        ]);
        $assignment = \MaaleArna\Arna\Core\Authorization\Models\UserRoleAssignment::query()
            ->where('user_id', $actor->id)->where('role_id', $role->id)->firstOrFail();

        $this->actingAs($actor, 'sanctum')
            ->deleteJson('/api/admin/access/users/' . $actor->id . '/assignments/' . $assignment->id, [
                'reason' => 'Last administrator protection regression.',
            ])
            ->assertStatus(409);

        $this->assertDatabaseHas('user_role_assignments', [
            'id' => $assignment->id,
            'status' => 'active',
            'revoked_at' => null,
        ]);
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
