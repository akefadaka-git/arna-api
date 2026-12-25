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
    public function it_backfills_only_unambiguous_active_grants_and_preserves_expired_or_revoked_state(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $inactiveTenant = Tenant::factory()->create(['is_active' => false]);

        $activeUser = User::factory()->create(['is_active' => true]);
        $suspendedUser = User::factory()->create(['is_active' => true]);
        $revokedUser = User::factory()->create(['is_active' => true]);
        $multiTenantUser = User::factory()->create(['is_active' => true]);
        $otherTenantUser = User::factory()->create(['is_active' => true]);
        $inactiveTenantUser = User::factory()->create(['is_active' => true]);
        $inactiveUser = User::factory()->create(['is_active' => false]);
        $expiredLedgerUser = User::factory()->create(['is_active' => true]);
        $expiredDirectLedgerUser = User::factory()->create(['is_active' => true]);
        $revokedDirectLedgerUser = User::factory()->create(['is_active' => true]);
        $assigner = User::factory()->create(['is_active' => true]);

        $joinedAt = now()->subDays(10);
        DB::table('tenant_memberships')->insert([
            ['tenant_id' => $tenantA->id, 'user_id' => $activeUser->id, 'status' => 'active', 'joined_at' => $joinedAt, 'created_at' => $joinedAt, 'updated_at' => $joinedAt],
            ['tenant_id' => $tenantA->id, 'user_id' => $suspendedUser->id, 'status' => 'suspended', 'joined_at' => $joinedAt, 'created_at' => $joinedAt, 'updated_at' => $joinedAt],
            ['tenant_id' => $tenantA->id, 'user_id' => $revokedUser->id, 'status' => 'revoked', 'joined_at' => $joinedAt, 'created_at' => $joinedAt, 'updated_at' => $joinedAt],
            ['tenant_id' => $tenantA->id, 'user_id' => $multiTenantUser->id, 'status' => 'active', 'joined_at' => $joinedAt, 'created_at' => $joinedAt, 'updated_at' => $joinedAt],
            ['tenant_id' => $tenantB->id, 'user_id' => $multiTenantUser->id, 'status' => 'active', 'joined_at' => $joinedAt, 'created_at' => $joinedAt, 'updated_at' => $joinedAt],
            ['tenant_id' => $tenantB->id, 'user_id' => $otherTenantUser->id, 'status' => 'active', 'joined_at' => $joinedAt, 'created_at' => $joinedAt, 'updated_at' => $joinedAt],
            ['tenant_id' => $inactiveTenant->id, 'user_id' => $inactiveTenantUser->id, 'status' => 'active', 'joined_at' => $joinedAt, 'created_at' => $joinedAt, 'updated_at' => $joinedAt],
            ['tenant_id' => $tenantA->id, 'user_id' => $inactiveUser->id, 'status' => 'active', 'joined_at' => $joinedAt, 'created_at' => $joinedAt, 'updated_at' => $joinedAt],
            ['tenant_id' => $tenantA->id, 'user_id' => $expiredLedgerUser->id, 'status' => 'active', 'joined_at' => $joinedAt, 'created_at' => $joinedAt, 'updated_at' => $joinedAt],
            ['tenant_id' => $tenantA->id, 'user_id' => $expiredDirectLedgerUser->id, 'status' => 'active', 'joined_at' => $joinedAt, 'created_at' => $joinedAt, 'updated_at' => $joinedAt],
            ['tenant_id' => $tenantA->id, 'user_id' => $revokedDirectLedgerUser->id, 'status' => 'active', 'joined_at' => $joinedAt, 'created_at' => $joinedAt, 'updated_at' => $joinedAt],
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
        $inactiveRole = Role::create([
            'slug' => 'legacy-backfill-inactive-role-'.bin2hex(random_bytes(3)),
            'name_en' => 'Inactive role', 'scope' => 'tenant', 'tenant_id' => $tenantA->id,
            'is_active' => false,
        ]);
        $inactiveTenantRole = Role::create([
            'slug' => 'legacy-backfill-inactive-tenant-role-'.bin2hex(random_bytes(3)),
            'name_en' => 'Inactive tenant role', 'scope' => 'tenant', 'tenant_id' => $inactiveTenant->id,
            'is_active' => true,
        ]);

        $assignedAt = now()->subDay();
        DB::table('user_has_roles')->insert([
            ['user_id' => $activeUser->id, 'role_id' => $roleA->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id],
            ['user_id' => $suspendedUser->id, 'role_id' => $roleA->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id],
            ['user_id' => $revokedUser->id, 'role_id' => $roleA->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id],
            ['user_id' => $activeUser->id, 'role_id' => $roleB->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id],
            ['user_id' => $activeUser->id, 'role_id' => $inactiveRole->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id],
            ['user_id' => $inactiveTenantUser->id, 'role_id' => $inactiveTenantRole->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id],
            ['user_id' => $inactiveUser->id, 'role_id' => $roleA->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id],
            ['user_id' => $expiredLedgerUser->id, 'role_id' => $roleA->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id],
        ]);

        $tenantPermissionA = Permission::factory()->create([
            'slug' => 'legacy.backfill.tenant-a.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $tenantA->id, 'is_active' => true,
        ]);
        $tenantPermissionB = Permission::factory()->create([
            'slug' => 'legacy.backfill.tenant-b.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $tenantB->id, 'is_active' => true,
        ]);
        $inactiveTenantPermission = Permission::factory()->create([
            'slug' => 'legacy.backfill.inactive-tenant.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $inactiveTenant->id, 'is_active' => true,
        ]);
        $inactivePermission = Permission::factory()->create([
            'slug' => 'legacy.backfill.inactive-permission.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $tenantA->id, 'is_active' => false,
        ]);
        $sharedPermission = Permission::factory()->create([
            'slug' => 'legacy.backfill.shared.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => null, 'is_active' => true,
        ]);

        DB::table('user_has_permissions')->insert([
            ['user_id' => $activeUser->id, 'permission_id' => $tenantPermissionA->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id, 'created_at' => $assignedAt, 'updated_at' => $assignedAt],
            ['user_id' => $expiredDirectLedgerUser->id, 'permission_id' => $tenantPermissionA->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id, 'created_at' => $assignedAt, 'updated_at' => $assignedAt],
            ['user_id' => $revokedDirectLedgerUser->id, 'permission_id' => $tenantPermissionA->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id, 'created_at' => $assignedAt, 'updated_at' => $assignedAt],
            ['user_id' => $activeUser->id, 'permission_id' => $sharedPermission->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id, 'created_at' => $assignedAt, 'updated_at' => $assignedAt],
            ['user_id' => $multiTenantUser->id, 'permission_id' => $sharedPermission->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id, 'created_at' => $assignedAt, 'updated_at' => $assignedAt],
            ['user_id' => $otherTenantUser->id, 'permission_id' => $tenantPermissionA->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id, 'created_at' => $assignedAt, 'updated_at' => $assignedAt],
            ['user_id' => $otherTenantUser->id, 'permission_id' => $tenantPermissionB->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id, 'created_at' => $assignedAt, 'updated_at' => $assignedAt],
            ['user_id' => $inactiveTenantUser->id, 'permission_id' => $inactiveTenantPermission->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id, 'created_at' => $assignedAt, 'updated_at' => $assignedAt],
            ['user_id' => $inactiveUser->id, 'permission_id' => $tenantPermissionA->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id, 'created_at' => $assignedAt, 'updated_at' => $assignedAt],
            ['user_id' => $suspendedUser->id, 'permission_id' => $tenantPermissionA->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id, 'created_at' => $assignedAt, 'updated_at' => $assignedAt],
            ['user_id' => $revokedUser->id, 'permission_id' => $tenantPermissionA->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id, 'created_at' => $assignedAt, 'updated_at' => $assignedAt],
            ['user_id' => $activeUser->id, 'permission_id' => $inactivePermission->id, 'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id, 'created_at' => $assignedAt, 'updated_at' => $assignedAt],
        ]);

        $expiredAt = now()->subHour();
        DB::table('tenant_user_role_assignments')->insert([
            'tenant_id' => $tenantA->id,
            'user_id' => $expiredLedgerUser->id,
            'role_id' => $roleA->id,
            'status' => 'expired',
            'assigned_at' => $assignedAt,
            'assigned_by' => $assigner->id,
            'reason' => 'Existing expired ledger record must remain expired.',
            'valid_from' => $assignedAt,
            'valid_until' => $expiredAt,
            'revoked_at' => null,
            'revoked_by' => null,
            'revocation_reason' => null,
            'expired_at' => $expiredAt,
            'created_at' => $assignedAt,
            'updated_at' => $assignedAt,
        ]);

        $directExpiry = now()->subHour();
        DB::table('scoped_permission_assignments')->insert([
            [
                'tenant_id' => $tenantA->id, 'subject_type' => 'user', 'subject_id' => $expiredDirectLedgerUser->id,
                'permission_id' => $tenantPermissionA->id, 'scope_type' => 'tenant', 'status' => 'expired',
                'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id,
                'reason' => 'Existing expired direct grant must remain expired.', 'valid_from' => $assignedAt,
                'valid_until' => $directExpiry, 'revoked_at' => null, 'revoked_by' => null,
                'revocation_reason' => null, 'expired_at' => $directExpiry,
                'created_at' => $assignedAt, 'updated_at' => $assignedAt,
            ],
            [
                'tenant_id' => $tenantA->id, 'subject_type' => 'user', 'subject_id' => $revokedDirectLedgerUser->id,
                'permission_id' => $tenantPermissionA->id, 'scope_type' => 'tenant', 'status' => 'revoked',
                'assigned_at' => $assignedAt, 'assigned_by' => $assigner->id,
                'reason' => 'Existing revoked direct grant must remain revoked.', 'valid_from' => $assignedAt,
                'valid_until' => null, 'revoked_at' => $directExpiry, 'revoked_by' => $assigner->id,
                'revocation_reason' => 'Revoked before the backfill.', 'expired_at' => null,
                'created_at' => $assignedAt, 'updated_at' => $assignedAt,
            ],
        ]);

        $migration = require database_path('migrations/2026_12_25_000001_backfill_legacy_tenant_access_assignments.php');
        $migration->up();

        $roleGrant = DB::table('tenant_user_role_assignments')
            ->where('tenant_id', $tenantA->id)->where('user_id', $activeUser->id)->where('role_id', $roleA->id)
            ->first();
        $this->assertNotNull($roleGrant);
        $this->assertSame('active', $roleGrant->status);
        $this->assertSame($assignedAt->toDateTimeString(), (string) $roleGrant->valid_from);
        $this->assertSame($assigner->id, $roleGrant->assigned_by);

        foreach ([
            [$suspendedUser, $roleA, $tenantA],
            [$revokedUser, $roleA, $tenantA],
            [$activeUser, $roleB, $tenantB],
            [$activeUser, $inactiveRole, $tenantA],
            [$inactiveTenantUser, $inactiveTenantRole, $inactiveTenant],
            [$inactiveUser, $roleA, $tenantA],
        ] as [$user, $role, $tenant]) {
            $this->assertDatabaseMissing('tenant_user_role_assignments', [
                'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role_id' => $role->id,
            ]);
        }

        $this->assertDatabaseHas('tenant_user_role_assignments', [
            'tenant_id' => $tenantA->id, 'user_id' => $expiredLedgerUser->id,
            'role_id' => $roleA->id, 'status' => 'expired',
        ]);
        $this->assertSame(1, DB::table('tenant_user_role_assignments')
            ->where('tenant_id', $tenantA->id)->where('user_id', $expiredLedgerUser->id)
            ->where('role_id', $roleA->id)->count());

        $directGrant = DB::table('scoped_permission_assignments')
            ->where('tenant_id', $tenantA->id)->where('subject_type', 'user')
            ->where('subject_id', $activeUser->id)->where('permission_id', $tenantPermissionA->id)->first();
        $this->assertNotNull($directGrant);
        $this->assertSame('active', $directGrant->status);
        $this->assertSame($assigner->id, $directGrant->assigned_by);
        $this->assertSame($assignedAt->toDateTimeString(), (string) $directGrant->valid_from);

        foreach ([[$expiredDirectLedgerUser, 'expired'], [$revokedDirectLedgerUser, 'revoked']] as [$subject, $status]) {
            $this->assertDatabaseHas('scoped_permission_assignments', [
                'tenant_id' => $tenantA->id, 'subject_type' => 'user', 'subject_id' => $subject->id,
                'permission_id' => $tenantPermissionA->id, 'status' => $status,
            ]);
            $this->assertSame(1, DB::table('scoped_permission_assignments')
                ->where('tenant_id', $tenantA->id)->where('subject_type', 'user')
                ->where('subject_id', $subject->id)->where('permission_id', $tenantPermissionA->id)->count());
        }

        $this->assertDatabaseHas('scoped_permission_assignments', [
            'tenant_id' => $tenantA->id, 'subject_type' => 'user',
            'subject_id' => $activeUser->id, 'permission_id' => $sharedPermission->id,
        ]);
        $this->assertDatabaseHas('scoped_permission_assignments', [
            'tenant_id' => $tenantB->id, 'subject_type' => 'user',
            'subject_id' => $otherTenantUser->id, 'permission_id' => $tenantPermissionB->id,
        ]);

        foreach ([
            [$multiTenantUser, $sharedPermission, $tenantA],
            [$multiTenantUser, $sharedPermission, $tenantB],
            [$otherTenantUser, $tenantPermissionA, $tenantA],
            [$inactiveTenantUser, $inactiveTenantPermission, $inactiveTenant],
            [$inactiveUser, $tenantPermissionA, $tenantA],
            [$suspendedUser, $tenantPermissionA, $tenantA],
            [$revokedUser, $tenantPermissionA, $tenantA],
            [$activeUser, $inactivePermission, $tenantA],
        ] as [$user, $permission, $tenant]) {
            $this->assertDatabaseMissing('scoped_permission_assignments', [
                'tenant_id' => $tenant->id, 'subject_type' => 'user',
                'subject_id' => $user->id, 'permission_id' => $permission->id,
            ]);
        }

        DB::table('tenant_user_role_assignments')->where('id', $roleGrant->id)->update([
            'status' => 'revoked', 'revoked_at' => now(), 'revocation_reason' => 'Revoked for idempotency test',
        ]);
        $migration->up();

        $this->assertDatabaseHas('tenant_user_role_assignments', [
            'id' => $roleGrant->id, 'status' => 'revoked',
        ]);
        $this->assertDatabaseHas('tenant_user_role_assignments', [
            'tenant_id' => $tenantA->id, 'user_id' => $expiredLedgerUser->id,
            'role_id' => $roleA->id, 'status' => 'expired',
        ]);
        $this->assertSame(1, DB::table('tenant_user_role_assignments')
            ->where('tenant_id', $tenantA->id)->where('user_id', $activeUser->id)->where('role_id', $roleA->id)->count());
        foreach ([[$expiredDirectLedgerUser, 'expired'], [$revokedDirectLedgerUser, 'revoked']] as [$subject, $status]) {
            $this->assertDatabaseHas('scoped_permission_assignments', [
                'tenant_id' => $tenantA->id, 'subject_type' => 'user', 'subject_id' => $subject->id,
                'permission_id' => $tenantPermissionA->id, 'status' => $status,
            ]);
            $this->assertSame(1, DB::table('scoped_permission_assignments')
                ->where('tenant_id', $tenantA->id)->where('subject_type', 'user')
                ->where('subject_id', $subject->id)->where('permission_id', $tenantPermissionA->id)->count());
        }
    }
}
