<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Security\Models\SecurityEvent;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantMembershipService;
use RuntimeException;
use Tests\TestCase;

final class TenantAuthorizationAssignmentsMySqlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('A1 assignment acceptance requires disposable MySQL.');
        }
    }

    public function test_role_and_direct_permission_assignments_do_not_cross_tenant_boundaries(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);

        $user->tenants()->attach($tenantA->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $user->tenants()->attach($tenantB->id, ['status' => TenantMembership::STATUS_ACTIVE]);

        $roleA = Role::query()->create([
            'name_en' => 'A1 Tenant A Role',
            'slug' => 'a1-tenant-a-' . bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'is_active' => true,
        ]);
        $roleB = Role::query()->create([
            'name_en' => 'A1 Tenant B Role',
            'slug' => 'a1-tenant-b-' . bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenantB->id,
            'is_active' => true,
        ]);

        $permissionA = Permission::query()->create([
            'name_en' => 'Tenant A settings read',
            'slug' => 'a1.tenant-a.' . bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'is_active' => true,
        ]);
        $permissionB = Permission::query()->create([
            'name_en' => 'Tenant B settings read',
            'slug' => 'a1.tenant-b.' . bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenantB->id,
            'is_active' => true,
        ]);

        $roleA->permissions()->attach($permissionA->id, ['assigned_at' => now()]);
        $roleB->permissions()->attach($permissionB->id, ['assigned_at' => now()]);
        $user->roles()->attach($roleA->id, ['assigned_at' => now()]);
        $user->roles()->attach($roleB->id, ['assigned_at' => now()]);

        // A direct grant for Tenant B must be filtered just like a role grant.
        $user->permissions()->attach($permissionB->id, ['assigned_at' => now()]);

        $context = app(TenantContextService::class);
        $context->setTenantById((int) $tenantA->id);
        $authorization = app(AuthorizationService::class);

        $this->assertTrue($authorization->hasPermission($permissionA->slug, $user));
        $this->assertFalse($authorization->hasPermission($permissionB->slug, $user));

        $context->clearTenant();
    }

    public function test_role_permission_pivot_rejects_duplicate_assignments_at_the_database_boundary(): void
    {
        $role = Role::query()->create([
            'name_en' => 'A1 Unique Role',
            'slug' => 'a1-unique-role-' . bin2hex(random_bytes(4)),
            'scope' => 'platform',
            'is_active' => true,
        ]);
        $permission = Permission::query()->create([
            'name_en' => 'A1 Unique Permission',
            'slug' => 'a1.unique.permission.' . bin2hex(random_bytes(4)),
            'scope' => 'global',
            'is_active' => true,
        ]);

        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);

        $this->expectException(QueryException::class);
        DB::table('role_has_permissions')->insert([
            'role_id' => $role->id,
            'permission_id' => $permission->id,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_membership_change_and_security_audit_are_atomic_on_mysql(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $member = User::factory()->create(['is_active' => true]);
        $member->tenants()->attach($tenant->id, [
            'joined_at' => now(),
            'status' => TenantMembership::STATUS_ACTIVE,
        ]);

        try {
            app(TenantMembershipService::class)->suspend(
                (int) $tenant->id,
                (int) $member->id,
                999999999,
                'A1 invalid actor rollback check',
            );
            $this->fail('A membership transition without a durable audit event must fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('security event could not be persisted', $exception->getMessage());
        }

        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'status' => TenantMembership::STATUS_ACTIVE,
        ]);
        $this->assertSame(
            0,
            SecurityEvent::query()
                ->where('event_type', 'tenant.membership.status_changed')
                ->where('tenant_id', $tenant->id)
                ->count(),
        );
    }
}
