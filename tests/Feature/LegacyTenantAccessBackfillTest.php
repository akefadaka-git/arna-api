<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class LegacyTenantAccessBackfillTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_backfills_only_active_tenant_owned_legacy_grants_and_is_safe_to_rerun(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $activeUser = User::factory()->create(['is_active' => true]);
        $suspendedUser = User::factory()->create(['is_active' => true]);
        $multiTenantUser = User::factory()->create(['is_active' => true]);

        DB::table('tenant_memberships')->insert([
            ['tenant_id' => $tenantA->id, 'user_id' => $activeUser->id, 'status' => 'active',
                'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()],
            ['tenant_id' => $tenantA->id, 'user_id' => $suspendedUser->id, 'status' => 'suspended',
                'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()],
            ['tenant_id' => $tenantA->id, 'user_id' => $multiTenantUser->id, 'status' => 'active',
                'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()],
            ['tenant_id' => $tenantB->id, 'user_id' => $multiTenantUser->id, 'status' => 'active',
                'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        ]);

        $roleA = Role::create([
            'slug' => 'legacy-backfill-tenant-a-'.bin2hex(random_bytes(3)),
            'name_en' => 'Tenant A role', 'scope' => 'tenant', 'tenant_id' => $tenantA->id,
            'is_active' => true,
        ]);
        $roleB = Role::create([
            'slug' => 'legacy-backfill-tenant-b-'.bin2hex(random_bytes(3)),
            'name_en' => 'Tenant B role', 'scope' => 'tenant', 'tenant_id' => $tenantB->id,
            'is_active' => true,
        ]);

        $assignedAt = now()->subDay();
        DB::table('user_has_roles')->insert([
            ['user_id' => $activeUser->id, 'role_id' => $roleA->id, 'assigned_at' => $assignedAt, 'assigned_by' => null],
            ['user_id' => $suspendedUser->id, 'role_id' => $roleA->id, 'assigned_at' => $assignedAt, 'assigned_by' => null],
            ['user_id' => $activeUser->id, 'role_id' => $roleB->id, 'assigned_at' => $assignedAt, 'assigned_by' => null],
        ]);

        $tenantPermission = Permission::factory()->create([
            'slug' => 'legacy.backfill.tenant.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $tenantA->id, 'is_active' => true,
        ]);
        $sharedPermission = Permission::factory()->create([
            'slug' => 'legacy.backfill.shared.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => null, 'is_active' => true,
        ]);
        DB::table('user_has_permissions')->insert([
            ['user_id' => $activeUser->id, 'permission_id' => $tenantPermission->id,
                'assigned_at' => $assignedAt, 'assigned_by' => null, 'created_at' => $assignedAt, 'updated_at' => $assignedAt],
            ['user_id' => $activeUser->id, 'permission_id' => $sharedPermission->id,
                'assigned_at' => $assignedAt, 'assigned_by' => null, 'created_at' => $assignedAt, 'updated_at' => $assignedAt],
            ['user_id' => $multiTenantUser->id, 'permission_id' => $sharedPermission->id,
                'assigned_at' => $assignedAt, 'assigned_by' => null, 'created_at' => $assignedAt, 'updated_at' => $assignedAt],
        ]);

        $migration = require database_path('migrations/2026_12_25_000001_backfill_legacy_tenant_access_assignments.php');
        $migration->up();

        $roleGrant = DB::table('tenant_user_role_assignments')
            ->where('tenant_id', $tenantA->id)->where('user_id', $activeUser->id)->where('role_id', $roleA->id)
            ->first();
        $this->assertNotNull($roleGrant);
        $this->assertSame('active', $roleGrant->status);
        $this->assertSame($assignedAt->toDateTimeString(), (string) $roleGrant->valid_from);

        $this->assertDatabaseMissing('tenant_user_role_assignments', [
            'tenant_id' => $tenantA->id, 'user_id' => $suspendedUser->id, 'role_id' => $roleA->id,
        ]);
        $this->assertDatabaseMissing('tenant_user_role_assignments', [
            'tenant_id' => $tenantB->id, 'user_id' => $activeUser->id, 'role_id' => $roleB->id,
        ]);

        $directGrant = DB::table('scoped_permission_assignments')
            ->where('tenant_id', $tenantA->id)->where('subject_type', 'user')
            ->where('subject_id', $activeUser->id)->where('permission_id', $tenantPermission->id)->first();
        $this->assertNotNull($directGrant);
        $this->assertSame('active', $directGrant->status);
        $this->assertDatabaseMissing('scoped_permission_assignments', [
            'tenant_id' => $tenantA->id, 'subject_type' => 'user',
            'subject_id' => $activeUser->id, 'permission_id' => $sharedPermission->id,
        ]);
        $this->assertDatabaseMissing('scoped_permission_assignments', [
            'subject_type' => 'user', 'subject_id' => $multiTenantUser->id,
            'permission_id' => $sharedPermission->id,
        ]);

        DB::table('tenant_user_role_assignments')->where('id', $roleGrant->id)->update([
            'status' => 'revoked', 'revoked_at' => now(), 'revocation_reason' => 'Revoked for idempotency test',
        ]);
        $migration->up();

        $this->assertDatabaseHas('tenant_user_role_assignments', [
            'id' => $roleGrant->id, 'status' => 'revoked',
        ]);
        $this->assertSame(1, DB::table('tenant_user_role_assignments')
            ->where('tenant_id', $tenantA->id)->where('user_id', $activeUser->id)->where('role_id', $roleA->id)->count());
    }
}
