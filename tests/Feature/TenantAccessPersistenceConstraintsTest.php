<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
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
    private Permission $permissionB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requireMysql();
        $this->tenantA = Tenant::factory()->create(['is_active' => true]);
        $this->tenantB = Tenant::factory()->create(['is_active' => true]);
        $this->userA = User::factory()->create(['is_active' => true]);
        $this->userB = User::factory()->create(['is_active' => true]);

        foreach ([[$this->tenantA, $this->userA], [$this->tenantB, $this->userB]] as [$tenant, $user]) {
            DB::table('tenant_memberships')->insert([
                'tenant_id' => $tenant->id, 'user_id' => $user->id, 'status' => 'active',
                'joined_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->groupA = TenantGroup::query()->create([
            'tenant_id' => $this->tenantA->id, 'name' => 'Tenant A Group',
            'slug' => 'tenant-a-group', 'is_active' => true,
        ]);
        $this->roleA = $this->makeRole($this->tenantA, 'role-a');
        $this->roleB = $this->makeRole($this->tenantB, 'role-b');
        $this->permissionB = Permission::query()->create([
            'name_en' => 'Tenant B Permission', 'slug' => 'tenant-b.permission',
            'scope' => 'tenant', 'tenant_id' => $this->tenantB->id, 'is_active' => true,
        ]);
    }

    #[Test]
    public function application_scope_reference_cannot_be_silently_nulled_while_assignment_history_exists(): void
    {
        $application = PlatformApplication::query()->create([
            'name_am' => 'ፋይናንስ', 'name_en' => 'Finance',
            'slug' => 'finance-history-test', 'domain' => 'finance-history-test.example.test',
            'is_active' => true,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Finance Manager', 'slug' => 'finance-manager-history-test',
            'scope' => 'application', 'tenant_id' => $this->tenantA->id,
            'application_id' => $application->id, 'is_active' => true,
        ]);
        DB::table('user_has_roles')->insert([
            'user_id' => $this->userA->id, 'role_id' => $role->id,
            'assigned_at' => now(), 'assigned_by' => null,
        ]);
        DB::table('user_role_assignments')->insert([
            'user_id' => $this->userA->id, 'role_id' => $role->id,
            'tenant_id' => $this->tenantA->id, 'application_id' => $application->id,
            'scope_type' => 'application', 'scope_id' => $application->id,
            'status' => 'active', 'starts_at' => now(),
            'reason' => 'Preserve application-scoped role history',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $foreignKey = DB::selectOne(
            "SELECT rc.DELETE_RULE, kcu.REFERENCED_TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS rc
             JOIN information_schema.KEY_COLUMN_USAGE kcu
               ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
              AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
             WHERE rc.CONSTRAINT_SCHEMA = DATABASE()
               AND kcu.TABLE_NAME = 'user_role_assignments'
               AND kcu.COLUMN_NAME = 'application_id'"
        );
        self::assertNotNull($foreignKey, 'The canonical application scope foreign key must exist.');
        self::assertContains(strtoupper($foreignKey->DELETE_RULE), ['RESTRICT', 'NO ACTION']);
        self::assertSame('platform_applications', $foreignKey->REFERENCED_TABLE_NAME);
        self::assertSame(1, (int) DB::selectOne('SELECT @@FOREIGN_KEY_CHECKS AS enabled')->enabled);
        $this->assertDatabaseHas('user_role_assignments', [
            'user_id' => $this->userA->id, 'role_id' => $role->id,
            'application_id' => $application->id, 'status' => 'active',
        ]);

        try {
            DB::table('platform_applications')->where('id', $application->id)->delete();
            self::fail('Deleting an application must not silently erase an active role assignment scope.');
        } catch (QueryException) {
            $this->assertDatabaseHas('user_role_assignments', [
                'user_id' => $this->userA->id, 'role_id' => $role->id,
                'application_id' => $application->id, 'status' => 'active',
            ]);
        }
    }

    #[Test]
    public function canonical_role_scope_records_extend_the_pivot_and_the_competing_table_is_absent(): void
    {
        self::assertTrue(Schema::hasTable('user_has_roles'));
        self::assertTrue(Schema::hasTable('user_role_assignments'));
        self::assertFalse(Schema::hasTable('tenant_user_role_assignments'));
        self::assertFalse(Schema::hasColumn('tenant_policy_assignments', 'role_id'));
    }

    #[Test]
    public function role_scope_record_requires_the_canonical_user_role_pivot(): void
    {
        try {
            DB::table('user_role_assignments')->insert($this->roleAssignmentRow(
                $this->tenantA, $this->userA, $this->roleA
            ));
            self::fail('A role scope record without user_has_roles membership must be rejected.');
        } catch (QueryException) {
            $this->assertDatabaseCount('user_role_assignments', 0);
        }
    }

    #[Test]
    public function role_scope_record_rejects_a_role_owned_by_another_tenant(): void
    {
        $this->userB->roles()->attach($this->roleB->id, ['assigned_at' => now()]);
        $row = $this->roleAssignmentRow($this->tenantA, $this->userB, $this->roleB);

        try {
            DB::table('user_role_assignments')->insert($row);
            self::fail('A tenant cannot scope a role owned by another tenant.');
        } catch (QueryException) {
            $this->assertDatabaseCount('user_role_assignments', 0);
        }
    }

    #[Test]
    public function only_one_active_direct_role_assignment_can_exist_for_a_membership(): void
    {
        $this->userA->roles()->attach($this->roleA->id, ['assigned_at' => now()]);
        $row = $this->roleAssignmentRow($this->tenantA, $this->userA, $this->roleA);
        DB::table('user_role_assignments')->insert($row);

        try {
            DB::table('user_role_assignments')->insert($row);
            self::fail('A duplicate active canonical role assignment must be rejected.');
        } catch (QueryException) {
            $this->assertDatabaseCount('user_role_assignments', 1);
        }

        DB::table('user_role_assignments')->where('user_id', $this->userA->id)
            ->where('role_id', $this->roleA->id)->update([
                'status' => 'revoked', 'revoked_at' => now(),
                'revocation_reason' => 'Constraint test revocation.',
            ]);
        DB::table('user_role_assignments')->insert($row);
        $this->assertDatabaseCount('user_role_assignments', 2);
    }

    #[Test]
    public function group_membership_cannot_cross_tenant_membership_boundary(): void
    {
        try {
            DB::table('tenant_group_memberships')->insert([
                'tenant_id' => $this->tenantA->id, 'group_id' => $this->groupA->id,
                'user_id' => $this->userB->id, 'status' => 'active', 'assigned_at' => now(),
                'joined_at' => now(), 'valid_from' => now(), 'reason' => 'Cross-tenant test',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            self::fail('A user without tenant A membership cannot join tenant A group.');
        } catch (QueryException) {
            $this->assertDatabaseCount('tenant_group_memberships', 0);
        }
    }

    #[Test]
    public function group_role_and_tenant_policy_assignments_reject_foreign_tenant_targets(): void
    {
        try {
            DB::table('tenant_group_role_assignments')->insert([
                'tenant_id' => $this->tenantA->id, 'group_id' => $this->groupA->id,
                'role_id' => $this->roleB->id, 'status' => 'active', 'assigned_at' => now(),
                'valid_from' => now(), 'reason' => 'Cross-tenant role test',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            self::fail('A tenant group cannot receive another tenant role.');
        } catch (QueryException) {
            $this->assertDatabaseCount('tenant_group_role_assignments', 0);
        }

        try {
            DB::table('tenant_policy_assignments')->insert([
                'tenant_id' => $this->tenantA->id, 'assignment_type' => 'permission',
                'permission_id' => $this->permissionB->id, 'status' => 'active',
                'assigned_at' => now(), 'valid_from' => now(),
                'reason' => 'Cross-tenant tenant-policy permission test',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            self::fail('A tenant policy cannot target another tenant permission.');
        } catch (QueryException) {
            $this->assertDatabaseCount('tenant_policy_assignments', 0);
        }
    }

    #[Test]
    public function mysql_rejects_invalid_role_assignment_lifecycle_metadata(): void
    {
        $this->userA->roles()->attach($this->roleA->id, ['assigned_at' => now()]);
        $base = $this->roleAssignmentRow($this->tenantA, $this->userA, $this->roleA);

        foreach ([
            array_merge($base, ['status' => 'unknown']),
            array_merge($base, ['starts_at' => now(), 'expires_at' => now()->subDay()]),
            array_merge($base, ['scope_id' => $this->tenantB->id]),
            array_merge($base, ['status' => 'revoked']),
            array_merge($base, ['status' => 'expired']),
        ] as $invalid) {
            try {
                DB::table('user_role_assignments')->insert($invalid);
                self::fail('MySQL must reject an invalid role assignment lifecycle row.');
            } catch (QueryException) {
                $this->assertDatabaseCount('user_role_assignments', 0);
            }
        }
    }

    private function roleAssignmentRow(Tenant $tenant, User $user, Role $role): array
    {
        return [
            'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role_id' => $role->id,
            'scope_type' => 'tenant', 'scope_id' => $tenant->id, 'status' => 'active',
            'starts_at' => now(), 'reason' => 'Canonical role assignment constraint test',
            'created_at' => now(), 'updated_at' => now(),
        ];
    }

    private function makeRole(Tenant $tenant, string $slug): Role
    {
        return Role::query()->create([
            'name_en' => strtoupper($slug), 'slug' => $slug,
            'scope' => 'tenant', 'tenant_id' => $tenant->id, 'is_active' => true,
        ]);
    }

    private function requireMysql(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('This persistence contract is validated on MySQL 8.0.32.');
        }
    }
}
