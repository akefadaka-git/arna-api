<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
    public function tenant_a_cannot_assign_a_same_tenant_role_that_contains_tenant_b_permissions(): void
    {
        $roleA = Role::query()->create([
            'name_en' => 'Tenant A Role with Foreign Permission',
            'slug' => 'tenant-a-role-foreign-permission-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $permissionB = Permission::query()->create([
            'name_en' => 'Tenant B Privilege',
            'slug' => 'tenant-b.privilege.'.bin2hex(random_bytes(4)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantB->id, 'is_active' => true,
        ]);
        $roleA->permissions()->attach($permissionB->id, ['assigned_at' => now()]);
        $group = $this->lifecycle->createGroup($this->tenantA, $this->actorA, [
            'name' => 'Tenant A Role Guard', 'slug' => 'tenant-a-role-guard',
        ]);

        try {
            $this->lifecycle->assignRoleToUser($this->tenantA, $this->memberA, $roleA, $this->actorA, 'Reject foreign permission inheritance');
            self::fail('A tenant role containing another tenant permission must not be assignable to a user.');
        } catch (\\Illuminate\\Validation\\ValidationException) {
            $this->assertDatabaseMissing('tenant_user_role_assignments', [
                'tenant_id' => $this->tenantA->id, 'user_id' => $this->memberA->id, 'role_id' => $roleA->id,
            ]);
        }

        try {
            $this->lifecycle->assignRoleToGroup($group, $roleA, $this->actorA, 'Reject foreign permission inheritance');
            self::fail('A tenant role containing another tenant permission must not be assignable to a group.');
        } catch (\\Illuminate\\Validation\\ValidationException) {
            $this->assertDatabaseMissing('tenant_group_role_assignments', [
                'tenant_id' => $this->tenantA->id, 'group_id' => $group->id, 'role_id' => $roleA->id,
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
        $rejectAuditWrites = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$rejectAuditWrites): void {
            $normalized = strtolower(ltrim($query));
            if ($rejectAuditWrites
                && str_starts_with($normalized, 'insert')
                && str_contains($normalized, 'access_assignment_events')) {
                throw new \RuntimeException('audit sink unavailable');
            }
        });

        try {
            $this->lifecycle->createGroup($this->tenantA, $this->actorA, [
                'name' => 'Must Roll Back', 'slug' => 'must-roll-back',
            ]);
            $this->fail('The audit failure must abort the group mutation.');
        } catch (\RuntimeException $exception) {
            self::assertSame('audit sink unavailable', $exception->getMessage());
            $this->assertDatabaseMissing('tenant_groups', [
                'tenant_id' => $this->tenantA->id, 'slug' => 'must-roll-back',
            ]);
        } finally {
            $rejectAuditWrites = false;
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

    #[Test]
    public function soft_deleting_a_group_emits_cache_invalidation_for_its_members(): void
    {
        $group = $this->lifecycle->createGroup($this->tenantA, $this->actorA, [
            'name' => 'Soft Delete Cache Group',
            'slug' => 'soft-delete-cache-group',
        ]);
        $this->lifecycle->addMember($group, $this->memberA, $this->actorA);

        $role = Role::query()->create([
            'name_en' => 'Soft Delete Cache Role',
            'slug' => 'soft-delete-cache-role-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $permission = Permission::query()->create([
            'name_en' => 'Soft Delete Cache Permission',
            'slug' => 'soft-delete.cache.'.bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);
        $this->lifecycle->assignRoleToGroup($group, $role, $this->actorA, 'Cache invalidation test');

        $authorization = app(AuthorizationService::class);
        self::assertTrue($authorization->hasPermission($permission->slug, $this->memberA, $this->tenantA->id));

        Event::fake([TenantAccessAssignmentChanged::class]);
        $group->delete();

        Event::assertDispatched(TenantAccessAssignmentChanged::class, fn ($event): bool =>
            $event->tenantId === (int) $this->tenantA->id
            && $event->subjectType === 'group'
            && $event->subjectId === (int) $group->id
        );

        // Event delivery is after-commit; invoke the listener directly because
        // RefreshDatabase keeps this test inside an outer transaction.
        app(InvalidateTenantAccessAssignmentCache::class)->handle(
            new TenantAccessAssignmentChanged((int) $this->tenantA->id, 'group', (int) $group->id)
        );
        self::assertFalse($authorization->hasPermission(
            $permission->slug,
            $this->memberA,
            $this->tenantA->id,
        ));
    }

    #[Test]
    public function first_class_tenant_roles_and_permission_grants_are_effective_only_inside_their_tenant(): void
    {
        $group = $this->lifecycle->createGroup($this->tenantA, $this->actorA, [
            'name' => 'Permission Evaluation Group', 'slug' => 'permission-evaluation-group',
        ]);
        $this->lifecycle->addMember($group, $this->memberA, $this->actorA);

        $makeRole = function (string $slug, string $permissionSlug): Role {
            $role = Role::query()->create([
                'name_en' => $slug, 'slug' => $slug.'-'.bin2hex(random_bytes(4)),
                'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
            ]);
            $permission = Permission::query()->create([
                'name_en' => $permissionSlug, 'slug' => $permissionSlug,
                'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
            ]);
            $role->permissions()->attach($permission->id, ['assigned_at' => now()]);
            return $role;
        };

        $userRole = $makeRole('User Role', 'a31.user-role.'.bin2hex(random_bytes(3)));
        $groupRole = $makeRole('Group Role', 'a31.group-role.'.bin2hex(random_bytes(3)));
        $tenantRole = $makeRole('Tenant Policy Role', 'a31.tenant-role.'.bin2hex(random_bytes(3)));
        $this->lifecycle->assignRoleToUser($this->tenantA, $this->memberA, $userRole, $this->actorA, 'user role test');
        $this->lifecycle->assignRoleToGroup($group, $groupRole, $this->actorA, 'group role test');
        $this->lifecycle->assignTenantRolePolicy($this->tenantA, $tenantRole, $this->actorA, 'tenant role policy test');

        $userPermission = Permission::query()->create([
            'name_en' => 'Scoped User Permission', 'slug' => 'a31.scoped-user.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $groupPermission = Permission::query()->create([
            'name_en' => 'Scoped Group Permission', 'slug' => 'a31.scoped-group.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $tenantPermission = Permission::query()->create([
            'name_en' => 'Tenant Policy Permission', 'slug' => 'a31.scoped-tenant.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $this->lifecycle->grantScopedPermissionToUser(
            $this->tenantA, $this->memberA, $userPermission, $this->actorA,
            'tenant', (int) $this->tenantA->id, 'user direct scoped permission'
        );
        $this->lifecycle->grantScopedPermissionToGroup(
            $group, $groupPermission, $this->actorA,
            'tenant', (int) $this->tenantA->id, 'group direct scoped permission'
        );
        $this->lifecycle->grantTenantPermissionPolicy(
            $this->tenantA, $tenantPermission, $this->actorA, 'tenant permission policy'
        );

        $authorization = app(AuthorizationService::class);
        foreach ([$userRole, $groupRole, $tenantRole] as $role) {
            $permissionSlug = (string) $role->permissions()->value('slug');
            self::assertTrue($authorization->hasPermission($permissionSlug, $this->memberA, $this->tenantA->id));
            self::assertFalse($authorization->hasPermission($permissionSlug, $this->memberA, $this->tenantB->id));
        }
        foreach ([$userPermission, $groupPermission, $tenantPermission] as $permission) {
            self::assertTrue($authorization->hasPermission($permission->slug, $this->memberA, $this->tenantA->id));
            self::assertFalse($authorization->hasPermission($permission->slug, $this->memberA, $this->tenantB->id));
        }

        $group->delete();
        $authorization->clearUserCache($this->memberA);
        self::assertFalse($authorization->hasPermission(
            (string) $groupRole->permissions()->value('slug'), $this->memberA, $this->tenantA->id
        ), 'A soft-deleted group must no longer contribute role permissions.');
        self::assertFalse($authorization->hasPermission(
            $groupPermission->slug, $this->memberA, $this->tenantA->id
        ), 'A soft-deleted group must no longer contribute direct scoped permissions.');
    }

    #[Test]
    public function scoped_permission_assignment_cannot_cross_its_permission_application(): void
    {
        $financeApplicationId = (int) DB::table('platform_applications')->insertGetId([
            'slug' => 'a31-finance-'.bin2hex(random_bytes(3)),
            'name_en' => 'A31 Finance',
            'domain' => 'a31-finance-'.bin2hex(random_bytes(3)).'.test',
            'is_active' => true,
            'is_frontend_ready' => false,
            'display_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $adminApplicationId = (int) DB::table('platform_applications')->insertGetId([
            'slug' => 'a31-admin-'.bin2hex(random_bytes(3)),
            'name_en' => 'A31 Admin',
            'domain' => 'a31-admin-'.bin2hex(random_bytes(3)).'.test',
            'is_active' => true,
            'is_frontend_ready' => false,
            'display_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $financeSlug = (string) DB::table('platform_applications')->where('id', $financeApplicationId)->value('slug');
        $adminSlug = (string) DB::table('platform_applications')->where('id', $adminApplicationId)->value('slug');
        $permission = Permission::query()->create([
            'name_en' => 'Finance Scoped Override',
            'slug' => 'a31.finance-only.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'application_id' => $financeApplicationId,
            'is_active' => true,
        ]);

        $this->lifecycle->grantScopedPermissionToUser(
            $this->tenantA, $this->memberA, $permission, $this->actorA,
            'tenant', (int) $this->tenantA->id, 'finance-only scoped grant'
        );

        $authorization = app(AuthorizationService::class);
        self::assertTrue($authorization->hasPermission($permission->slug, $this->memberA, $this->tenantA->id, $financeSlug));
        self::assertFalse($authorization->hasPermission($permission->slug, $this->memberA, $this->tenantA->id, $adminSlug));
    }

    #[Test]
    public function first_class_tenant_role_assignment_can_authorize_group_management(): void
    {
        $this->actorA->roles()->detach();

        $role = Role::query()->create([
            'name_en' => 'First-Class Tenant Assignment Manager',
            'slug' => 'a31-first-class-manager-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $permission = Permission::query()
            ->where('slug', 'platform.access.assignments.manage')
            ->where('tenant_id', $this->tenantA->id)
            ->firstOrFail();
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);
        DB::table('tenant_user_role_assignments')->insert([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->actorA->id,
            'role_id' => $role->id,
            'status' => 'active',
            'reason' => 'First-class tenant role authorization regression',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $group = $this->lifecycle->createGroup($this->tenantA, $this->actorA, [
            'name' => 'Created by First-Class Manager',
            'slug' => 'created-by-first-class-manager',
        ]);

        self::assertSame((int) $this->tenantA->id, (int) $group->tenant_id);
        $this->assertDatabaseHas('tenant_groups', [
            'id' => $group->id,
            'tenant_id' => $this->tenantA->id,
            'slug' => 'created-by-first-class-manager',
        ]);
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
