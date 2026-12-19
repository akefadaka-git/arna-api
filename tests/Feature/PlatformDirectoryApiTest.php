<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class PlatformDirectoryApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_directory_routes_are_global_read_only_and_permission_gated(): void
    {
        $expected = [
            'api.admin.platform.directory.users.index' => 'platform.users.read',
            'api.admin.platform.directory.tenants.index' => 'platform.tenants.read',
            'api.admin.platform.directory.roles.index' => 'platform.access.roles.read',
            'api.admin.platform.directory.permissions.index' => 'platform.access.permissions.read',
        ];

        foreach ($expected as $name => $permission) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertSame(['GET', 'HEAD'], $route->methods());
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth:sanctum', $middleware);
            $this->assertContains('auth.permission:app.admin.access', $middleware);
            $this->assertContains('auth.permission:' . $permission, $middleware);
            $this->assertNotContains('tenant.membership', $middleware);
        }
    }

    public function test_platform_directories_require_their_own_read_permission(): void
    {
        $administrator = User::factory()->create(['is_active' => true]);
        $this->grant($administrator, 'app.admin.access');

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/admin/platform/users')
            ->assertForbidden();

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/admin/platform/tenants')
            ->assertForbidden();
    }

    public function test_platform_directories_return_global_records_without_tenant_context(): void
    {
        $administrator = User::factory()->create(['is_active' => true]);
        foreach ([
            'app.admin.access',
            'platform.users.read',
            'platform.tenants.read',
            'platform.access.roles.read',
            'platform.access.permissions.read',
        ] as $permission) {
            $this->grant($administrator, $permission);
        }

        $tenantA = Tenant::factory()->create(['name_en' => 'Directory Tenant A']);
        $tenantB = Tenant::factory()->create(['name_en' => 'Directory Tenant B']);
        $userA = User::factory()->create([
            'first_name_en' => 'Directory',
            'father_name_en' => 'User A',
            'email' => 'directory-a@example.test',
            'is_active' => true,
        ]);
        $userB = User::factory()->create([
            'first_name_en' => 'Directory',
            'father_name_en' => 'User B',
            'email' => 'directory-b@example.test',
            'is_active' => false,
        ]);
        $this->addTenantMembership($userA, $tenantA);
        $this->addTenantMembership($userA, $tenantB);

        $globalRole = Role::create([
            'name_en' => 'Directory Platform Role',
            'slug' => 'directory_platform_role',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $tenantRole = Role::create([
            'name_en' => 'Tenant Private Role',
            'slug' => 'tenant_private_role',
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'application_id' => null,
            'is_active' => true,
        ]);
        $globalPermission = Permission::create([
            'slug' => 'directory.global.permission',
            'name_en' => 'Directory Global Permission',
            'scope' => 'global',
            'category' => 'directory_test',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
            'is_system' => true,
        ]);
        $tenantPermission = Permission::create([
            'slug' => 'tenant.private.permission',
            'name_en' => 'Tenant Private Permission',
            'scope' => 'tenant',
            'category' => 'directory_test',
            'tenant_id' => $tenantA->id,
            'application_id' => null,
            'is_active' => true,
            'is_system' => false,
        ]);
        $globalRole->permissions()->attach($globalPermission->id, ['assigned_at' => now()]);
        $userA->roles()->attach($globalRole->id, ['assigned_at' => now(), 'assigned_by' => $administrator->id]);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/admin/platform/users?search=directory-a')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.data.0.email', 'directory-a@example.test')
            ->assertJsonPath('data.data.0.membership_count', 2)
            ->assertJsonPath('data.data.0.active_memberships_count', 2);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/admin/platform/tenants?search=Directory%20Tenant')
            ->assertOk()
            ->assertJsonPath('data.total', 2);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/admin/platform/roles')
            ->assertOk()
            ->assertJsonFragment(['slug' => 'directory_platform_role'])
            ->assertJsonMissing(['slug' => 'tenant_private_role']);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/admin/platform/permissions?search=directory.global.permission')
            ->assertOk()
            ->assertJsonFragment(['slug' => 'directory.global.permission'])
            ->assertJsonMissing(['slug' => 'tenant.private.permission']);
    }

    private function addTenantMembership(User $user, Tenant $tenant): void
    {
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'joined_at' => now(),
            'status' => 'active',
            'settings' => null,
            'created_at' => now(),
            'updated_at' => now(),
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
            'is_system' => true,
        ]);

        $user->permissions()->attach($permission->id, [
            'assigned_at' => now(),
            'assigned_by' => $user->id,
        ]);
    }
}
