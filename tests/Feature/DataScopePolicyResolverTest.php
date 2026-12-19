<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\DataScopePolicyResolver;
use MaaleArna\Arna\Core\Authorization\Services\RoleAssignmentLifecycleService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class DataScopePolicyResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_own_scope_allows_only_the_users_own_record(): void
    {
        [$user, $tenant, $permission] = $this->fixture();
        $this->insertPolicy($user, $tenant, $permission, 'user', $user->id, 'own');

        $resolver = app(DataScopePolicyResolver::class);
        $this->assertTrue($resolver->allows($user, $permission->slug, $tenant->id, [
            'record_tenant_id' => $tenant->id, 'record_owner_id' => $user->id,
        ]));
        $this->assertFalse($resolver->allows($user, $permission->slug, $tenant->id, [
            'record_tenant_id' => $tenant->id, 'record_owner_id' => $user->id + 100,
        ]));
    }

    public function test_deny_scope_policy_overrides_a_matching_allow_policy(): void
    {
        [$user, $tenant, $permission] = $this->fixture();
        foreach (['allow', 'deny'] as $effect) {
            $this->insertPolicy($user, $tenant, $permission, 'user', $user->id, 'tenant', $effect);
        }

        $this->assertFalse(app(DataScopePolicyResolver::class)->allows(
            $user, $permission->slug, $tenant->id, ['record_tenant_id' => $tenant->id]
        ));
    }

    public function test_data_scope_resolver_fails_closed_without_active_tenant_membership(): void
    {
        [$user, $tenant, $permission] = $this->fixture();
        DB::table('tenant_memberships')->where('user_id', $user->id)
            ->where('tenant_id', $tenant->id)->update(['status' => 'inactive']);
        $this->insertPolicy($user, $tenant, $permission, 'user', $user->id, 'tenant');

        $this->assertFalse(app(DataScopePolicyResolver::class)->allows(
            $user, $permission->slug, $tenant->id, ['record_tenant_id' => $tenant->id]
        ));
    }

    public function test_pivot_only_role_cannot_satisfy_a_role_subject_data_scope_policy(): void
    {
        [$user, $tenant, $permission] = $this->fixture();
        $role = Role::factory()->create([
            'slug' => 'data-scope-pivot-only',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'application_id' => null,
            'is_active' => true,
        ]);
        DB::table('user_has_roles')->insert([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'tenant_id' => $tenant->id,
            'assigned_at' => now(),
            'assigned_by' => $user->id,
            'starts_at' => now()->subMinute(),
        ]);
        $this->insertPolicy($user, $tenant, $permission, 'role', $role->id, 'tenant');

        $this->assertFalse(app(DataScopePolicyResolver::class)->allows(
            $user, $permission->slug, $tenant->id, ['record_tenant_id' => $tenant->id]
        ));
    }

    public function test_active_lifecycle_assignment_can_satisfy_a_role_subject_data_scope_policy(): void
    {
        [$user, $tenant, $permission] = $this->fixture();
        $role = Role::factory()->create([
            'slug' => 'data-scope-effective-role',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'application_id' => null,
            'is_active' => true,
        ]);
        app(RoleAssignmentLifecycleService::class)->assign($user, $role, [
            'scope_type' => 'tenant',
            'tenant_id' => $tenant->id,
            'application_id' => null,
            'status' => 'active',
            'reason' => 'Data-scope lifecycle regression.',
        ], $user);
        $this->insertPolicy($user, $tenant, $permission, 'role', $role->id, 'tenant');

        $this->assertTrue(app(DataScopePolicyResolver::class)->allows(
            $user, $permission->slug, $tenant->id, ['record_tenant_id' => $tenant->id]
        ));
    }

    public function test_expired_lifecycle_assignment_cannot_satisfy_a_role_subject_data_scope_policy(): void
    {
        [$user, $tenant, $permission] = $this->fixture();
        $role = Role::factory()->create([
            'slug' => 'data-scope-expired-role',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'application_id' => null,
            'is_active' => true,
        ]);
        app(RoleAssignmentLifecycleService::class)->assign($user, $role, [
            'scope_type' => 'tenant',
            'tenant_id' => $tenant->id,
            'application_id' => null,
            'status' => 'active',
            'starts_at' => now()->subDays(2),
            'expires_at' => now()->subMinute(),
            'reason' => 'Expired data-scope lifecycle regression.',
        ], $user);
        $this->insertPolicy($user, $tenant, $permission, 'role', $role->id, 'tenant');

        $this->assertFalse(app(DataScopePolicyResolver::class)->allows(
            $user, $permission->slug, $tenant->id, ['record_tenant_id' => $tenant->id]
        ));
    }

    public function test_data_scope_role_assignment_from_another_tenant_is_not_effective(): void
    {
        [$user, $tenant, $permission] = $this->fixture();
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $role = Role::factory()->create([
            'slug' => 'data-scope-other-tenant-role',
            'scope' => 'tenant',
            'tenant_id' => $otherTenant->id,
            'application_id' => null,
            'is_active' => true,
        ]);
        $this->insertPolicy($user, $tenant, $permission, 'role', $role->id, 'tenant');

        // Simulate a legacy/corrupt row bypassing the lifecycle service.
        DB::table('user_has_roles')->insert([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'tenant_id' => $tenant->id,
            'assigned_at' => now(),
            'assigned_by' => $user->id,
            'starts_at' => now()->subMinute(),
        ]);
        DB::table('user_role_assignments')->insert([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'tenant_id' => $otherTenant->id,
            'scope_type' => 'tenant',
            'status' => 'active',
            'starts_at' => now()->subMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertFalse(app(DataScopePolicyResolver::class)->allows(
            $user, $permission->slug, $tenant->id, ['record_tenant_id' => $tenant->id]
        ));
    }

    private function insertPolicy(
        User $user,
        Tenant $tenant,
        Permission $permission,
        string $subjectType,
        int $subjectId,
        string $scope,
        string $effect = 'allow'
    ): void {
        DB::table('access_data_scope_policies')->insert([
            'permission_id' => $permission->id,
            'tenant_id' => $tenant->id,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'scope' => $scope,
            'effect' => $effect,
            'reason' => 'Data-scope lifecycle regression.',
            'created_by' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function fixture(): array
    {
        $user = User::factory()->create(['is_active' => true]);
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user->tenants()->attach($tenant->id, [
            'joined_at' => now(),
            'status' => 'active',
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'shareholder.statement.view',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'application_id' => null,
            'is_active' => true,
            'is_system' => false,
        ]);

        return [$user, $tenant, $permission];
    }
}
