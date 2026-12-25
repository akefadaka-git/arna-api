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
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantAccessAssignmentService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantEffectiveAccessResolver;
use Symfony\Component\HttpKernel\Exception\HttpException;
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
    public function shared_catalogue_permissions_can_be_scoped_to_a_tenant_assignment(): void
    {
        $shared = Permission::factory()->create([
            'slug' => 'shared-ledger-permission-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant', 'tenant_id' => null, 'is_active' => true,
        ]);

        app(TenantContextService::class)->setTenantById((int) $this->tenantA->id);
        $assignment = app(TenantAccessAssignmentService::class)->assignScopedPermission(
            $this->userA, 'user', (int) $this->userA->id, (int) $shared->id,
            'Shared catalogue permission scoped to tenant A.',
        );
        $this->assertSame((int) $this->tenantA->id, (int) $assignment->tenant_id);


        $access = app(TenantEffectiveAccessResolver::class)->resolveForCurrentTenant($this->userA);
        $this->assertContains($shared->slug, array_column($access['permissions'], 'slug'));
    }

    #[Test]
    public function assignment_service_rejects_a_permission_owned_by_another_tenant(): void
    {
        app(TenantContextService::class)->setTenantById((int) $this->tenantA->id);

        $this->expectException(HttpException::class);
        app(TenantAccessAssignmentService::class)->assignScopedPermission(
            $this->userA, 'user', (int) $this->userA->id, (int) $this->permissionB->id,
            'Reject foreign tenant permission.',
        );
    }

    #[Test]
    public function cross_tenant_owned_permission_rows_are_never_effective_in_another_tenant(): void
    {
        DB::table('scoped_permission_assignments')->insert([
            'tenant_id' => $this->tenantA->id,
            'subject_type' => 'user',
            'subject_id' => $this->userA->id,
            'permission_id' => $this->permissionB->id,
            'scope_type' => 'tenant',
            'reason' => 'Raw cross-tenant row must remain ineffective.',
        ]);

        app(TenantContextService::class)->setTenantById((int) $this->tenantA->id);
        $access = app(TenantEffectiveAccessResolver::class)->resolveForCurrentTenant($this->userA);
        $this->assertNotContains($this->permissionB->slug, array_column($access['permissions'], 'slug'));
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

    #[Test]
    public function mysql_checks_reject_invalid_assignment_status(): void
    {
        $this->requireMysqlChecks();
        $this->expectException(QueryException::class);
        DB::table('tenant_user_role_assignments')->insert([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->userA->id,
            'role_id' => $this->roleA->id,
            'status' => 'pending',
            'reason' => 'Invalid lifecycle status',
        ]);
    }

    #[Test]
    public function mysql_checks_reject_invalid_assignment_validity_windows(): void
    {
        $this->requireMysqlChecks();
        $this->expectException(QueryException::class);
        DB::table('tenant_user_role_assignments')->insert([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->userA->id,
            'role_id' => $this->roleA->id,
            'reason' => 'Invalid assignment validity window',
            'valid_from' => now(),
            'valid_until' => now()->subSecond(),
        ]);
    }

    #[Test]
    public function mysql_checks_reject_revoked_rows_without_revocation_metadata(): void
    {
        $this->requireMysqlChecks();
        $this->expectException(QueryException::class);
        DB::table('tenant_user_role_assignments')->insert([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->userA->id,
            'role_id' => $this->roleA->id,
            'status' => 'revoked',
            'reason' => 'Invalid revocation metadata',
            'revoked_at' => null,
            'revocation_reason' => null,
        ]);
    }

    #[Test]
    public function mysql_checks_reject_expired_rows_without_expiry_timestamp(): void
    {
        $this->requireMysqlChecks();
        $this->expectException(QueryException::class);
        DB::table('tenant_user_role_assignments')->insert([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->userA->id,
            'role_id' => $this->roleA->id,
            'status' => 'expired',
            'reason' => 'Invalid expiry metadata',
            'expired_at' => null,
        ]);
    }

    #[Test]
    public function mysql_checks_reject_invalid_policy_target_combinations(): void
    {
        $this->requireMysqlChecks();
        $this->expectException(QueryException::class);
        DB::table('tenant_policy_assignments')->insert([
            'tenant_id' => $this->tenantA->id,
            'assignment_type' => 'role',
            'role_id' => $this->roleA->id,
            'permission_id' => $this->permissionA->id,
            'reason' => 'Both policy targets must not be populated',
        ]);
    }

    #[Test]
    public function mysql_checks_reject_non_tenant_scoped_permission_assignments(): void
    {
        $this->requireMysqlChecks();
        $this->expectException(QueryException::class);
        DB::table('scoped_permission_assignments')->insert([
            'tenant_id' => $this->tenantA->id,
            'subject_type' => 'user',
            'subject_id' => $this->userA->id,
            'permission_id' => $this->permissionA->id,
            'scope_type' => 'platform',
            'reason' => 'Scoped assignment must be tenant-only',
        ]);
    }

    #[Test]
    public function unique_active_keys_protect_group_role_scoped_permission_and_policy_history(): void
    {
        $this->requireMysqlChecks();

        $groupMembership = [
            'tenant_id' => $this->tenantA->id,
            'group_id' => $this->groupA->id,
            'user_id' => $this->userA->id,
            'reason' => 'Unique active group membership',
            'joined_at' => now(),
        ];
        DB::table('tenant_group_memberships')->insert($groupMembership);
        try {
            DB::table('tenant_group_memberships')->insert($groupMembership);
            self::fail('A duplicate active group membership must be rejected by MySQL.');
        } catch (QueryException) {
            $this->assertDatabaseCount('tenant_group_memberships', 1);
        }

        $groupRole = [
            'tenant_id' => $this->tenantA->id,
            'group_id' => $this->groupA->id,
            'role_id' => $this->roleA->id,
            'reason' => 'Unique active group role',
        ];
        DB::table('tenant_group_role_assignments')->insert($groupRole);
        try {
            DB::table('tenant_group_role_assignments')->insert($groupRole);
            self::fail('A duplicate active group role must be rejected by MySQL.');
        } catch (QueryException) {
            $this->assertDatabaseCount('tenant_group_role_assignments', 1);
        }

        $scoped = [
            'tenant_id' => $this->tenantA->id,
            'subject_type' => 'user',
            'subject_id' => $this->userA->id,
            'permission_id' => $this->permissionA->id,
            'scope_type' => 'tenant',
            'reason' => 'Unique active scoped permission',
        ];
        DB::table('scoped_permission_assignments')->insert($scoped);
        try {
            DB::table('scoped_permission_assignments')->insert($scoped);
            self::fail('A duplicate active scoped permission must be rejected by MySQL.');
        } catch (QueryException) {
            $this->assertDatabaseCount('scoped_permission_assignments', 1);
        }

        $policy = [
            'tenant_id' => $this->tenantA->id,
            'assignment_type' => 'permission',
            'permission_id' => $this->permissionA->id,
            'reason' => 'Unique active tenant policy',
        ];
        DB::table('tenant_policy_assignments')->insert($policy);
        try {
            DB::table('tenant_policy_assignments')->insert($policy);
            self::fail('A duplicate active tenant policy must be rejected by MySQL.');
        } catch (QueryException) {
            $this->assertDatabaseCount('tenant_policy_assignments', 1);
        }
    }

    private function requireMysqlChecks(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('MySQL CHECK constraints are exercised in the dedicated MySQL R1 gate.');
        }
    }


}
