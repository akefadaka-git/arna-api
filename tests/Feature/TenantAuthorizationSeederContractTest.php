<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\ApplicationSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class TenantAuthorizationSeederContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_access_catalogue_and_role_grants_are_complete_and_repeatable(): void
    {
        $applications = app(ApplicationSeeder::class)->seed();
        $permissions = app(PermissionSeeder::class)->seed($applications);
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $roles = app(RoleSeeder::class)->seed($tenant, $applications);

        $seeder = app(RolePermissionSeeder::class);
        $seeder->seed($roles, $permissions);

        $required = [
            'platform.access.assignments.read',
            'platform.access.assignments.manage',
            'platform.access.overrides.manage',
            'platform.access.audit.read',
        ];

        foreach ($required as $slug) {
            self::assertArrayHasKey($slug, $permissions, "Missing permission catalogue entry: {$slug}");
            self::assertSame('tenant', $permissions[$slug]->scope, "Permission must be tenant scoped: {$slug}");
            self::assertTrue((bool) $permissions[$slug]->is_system, "Permission must be system managed: {$slug}");
            self::assertTrue(
                $roles['tenant_admin']->permissions()->where('permissions.slug', $slug)->exists(),
                "Tenant administrator grant missing: {$slug}",
            );
            self::assertFalse(
                $roles['shareholder']->permissions()->where('permissions.slug', $slug)->exists(),
                "Shareholder must not receive administrative tenant access: {$slug}",
            );
        }

        $pivotCount = DB::table('role_has_permissions')->count();
        $permissionCount = DB::table('permissions')->count();
        $roleCount = DB::table('roles')->count();

        $applicationsAgain = app(ApplicationSeeder::class)->seed();
        $permissionsAgain = app(PermissionSeeder::class)->seed($applicationsAgain);
        $rolesAgain = app(RoleSeeder::class)->seed($tenant, $applicationsAgain);
        $seeder->seed($rolesAgain, $permissionsAgain);

        self::assertSame($pivotCount, DB::table('role_has_permissions')->count());
        self::assertSame($permissionCount, DB::table('permissions')->count());
        self::assertSame($roleCount, DB::table('roles')->count());
    }
}
