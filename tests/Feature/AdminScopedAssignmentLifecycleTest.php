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
use MaaleArna\Arna\Core\Listeners\InvalidateTenantAccessAssignmentCache;
use MaaleArna\Arna\Core\Tenancy\Events\TenantAccessAssignmentChanged;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroup;
use MaaleArna\Arna\Core\Tenancy\Services\TenantGroupLifecycleService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AdminScopedAssignmentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;
    private Tenant $tenantB;
    private User $actorA;
    private User $memberA;
    private User $memberB;
    private TenantGroupLifecycleService $lifecycle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantA = Tenant::factory()->create(['is_active' => true]);
        $this->tenantB = Tenant::factory()->create(['is_active' => true]);
        $this->actorA = User::factory()->create(['is_active' => true]);
        $this->memberA = User::factory()->create(['is_active' => true]);
        $this->memberB = User::factory()->create(['is_active' => true]);
        $this->attachTenantMember($this->tenantA, $this->actorA);
        $this->attachTenantMember($this->tenantA, $this->memberA);
        $this->attachTenantMember($this->tenantB, $this->memberB);
        $this->grantTenantPermissions($this->actorA, $this->tenantA, [
            'platform.access.assignments.manage',
            'platform.access.overrides.manage',
        ]);
        $this->lifecycle = app(TenantGroupLifecycleService::class);
    }

    #[Test]
    public function group_membership_requires_active_membership_in_the_same_tenant(): void
    {
        $group = $this->lifecycle->createGroup($this->tenantA, $this->actorA, [
            'name' => 'Tenant A Operators', 'slug' => 'tenant-a-operators',
        ]);

        $membership = $this->lifecycle->addMember($group, $this->memberA, $this->actorA);
        self::assertSame('active', $membership->status);
        $this->assertDatabaseHas('tenant_group_memberships', [
            'tenant_id' => $this->tenantA->id, 'group_id' => $group->id,
            'user_id' => $this->memberA->id, 'status' => 'active',
        ]);

        try {
            $this->lifecycle->addMember($group, $this->memberB, $this->actorA);
            self::fail('A member of another tenant must not join this group.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertDatabaseMissing('tenant_group_memberships', [
                'tenant_id' => $this->tenantA->id, 'group_id' => $group->id,
                'user_id' => $this->memberB->id,
            ]);
        }
    }

    #[Test]
    public function tenant_a_cannot_assign_a_role_owned_by_tenant_b_to_a_user_or_group(): void
    {
        $group = $this->lifecycle->createGroup($this->tenantA, $this->actorA, [
            'name' => 'Tenant A Group', 'slug' => 'tenant-a-group',
        ]);
        $roleB = Role::query()->create([
            'name_en' => 'Tenant B Role', 'slug' => 'tenant-b-role-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantB->id, 'is_active' => true,
        ]);

        try {
            $this->lifecycle->assignRoleToUser($this->tenantA, $this->memberA, $roleB, $this->actorA, 'cross-tenant attempt');
            $this->fail('Cross-tenant user role assignment must be rejected.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertDatabaseMissing('tenant_user_role_assignments', [
                'tenant_id' => $this->tenantA->id, 'user_id' => $this->memberA->id, 'role_id' => $roleB->id,
            ]);
        }

        try {
            $this->lifecycle->assignRoleToGroup($group, $roleB, $this->actorA, 'cross-tenant attempt');
            $this->fail('Cross-tenant group role assignment must be rejected.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertDatabaseMissing('tenant_group_role_assignments', [
                'tenant_id' => $this->tenantA->id, 'group_id' => $group->id, 'role_id' => $roleB->id,
            ]);
        }
    }

    #[Test]
    public function tenant_a_cannot_grant_a_permission_owned_by_tenant_b(): void
    {
        $permissionB = Permission::query()->create([
            'name_en' => 'Tenant B Override', 'slug' => 'tenant-b.override.'.bin2hex(random_bytes(4)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantB->id, 'is_active' => true,
        ]);

        try {
            $this->lifecycle->grantScopedPermissionToUser(
                $this->tenantA, $this->memberA, $permissionB, $this->actorA,
                'tenant', (int) $this->tenantA->id, 'cross-tenant permission attempt'
            );
            $this->fail('Cross-tenant permission assignment must be rejected.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertDatabaseMissing('scoped_permission_assignments', [
                'tenant_id' => $this->tenantA->id, 'subject_id' => $this->memberA->id,
                'permission_id' => $permissionB->id,
            ]);
        }
    }

    #[Test]
    public function assignment_and_audit_insert_roll_back_as_one_transaction(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('The failure-injection trigger is SQLite-specific.');
        }

        DB::unprepared("CREATE TRIGGER fail_access_assignment_audit BEFORE INSERT ON access_assignment_events BEGIN SELECT RAISE(ABORT, 'audit sink unavailable'); END");
        try {
            $this->lifecycle->createGroup($this->tenantA, $this->actorA, [
                'name' => 'Must Roll Back', 'slug' => 'must-roll-back',
            ]);
            $this->fail('The audit failure must abort the group mutation.');
        } catch (QueryException) {
            $this->assertDatabaseMissing('tenant_groups', [
                'tenant_id' => $this->tenantA->id, 'slug' => 'must-roll-back',
            ]);
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS fail_access_assignment_audit');
        }
    }

    #[Test]
    public function group_change_listener_invalidates_every_member_cache_including_revoked_members(): void
    {
        $group = $this->lifecycle->createGroup($this->tenantA, $this->actorA, [
            'name' => 'Cache Test Group', 'slug' => 'cache-test-group',
        ]);
        $this->lifecycle->addMember($group, $this->memberA, $this->actorA);
        $this->lifecycle->revokeMember($group, $this->memberA, $this->actorA, 'remove access');

        $permission = Permission::query()->create([
            'name_en' => 'Cache Probe', 'slug' => 'cache.probe.'.bin2hex(random_bytes(4)),
            'scope' => 'global', 'tenant_id' => null, 'is_active' => true,
        ]);
        $authorization = app(AuthorizationService::class);
        self::assertFalse($authorization->hasPermission($permission->slug, $this->memberA, null, null));
        $this->memberA->permissions()->attach($permission->id, ['assigned_at' => now(), 'assigned_by' => $this->actorA->id]);

        $listener = new InvalidateTenantAccessAssignmentCache($authorization);
        $listener->handle(new TenantAccessAssignmentChanged((int) $this->tenantA->id, 'group', (int) $group->id));

        self::assertTrue($authorization->hasPermission($permission->slug, $this->memberA, null, null));
    }

    private function attachTenantMember(Tenant $tenant, User $user): void
    {
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $tenant->id, 'user_id' => $user->id, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function grantTenantPermissions(User $user, Tenant $tenant, array $slugs): void
    {
        $role = Role::query()->create([
            'name_en' => 'Tenant Assignment Manager', 'slug' => 'tenant-assignment-manager-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant', 'tenant_id' => $tenant->id, 'is_active' => true,
        ]);
        foreach ($slugs as $slug) {
            $permission = Permission::query()->create([
                'name_en' => $slug, 'slug' => $slug, 'scope' => 'tenant',
                'tenant_id' => $tenant->id, 'is_active' => true,
            ]);
            $role->permissions()->attach($permission->id, ['assigned_at' => now()]);
        }
        $user->roles()->attach($role->id, ['assigned_at' => now(), 'assigned_by' => $user->id]);
    }
}
