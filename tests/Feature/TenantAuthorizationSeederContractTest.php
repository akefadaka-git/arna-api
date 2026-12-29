<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Events\RolePermissionsChanged;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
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

        // Role-to-permission catalogue pivots are not user tenant grants.
        // The seeder must not manufacture scoped assignments or membership.
        self::assertDatabaseCount('scoped_permission_assignments', 0);
    }
}
