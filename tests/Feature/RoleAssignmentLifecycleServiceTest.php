<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\UserRoleAssignment;
use MaaleArna\Arna\Core\Authorization\Services\RoleAssignmentLifecycleService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class RoleAssignmentLifecycleServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_assignment_writes_pivot_and_scope_record_atomically_and_idempotently(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create([
            'slug' => 'lifecycle-test-role',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $service = app(RoleAssignmentLifecycleService::class);
        $attributes = [
            'scope_type' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'status' => 'active',
            'reason' => 'Lifecycle service contract test.',
        ];

        $first = $service->assign($user, $role, $attributes, $user);
        $second = $service->assign($user, $role, $attributes, $user);

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseHas('user_has_roles', [
            'user_id' => $user->id,
            'role_id' => $role->id,
            'revoked_at' => null,
        ]);
        $this->assertDatabaseHas('user_role_assignments', [
            'id' => $first->id,
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_type' => 'platform',
            'status' => 'active',
            'revoked_at' => null,
        ]);
        $this->assertSame(1, UserRoleAssignment::query()
            ->where('user_id', $user->id)->where('role_id', $role->id)->count());
    }

    public function test_suspended_platform_admin_can_be_assigned_before_application_scope_is_configured(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create([
            'slug' => 'platform_admin',
            'scope' => 'application',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);

        $assignment = app(RoleAssignmentLifecycleService::class)->assign($user, $role, [
            'scope_type' => 'application',
            'tenant_id' => null,
            'application_id' => null,
            'status' => 'suspended',
            'reason' => 'Application scope is not configured yet.',
        ], $user);

        $this->assertDatabaseHas('user_role_assignments', [
            'id' => $assignment->id,
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_type' => 'application',
            'application_id' => null,
            'status' => 'suspended',
        ]);
    }

    public function test_revocation_updates_scope_record_and_canonical_pivot_together(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create([
            'slug' => 'lifecycle-revoke-role',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $service = app(RoleAssignmentLifecycleService::class);
        $assignment = $service->assign($user, $role, [
            'scope_type' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'status' => 'active',
            'reason' => 'Initial grant.',
        ], $user);

        $service->revoke($assignment, $user, 'Lifecycle revocation test.');

        $this->assertDatabaseHas('user_role_assignments', [
            'id' => $assignment->id,
            'status' => 'revoked',
            'revoked_by' => $user->id,
        ]);
        $this->assertDatabaseHas('user_has_roles', [
            'user_id' => $user->id,
            'role_id' => $role->id,
            'revoked_by' => $user->id,
        ]);
    }

    public function test_department_assignment_rejects_an_organization_unit_owned_by_another_tenant(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create([
            'slug' => 'manager',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'application_id' => null,
            'is_active' => true,
        ]);
        $foreignUnitId = DB::table('organization_units')->insertGetId([
            'tenant_id' => $otherTenant->id,
            'parent_id' => null,
            'legal_entity_id' => null,
            'code' => 'FOREIGN-DEPT-' . $otherTenant->id,
            'unit_type' => 'department',
            'name_am' => null,
            'name_en' => 'Foreign department',
            'status' => 'active',
            'lifecycle_reason' => 'Cross-tenant assignment regression.',
            'created_by' => $user->id,
            'updated_by' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            app(RoleAssignmentLifecycleService::class)->assign($user, $role, [
                'scope_type' => 'department',
                'tenant_id' => $tenant->id,
                'application_id' => null,
                'department_id' => $foreignUnitId,
                'status' => 'active',
                'reason' => 'Must reject cross-tenant department.',
            ], $user);
            $this->fail('Cross-tenant department assignment was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $this->assertDatabaseMissing('user_has_roles', [
            'user_id' => $user->id,
            'role_id' => $role->id,
        ]);
        $this->assertDatabaseMissing('user_role_assignments', [
            'user_id' => $user->id,
            'role_id' => $role->id,
        ]);
    }

    public function test_role_tenant_must_match_assignment_tenant(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create([
            'slug' => 'tenant-bound-role',
            'scope' => 'tenant',
            'tenant_id' => $otherTenant->id,
            'application_id' => null,
            'is_active' => true,
        ]);

        try {
            app(RoleAssignmentLifecycleService::class)->assign($user, $role, [
                'scope_type' => 'tenant',
                'tenant_id' => $tenant->id,
                'application_id' => null,
                'status' => 'active',
                'reason' => 'Must reject mismatched role tenant.',
            ], $user);
            $this->fail('Cross-tenant role assignment was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
    }
}
