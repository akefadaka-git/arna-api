<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\UserRoleAssignment;
use MaaleArna\Arna\Core\Authorization\Services\EffectivePermissionResolver;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class EffectivePermissionResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_permission_is_inherited_from_an_active_role(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create(['is_active' => true, 'scope' => 'platform', 'tenant_id' => null]);
        $permission = Permission::factory()->create([
            'slug' => 'access.test.view', 'is_active' => true,
            'scope' => 'global', 'tenant_id' => null, 'application_id' => null,
        ]);

        DB::table('user_has_roles')->insert([
            'user_id' => $user->id, 'role_id' => $role->id,
            'assigned_at' => now(), 'assigned_by' => $user->id,
        ]);
        UserRoleAssignment::query()->create([
            'user_id' => $user->id, 'role_id' => $role->id,
            'scope_type' => 'platform', 'status' => 'active',
            'starts_at' => now()->subMinute(), 'reason' => 'Resolver fixture.',
        ]);
        DB::table('role_has_permissions')->insert([
            'role_id' => $role->id, 'permission_id' => $permission->id,
            'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertTrue(app(EffectivePermissionResolver::class)->allows($permission->slug, $user));
    }

    public function test_active_user_denial_overrides_role_grant(): void
    {
        $this->assertTrue(Schema::hasTable('user_permission_overrides'));

        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create(['is_active' => true, 'scope' => 'platform', 'tenant_id' => null]);
        $permission = Permission::factory()->create([
            'slug' => 'access.test.restricted', 'is_active' => true,
            'scope' => 'global', 'tenant_id' => null, 'application_id' => null,
        ]);

        DB::table('user_has_roles')->insert([
            'user_id' => $user->id, 'role_id' => $role->id,
            'assigned_at' => now(), 'assigned_by' => $user->id,
        ]);
        DB::table('role_has_permissions')->insert([
            'role_id' => $role->id, 'permission_id' => $permission->id,
            'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('user_permission_overrides')->insert([
            'user_id' => $user->id, 'permission_id' => $permission->id,
            'tenant_id' => null, 'effect' => 'deny', 'reason' => 'Test denial',
            'assigned_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertFalse(app(EffectivePermissionResolver::class)->allows($permission->slug, $user));
    }

    public function test_expired_role_assignment_is_ignored(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create(['is_active' => true, 'scope' => 'platform', 'tenant_id' => null]);
        $permission = Permission::factory()->create([
            'slug' => 'access.test.expired', 'is_active' => true,
            'scope' => 'global', 'tenant_id' => null, 'application_id' => null,
        ]);

        DB::table('user_has_roles')->insert([
            'user_id' => $user->id, 'role_id' => $role->id,
            'assigned_at' => now(), 'assigned_by' => $user->id,
            'expires_at' => now()->subMinute(),
        ]);
        DB::table('role_has_permissions')->insert([
            'role_id' => $role->id, 'permission_id' => $permission->id,
            'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertFalse(app(EffectivePermissionResolver::class)->allows($permission->slug, $user));
    }

    public function test_inactive_user_never_receives_permission(): void
    {
        $user = User::factory()->create(['is_active' => false]);
        $permission = Permission::factory()->create([
            'slug' => 'access.test.inactive', 'is_active' => true,
            'scope' => 'global', 'tenant_id' => null, 'application_id' => null,
        ]);
        $user->permissions()->attach($permission->id, ['assigned_at' => now(), 'assigned_by' => $user->id]);

        $this->assertFalse(app(EffectivePermissionResolver::class)->allows($permission->slug, $user));
    }
    public function test_user_role_and_permission_checks_respect_tenant_assignment_scope(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create([
            'is_active' => true,
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'access.test.tenant-scoped',
            'is_active' => true,
            'scope' => 'global',
            'tenant_id' => null,
            'application_id' => null,
        ]);

        DB::table('user_has_roles')->insert([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'tenant_id' => $tenantA->id,
            'assigned_at' => now(),
            'assigned_by' => $user->id,
            'starts_at' => null,
            'expires_at' => null,
            'revoked_at' => null,
        ]);
        UserRoleAssignment::query()->create([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'tenant_id' => $tenantA->id,
            'scope_type' => 'tenant',
            'status' => 'active',
            'starts_at' => now()->subMinute(),
            'reason' => 'Tenant-scoped resolver fixture.',
        ]);
        DB::table('role_has_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $permission->id,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertTrue($user->hasRole($role->slug, (int) $tenantA->id));
        $this->assertFalse($user->hasRole($role->slug, (int) $tenantB->id));
        $this->assertTrue($user->hasPermission($permission->slug, (int) $tenantA->id));
        $this->assertFalse($user->hasPermission($permission->slug, (int) $tenantB->id));
    }

}
