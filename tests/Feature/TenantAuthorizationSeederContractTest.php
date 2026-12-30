<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Events\RolePermissionsChanged;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\UserRoleAssignment;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Tests\TestCase;

final class TenantAuthorizationSeederContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_permission_seed_is_repeatable_and_revokes_only_policy_v2_denials(): void
    {
        $tenant = Tenant::factory()->create();
        $role = Role::query()->create([
            'name_en' => 'Manager',
            'slug' => 'manager',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);

        $finance = PlatformApplication::query()->create([
            'slug' => 'finance',
            'name_en' => 'Finance',
            'domain' => 'finance.maalearna.test',
            'is_active' => true,
            'is_frontend_ready' => true,
            'display_order' => 1,
        ]);

        $financeAccess = Permission::query()->create([
            'name_en' => 'Access Finance',
            'slug' => 'app.finance.access',
            'category' => 'app_access',
            'scope' => 'application',
            'application_id' => $finance->id,
            'is_active' => true,
            'is_system' => false,
        ]);
        $legacyFileView = Permission::query()->create([
            'name_en' => 'View Files',
            'slug' => 'file.view',
            'category' => 'files',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
            'is_system' => false,
        ]);
        $unrelated = Permission::query()->create([
            'name_en' => 'Keep Custom Permission',
            'slug' => 'custom.keep',
            'category' => 'custom',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
            'is_system' => false,
        ]);

        $role->permissions()->attach([$legacyFileView->id, $unrelated->id], [
            'assigned_at' => now(),
        ]);

        Event::fake([RolePermissionsChanged::class]);
        $seeder = app(RolePermissionSeeder::class);
        $roles = ['manager' => $role];
        $permissions = [
            'app.finance.access' => $financeAccess,
            'file.view' => $legacyFileView,
            'custom.keep' => $unrelated,
        ];

        $seeder->seed($roles, $permissions);
        $seeder->seed($roles, $permissions);

        self::assertSame(
            1,
            $role->permissions()->where('slug', 'app.finance.access')->count(),
        );
        self::assertDatabaseMissing('role_has_permissions', [
            'role_id' => $role->id,
            'permission_id' => $legacyFileView->id,
        ]);
        self::assertDatabaseHas('role_has_permissions', [
            'role_id' => $role->id,
            'permission_id' => $unrelated->id,
        ]);
        Event::assertDispatched(RolePermissionsChanged::class);

        // The role-permission catalogue pivot is not itself an effective
        // tenant grant. The tenant assignment ledger is the required scope
        // and lifecycle authority for this user's tenant role.
        $user = User::factory()->create();
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user->roles()->attach($role->id, [
            'assigned_at' => now(),
            'assigned_by' => $user->id,
        ]);

        $tenantContext = app(TenantContextService::class);
        self::assertNotNull($tenantContext->setTenantById((int) $tenant->id));
        $authorization = app(AuthorizationService::class);
        self::assertFalse($authorization->hasPermission('custom.keep', $user, (int) $tenant->id));

        UserRoleAssignment::query()->create([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'tenant_id' => $tenant->id,
            'scope_type' => 'tenant',
            'scope_id' => $tenant->id,
            'status' => 'active',
            'starts_at' => now()->subMinute(),
            'assigned_by' => $user->id,
            'reason' => 'A1 scoped role assignment acceptance',
            'approval_reference' => 'A1-ROLE-LEDGER-001',
        ]);

        self::assertTrue($authorization->hasPermission('custom.keep', $user, (int) $tenant->id));
        $tenantContext->clearTenant();

        // Role-to-permission catalogue pivots are not user tenant grants.
        // The seeder must not manufacture scoped assignments or membership.
        self::assertDatabaseCount('scoped_permission_assignments', 0);
    }
}
