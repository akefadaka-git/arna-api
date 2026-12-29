<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantAccessManagementService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Tests\TestCase;

final class TenantAuthorizationAssignmentsMySqlTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_assignment_schema_is_present_after_clean_migration(): void
    {
        foreach ([
            'tenant_groups',
            'tenant_group_memberships',
            'tenant_group_role_assignments',
            'tenant_user_role_assignments',
            'scoped_permission_assignments',
            'tenant_policy_assignments',
        ] as $table) {
            self::assertTrue(Schema::hasTable($table), "Missing tenant authorization table: {$table}");
        }

        self::assertTrue(Schema::hasColumns('tenant_user_role_assignments', [
            'tenant_id', 'user_id', 'role_id', 'status', 'starts_at', 'ends_at',
            'assigned_by', 'revoked_by', 'revoked_at', 'reason',
        ]));
        self::assertTrue(Schema::hasColumns('scoped_permission_assignments', [
            'tenant_id', 'subject_type', 'subject_id', 'permission_id', 'scope_type',
            'status', 'starts_at', 'ends_at', 'assigned_by', 'revoked_by', 'revoked_at',
        ]));
    }

    public function test_direct_role_assignment_obeys_effective_window_and_revocation(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $member = User::factory()->create(['is_active' => true]);
        $this->addMembership($tenant, $actor);
        $this->addMembership($tenant, $member);

        $permission = $this->tenantPermission($tenant, 'mysql.direct.'.bin2hex(random_bytes(4)));
        $role = $this->tenantRole($tenant, 'mysql-direct-'.bin2hex(random_bytes(4)));
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);

        app(TenantContextService::class)->setTenantById((int) $tenant->id);
        $management = app(TenantAccessManagementService::class);
        $authorization = app(AuthorizationService::class);

        $assignment = $management->assignUserRole(
            (int) $member->id,
            (int) $role->id,
            (int) $actor->id,
            ['starts_at' => now()->addHour()->toDateTimeString(), 'reason' => 'Future-dated assignment'],
        );

        self::assertSame('active', $assignment['status']);
        self::assertSame((int) $actor->id, (int) $assignment['assigned_by']);
        self::assertSame('Future-dated assignment', $assignment['reason']);
        self::assertFalse($authorization->hasPermission($permission->slug, $member, (int) $tenant->id));

        $management->assignUserRole(
            (int) $member->id,
            (int) $role->id,
            (int) $actor->id,
            [
                'starts_at' => now()->subMinute()->toDateTimeString(),
                'ends_at' => now()->addHour()->toDateTimeString(),
                'reason' => 'Approved effective assignment',
            ],
        );

        self::assertTrue($authorization->hasPermission($permission->slug, $member, (int) $tenant->id));

        DB::table('tenant_user_role_assignments')
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $member->id)
            ->where('role_id', $role->id)
            ->update([
                'status' => 'revoked',
                'revoked_by' => $actor->id,
                'revoked_at' => now(),
                'updated_at' => now(),
            ]);
        $authorization->clearUserCache($member);

        self::assertFalse($authorization->hasPermission($permission->slug, $member, (int) $tenant->id));
        $this->assertDatabaseHas('tenant_user_role_assignments', [
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'role_id' => $role->id,
            'status' => 'revoked',
            'revoked_by' => $actor->id,
        ]);
    }

    public function test_group_role_assignment_requires_active_tenant_membership_and_stays_tenant_scoped(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $member = User::factory()->create(['is_active' => true]);

        foreach ([$tenantA, $tenantB] as $tenant) {
            $this->addMembership($tenant, $actor);
            $this->addMembership($tenant, $member);
        }

        $permission = $this->tenantPermission($tenantA, 'mysql.group.'.bin2hex(random_bytes(4)));
        $role = $this->tenantRole($tenantA, 'mysql-group-'.bin2hex(random_bytes(4)));
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);

        $context = app(TenantContextService::class);
        $context->setTenantById((int) $tenantA->id);
        $management = app(TenantAccessManagementService::class);
        $group = $management->createGroup([
            'name' => 'MySQL Acceptance Group',
            'slug' => 'mysql-acceptance-'.bin2hex(random_bytes(3)),
        ], (int) $actor->id);
        $management->addMember((int) $group->id, (int) $member->id, (int) $actor->id);
        $assignment = $management->assignGroupRole(
            (int) $group->id,
            (int) $role->id,
            (int) $actor->id,
            ['reason' => 'Approved group role'],
        );

        self::assertSame((int) $tenantA->id, (int) $assignment['tenant_id']);
        $authorization = app(AuthorizationService::class);
        self::assertTrue($authorization->hasPermission($permission->slug, $member, (int) $tenantA->id));

        $context->setTenantById((int) $tenantB->id);
        self::assertFalse($authorization->hasPermission($permission->slug, $member, (int) $tenantB->id));
    }

    private function addMembership(Tenant $tenant, User $user): void
    {
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function tenantPermission(Tenant $tenant, string $slug): Permission
    {
        return Permission::query()->create([
            'name_en' => $slug,
            'slug' => $slug,
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
    }

    private function tenantRole(Tenant $tenant, string $slug): Role
    {
        return Role::query()->create([
            'name_en' => $slug,
            'slug' => $slug,
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
    }
}
