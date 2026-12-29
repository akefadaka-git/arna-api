<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\UserRoleAssignment;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class TenantAuthorizationAssignmentsMySqlTest extends TestCase
{
    use RefreshDatabase;

    public function test_assignment_scope_lifecycle_and_audit_metadata_are_enforced(): void
    {
        self::assertTrue(Schema::hasColumns('user_role_assignments', [
            'user_id',
            'role_id',
            'tenant_id',
            'scope_type',
            'scope_id',
            'status',
            'starts_at',
            'expires_at',
            'revoked_at',
            'assigned_by',
            'revoked_by',
            'reason',
            'approval_reference',
        ]));

        $tenant = Tenant::factory()->create();
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id);
        $role = Role::query()->create([
            'name_en' => 'Employee',
            'slug' => 'employee',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);

        // The canonical pivot records role membership; this ledger row scopes
        // that membership to the active tenant and its lifecycle.
        $user->roles()->attach($role->id, [
            'assigned_at' => now(),
            'assigned_by' => $user->id,
        ]);

        $assignment = UserRoleAssignment::query()->create([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'tenant_id' => $tenant->id,
            'scope_type' => 'tenant',
            'scope_id' => $tenant->id,
            'status' => 'active',
            'starts_at' => now()->subMinute(),
            'assigned_by' => $user->id,
            'reason' => 'A1 acceptance assignment',
            'approval_reference' => 'A1-TEST-001',
        ]);

        self::assertTrue($assignment->fresh('role')->isEffective());
        self::assertDatabaseHas('user_role_assignments', [
            'id' => $assignment->id,
            'tenant_id' => $tenant->id,
            'scope_type' => 'tenant',
            'scope_id' => $tenant->id,
            'assigned_by' => $user->id,
            'approval_reference' => 'A1-TEST-001',
            'reason' => 'A1 acceptance assignment',
        ]);

        $assignment->forceFill(['expires_at' => now()->subSecond()])->save();
        self::assertFalse($assignment->fresh('role')->isEffective());

        $assignment->forceFill([
            'expires_at' => null,
            'status' => 'revoked',
            'revoked_at' => now(),
            'revoked_by' => $user->id,
            'revocation_reason' => 'A1 acceptance test revocation',
        ])->save();

        self::assertFalse($assignment->fresh('role')->isEffective());
        self::assertDatabaseHas('user_role_assignments', [
            'id' => $assignment->id,
            'status' => 'revoked',
            'revoked_by' => $user->id,
        ]);
    }

    public function test_scope_record_cannot_outlive_its_canonical_user_role_pivot(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id);
        $role = Role::query()->create([
            'name_en' => 'Employee',
            'slug' => 'employee',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);

        $user->roles()->attach($role->id, [
            'assigned_at' => now(),
            'assigned_by' => $user->id,
        ]);

        $assignment = UserRoleAssignment::query()->create([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'tenant_id' => $tenant->id,
            'scope_type' => 'tenant',
            'scope_id' => $tenant->id,
            'status' => 'active',
            'assigned_by' => $user->id,
            'reason' => 'Canonical pivot cascade acceptance',
        ]);

        $user->roles()->detach($role->id);

        self::assertDatabaseMissing('user_role_assignments', ['id' => $assignment->id]);
    }
}
