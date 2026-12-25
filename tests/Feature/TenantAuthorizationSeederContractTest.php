<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Database\\Seeders\\ApplicationSeeder;
use Database\\Seeders\\Data\\PermissionCatalogue;
use Database\\Seeders\\Data\\RoleCatalogue;
use Database\\Seeders\\PermissionSeeder;
use Database\\Seeders\\RolePermissionSeeder;
use Database\\Seeders\\RoleSeeder;
use Database\\Seeders\\TenantSeeder;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\DB;
use InvalidArgumentException;
use MaaleArna\\Arna\\Core\\Authorization\\ExecutiveOverviewAccessPolicy;
use MaaleArna\\Arna\\Core\\Authorization\\Models\\PlatformApplication;
use Tests\\TestCase;

final class TenantAuthorizationSeederContractTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('A1 seeder acceptance requires disposable MySQL.');
        }
    }

    public function test_authorization_catalogues_seed_in_dependency_order_and_are_repeatable(): void
    {
        $tenant = app(TenantSeeder::class)->seed();
        $applications = app(ApplicationSeeder::class)->seed();
        $permissions = app(PermissionSeeder::class)->seed($applications);
        $roles = app(RoleSeeder::class)->seed($tenant, $applications);
        app(RolePermissionSeeder::class)->seed($roles, $permissions);

        $firstCounts = [
            'tenants' => DB::table('tenants')->count(),
            'applications' => DB::table('platform_applications')->count(),
            'permissions' => DB::table('permissions')->count(),
            'roles' => DB::table('roles')->count(),
            'role_grants' => DB::table('role_has_permissions')->count(),
        ];

        $this->assertSame(1, $firstCounts['tenants']);
        $this->assertCount(count($applications), $applications);
        $this->assertCount(count(PermissionCatalogue::ROWS), $permissions);
        $this->assertCount(count(RoleCatalogue::ROWS), $roles);
        $this->assertSame(count($applications), $firstCounts['applications']);
        $this->assertSame(count($permissions), $firstCounts['permissions']);
        $this->assertSame(count($roles), $firstCounts['roles']);
        $this->assertGreaterThan(0, $firstCounts['role_grants']);

        // Re-run the complete authorization reference-data sequence.
        $tenantAgain = app(TenantSeeder::class)->seed();
        $applicationsAgain = app(ApplicationSeeder::class)->seed();
        $permissionsAgain = app(PermissionSeeder::class)->seed($applicationsAgain);
        $rolesAgain = app(RoleSeeder::class)->seed($tenantAgain, $applicationsAgain);
        app(RolePermissionSeeder::class)->seed($rolesAgain, $permissionsAgain);

        $secondCounts = [
            'tenants' => DB::table('tenants')->count(),
            'applications' => DB::table('platform_applications')->count(),
            'permissions' => DB::table('permissions')->count(),
            'roles' => DB::table('roles')->count(),
            'role_grants' => DB::table('role_has_permissions')->count(),
        ];

        $this->assertSame($firstCounts, $secondCounts);
        $this->assertSame($tenant->id, $tenantAgain->id);
        $this->assertSame(
            array_keys($applications),
            array_keys($applicationsAgain),
            'Application natural keys must remain stable across seeder reruns.',
        );
        $this->assertSame(
            array_keys($permissions),
            array_keys($permissionsAgain),
            'Permission natural keys must remain stable across seeder reruns.',
        );
        $this->assertSame(
            array_keys($roles),
            array_keys($rolesAgain),
            'Role natural keys must remain stable across seeder reruns.',
        );

        // The reference-data seeders must not provision users or identities.
        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame(0, DB::table('tenant_memberships')->count());
        $this->assertSame(0, DB::table('user_has_roles')->count());
        $this->assertSame(0, DB::table('user_has_permissions')->count());
    }

    public function test_missing_application_reference_fails_before_any_permission_is_written(): void
    {
        try {
            app(PermissionSeeder::class)->seed([]);
            $this->fail('Expected unresolved application references to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('cannot resolve a persisted application', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('permissions')->count());
    }

    public function test_unpersisted_application_reference_fails_before_any_permission_is_written(): void
    {
        try {
            app(PermissionSeeder::class)->seed([
                'portal' => new PlatformApplication(),
            ]);
            $this->fail('Expected an unpersisted application model to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('cannot resolve a persisted application', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('permissions')->count());
    }

    public function test_executive_overview_permission_is_not_inherited_by_unapproved_roles(): void
    {
        $tenant = app(TenantSeeder::class)->seed();
        $applications = app(ApplicationSeeder::class)->seed();
        $permissions = app(PermissionSeeder::class)->seed($applications);
        $roles = app(RoleSeeder::class)->seed($tenant, $applications);
        app(RolePermissionSeeder::class)->seed($roles, $permissions);

        $this->assertArrayHasKey('dashboard.executive.view', $permissions);
        $executivePermissionId = (int) $permissions['dashboard.executive.view']->id;

        foreach ($roles as $slug => $role) {
            $hasExecutiveAccess = DB::table('role_has_permissions')
                ->where('role_id', $role->id)
                ->where('permission_id', $executivePermissionId)
                ->exists();

            $this->assertSame(
                in_array($slug, ExecutiveOverviewAccessPolicy::ROLE_SLUGS, true),
                $hasExecutiveAccess,
                "Executive overview grant boundary mismatch for role [{$slug}].",
            );
        }
    }
}
