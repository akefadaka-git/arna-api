<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroup;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class TenantAccessPersistenceConstraintsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;
    private Tenant $tenantB;
    private User $userA;
    private User $userB;
    private TenantGroup $groupA;
    private Role $roleA;
    private Role $roleB;
    private Permission $permissionA;
    private Permission $permissionB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantA = Tenant::factory()->create(['is_active' => true]);
        $this->tenantB = Tenant::factory()->create(['is_active' => true]);
        $this->userA = User::factory()->create(['is_active' => true]);
        $this->userB = User::factory()->create(['is_active' => true]);

        foreach ([[$this->tenantA, $this->userA], [$this->tenantB, $this->userB]] as [$tenant, $user]) {
            DB::table('tenant_memberships')->insert([
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->groupA = TenantGroup::query()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Tenant A Group',
            'slug' => 'tenant-a-group',
            'is_active' => true,
        ]);

        $this->roleA = $this->makeRole($this->tenantA, 'role-a');
        $this->roleB = $this->makeRole($this->tenantB, 'role-b');
        $this->permissionA = $this->makePermission($this->tenantA, 'permission-a');
        $this->permissionB = $this->makePermission($this->tenantB, 'permission-b');
    }

    #[Test]
    public function group_membership_composite_foreign_key_rejects_a_user_from_another_tenant(): void
    {
        $this->expectException(QueryException::class);

        DB::table('tenant_group_memberships')->insert([
            'tenant_id' => $this->tenantA->id,
            'group_id' => $this->groupA->id,
            'user_id' => $this->userB->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
    }

    #[Test]
    public function direct_role_assignment_composite_foreign_key_rejects_a_foreign_tenant_role(): void
    {
        $this->expectException(QueryException::class);

        DB::table('tenant_user_role_assignments')->insert([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->userA->id,
            'role_id' => $this->roleB->id,
            'reason' => 'Cross-tenant role must be rejected',
        ]);
    }

    #[Test]
    public function group_role_assignment_composite_foreign_key_rejects_a_foreign_tenant_role(): void
    {
        $this->expectException(QueryException::class);

        DB::table('tenant_group_role_assignments')->insert([
            'tenant_id' => $this->tenantA->id,
            'group_id' => $this->groupA->id,
            'role_id' => $this->roleB->id,
            'reason' => 'Cross-tenant role must be rejected',
        ]);
    }

    #[Test]
    public function scoped_permission_composite_foreign_key_rejects_a_foreign_tenant_permission(): void
    {
        $this->expectException(QueryException::class);

        DB::table('scoped_permission_assignments')->insert([
            'tenant_id' => $this->tenantA->id,
            'subject_type' => 'user',
            'subject_id' => $this->userA->id,
            'permission_id' => $this->permissionB->id,
            'scope_type' => 'tenant',
            'reason' => 'Cross-tenant permission must be rejected',
        ]);
    }

    #[Test]
    public function tenant_policy_composite_foreign_key_rejects_a_foreign_tenant_permission(): void
    {
        $this->expectException(QueryException::class);

        DB::table('tenant_policy_assignments')->insert([
            'tenant_id' => $this->tenantA->id,
            'assignment_type' => 'permission',
            'permission_id' => $this->permissionB->id,
            'reason' => 'Cross-tenant policy must be rejected',
        ]);
    }

    #[Test]
    public function unique_active_key_prevents_duplicate_live_role_grants(): void
    {
        $values = [
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->userA->id,
            'role_id' => $this->roleA->id,
            'reason' => 'Approved tenant role assignment',
        ];
        DB::table('tenant_user_role_assignments')->insert($values);

        $this->expectException(QueryException::class);
        DB::table('tenant_user_role_assignments')->insert($values);
    }

    private function makeRole(Tenant $tenant, string $slug): Role
    {
        return Role::query()->create([
            'name_en' => $slug,
            'slug' => $slug.'-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
    }

    private function makePermission(Tenant $tenant, string $slug): Permission
    {
        return Permission::query()->create([
            'name_en' => $slug,
            'slug' => $slug.'-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
    }
}
