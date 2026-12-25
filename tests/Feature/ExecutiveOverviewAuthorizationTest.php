<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\Data\PermissionCatalogue;
use Database\Seeders\Data\RoleCatalogue;
use MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinanceRolePermissionGrants;
use Database\Seeders\Data\RolePermissionGrants;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\ExecutiveOverviewAccessPolicy;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ExecutiveOverviewAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function createRole(array $attributes): Role
    {
        $slug = $attributes['slug'] ?? 'test-role';
        return Role::create(array_merge([
            'name_am' => $slug,
            'name_en' => $slug,
            'slug' => $slug,
            'scope' => 'tenant',
            'is_active' => true,
        ], $attributes));
    }

    private function assignTenantRole(Tenant $tenant, User $user, Role $role): void
    {
        DB::table('tenant_memberships')->updateOrInsert(
            ['tenant_id' => $tenant->id, 'user_id' => $user->id],
            ['status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        );
        DB::table('tenant_user_role_assignments')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'role_id' => $role->id,
            'status' => 'active',
            'assigned_at' => now(),
            'reason' => 'Executive overview tenant role fixture',
            'valid_from' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(TenantContextService::class)->setTenantById((int) $tenant->id);
    }

    private function makePlatformApplication(string $slug): PlatformApplication
    {
        return PlatformApplication::create([
            'name_am' => $slug,
            'name_en' => $slug,
            'slug' => $slug,
            'domain' => $slug . '.example.test',
            'is_active' => true,
        ]);
    }

    #[Test]
    public function executive_permission_is_tenant_scoped_and_declared_for_exactly_the_frozen_roles(): void
    {
        $permission = collect(PermissionCatalogue::ROWS)
            ->firstWhere('slug', 'dashboard.executive.view');

        $this->assertNotNull($permission);
        $this->assertSame('tenant', $permission['scope']);
        $this->assertSame('dashboard', $permission['category']);
        $this->assertFalse($permission['is_system']);

        $allowed = ExecutiveOverviewAccessPolicy::ROLE_SLUGS;
        $this->assertSame(['ceo', 'president', 'finance_manager'], $allowed);

        $roles = RoleCatalogue::ROWS;
        $this->assertSame('tenant', $roles['ceo']['scope']);
        $this->assertTrue($roles['ceo']['tenant_bound']);
        $this->assertSame('tenant', $roles['president']['scope']);
        $this->assertTrue($roles['president']['tenant_bound']);
        $this->assertSame('application', $roles['finance_manager']['scope']);
        $this->assertSame('finance', $roles['finance_manager']['application_slug']);
        $this->assertTrue($roles['finance_manager']['tenant_bound']);

        $financeGrants = RolePermissionGrants::MAP;
        $this->assertContains('finance.report.view', $financeGrants['finance_manager']);
        $this->assertContains('finance.entity.view', $financeGrants['finance_manager']);
        $this->assertNotContains('finance.report.view', $financeGrants['ceo']);
        $this->assertNotContains('finance.report.view', $financeGrants['president']);

        foreach ($allowed as $slug) {
            $this->assertArrayHasKey($slug, RoleCatalogue::ROWS);
            $this->assertTrue(RoleCatalogue::ROWS[$slug]['tenant_bound']);
        }
        $this->assertSame('tenant', RoleCatalogue::ROWS['ceo']['scope']);
        $this->assertSame('tenant', RoleCatalogue::ROWS['president']['scope']);
        $this->assertSame('application', RoleCatalogue::ROWS['finance_manager']['scope']);
        $this->assertSame('finance', RoleCatalogue::ROWS['finance_manager']['application_slug']);

        $financeGrants = FinanceRolePermissionGrants::MAP;
        $this->assertContains('finance.report.view', $financeGrants['finance_manager']);
        $this->assertContains('finance.entity.view', $financeGrants['finance_manager']);
        $this->assertNotContains('finance.report.view', $financeGrants['ceo']);
        $this->assertNotContains('finance.report.view', $financeGrants['president']);
        $this->assertNotContains('finance.entity.view', $financeGrants['ceo']);
        $this->assertNotContains('finance.entity.view', $financeGrants['president']);

        foreach (RolePermissionGrants::MAP as $roleSlug => $grants) {
            $this->assertSame(
                in_array($roleSlug, $allowed, true),
                in_array('dashboard.executive.view', $grants, true),
                "Unexpected executive permission grant for role [{$roleSlug}]."
            );
        }
    }

    #[Test]
    public function wildcard_role_grants_cannot_inherit_the_executive_permission(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $roles = [];

        $financeApp = $this->makePlatformApplication('finance');
        $hrApp = $this->makePlatformApplication('hr');

        foreach (array_keys(RolePermissionGrants::MAP) as $slug) {
            $isPlatformRole = in_array($slug, ['super_admin', 'platform_admin'], true);
            $isApplicationRole = in_array($slug, ['finance_manager', 'hr_manager'], true);
            $roles[$slug] = $this->createRole([
                'slug' => $slug,
                'scope' => $isPlatformRole ? 'platform' : ($isApplicationRole ? 'application' : 'tenant'),
                'tenant_id' => $isPlatformRole ? null : $tenant->id,
                'application_id' => $slug === 'finance_manager' ? $financeApp->id : ($slug === 'hr_manager' ? $hrApp->id : null),
                'is_active' => true,
            ]);
        }

        $permission = Permission::factory()->create([
            'slug' => 'dashboard.executive.view',
            'scope' => 'tenant',
            'is_active' => true,
            'is_system' => false,
        ]);
        (new RolePermissionSeeder())->seed(
            $roles,
            ['dashboard.executive.view' => $permission],
        );

        foreach ($roles as $slug => $role) {
            $expected = in_array($slug, ExecutiveOverviewAccessPolicy::ROLE_SLUGS, true);
            $this->assertSame(
                $expected,
                $role->fresh()->hasPermission('dashboard.executive.view'),
                "Unexpected persisted executive permission state for role [{$slug}]."
            );
        }

    }


    #[Test]
    public function workforce_permission_is_not_inherited_from_broad_role_wildcards(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $roles = [];
        foreach (array_keys(RolePermissionGrants::MAP) as $slug) {
            $isPlatformRole = in_array($slug, ['super_admin', 'platform_admin'], true);
            $isApplicationRole = in_array($slug, ['finance_manager', 'hr_manager'], true);
            $roles[$slug] = $this->createRole([
                'slug' => $slug,
                'scope' => $isPlatformRole ? 'platform' : ($isApplicationRole ? 'application' : 'tenant'),
                'tenant_id' => $isPlatformRole ? null : $tenant->id,
                'is_active' => true,
            ]);
        }

        $permission = Permission::factory()->create([
            'slug' => 'people.workforce.view',
            'scope' => 'tenant',
            'is_active' => true,
            'is_system' => false,
        ]);
        $permissions = ['people.workforce.view' => $permission];
        (new RolePermissionSeeder())->seed($roles, $permissions);

        foreach ($roles as $slug => $role) {
            $this->assertFalse(
                $role->fresh()->hasPermission('people.workforce.view'),
                "Workforce permission must not be inherited by role [{$slug}]."
            );
        }
    }

    #[Test]
    public function executive_audience_is_bound_to_the_current_tenant_role_assignment(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);

        $ceo = $this->createRole([
            'slug' => 'ceo',
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'is_active' => true,
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'dashboard.executive.view',
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'is_active' => true,
            'is_system' => false,
        ]);
        $ceo->permissions()->attach($permission->id);
        $this->assignTenantRole($tenantA, $user, $ceo);

        $policy = new ExecutiveOverviewAccessPolicy();

        $this->assertTrue($policy->allows($user, (int) $tenantA->id));
        $this->assertFalse($policy->allows($user, (int) $tenantB->id));
    }

    #[Test]
    public function finance_manager_must_be_bound_to_the_finance_application_and_current_tenant(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $finance = $this->makePlatformApplication('finance');
        $wrongApplication = $this->makePlatformApplication('hr');
        $user = User::factory()->create(['is_active' => true]);

        $validRole = $this->createRole([
            'slug' => 'finance_manager',
            'scope' => 'application',
            'tenant_id' => $tenant->id,
            'application_id' => $finance->id,
            'is_active' => true,
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'dashboard.executive.view',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
            'is_system' => false,
        ]);
        $validRole->permissions()->attach($permission->id);
        $user->tenants()->attach($tenant->id);
        app(TenantContextService::class)->setTenantById((int) $tenant->id);
        $user->roles()->attach($validRole->id);

        $policy = new ExecutiveOverviewAccessPolicy();
        $this->assertTrue($policy->allows($user, (int) $tenant->id));

        $validRole->update(['application_id' => $wrongApplication->id]);

        $this->assertFalse($policy->allows($user, (int) $tenant->id));
    }

    #[Test]
    public function direct_user_grant_cannot_substitute_for_the_approved_role_permission_pivot(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $ceo = $this->createRole([
            'slug' => 'ceo',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $user->tenants()->attach($tenant->id);
        app(TenantContextService::class)->setTenantById((int) $tenant->id);
        $user->roles()->attach($ceo->id);

        $directGrant = Permission::factory()->create([
            'slug' => 'dashboard.executive.view',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
            'is_system' => false,
        ]);
        $user->permissions()->attach($directGrant->id);

        $this->assertFalse((new ExecutiveOverviewAccessPolicy())->allows($user, (int) $tenant->id));
    }

    #[Test]
    public function direct_permission_or_platform_role_does_not_bypass_the_frozen_audience(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $user->tenants()->attach($tenant->id);
        app(TenantContextService::class)->setTenantById((int) $tenant->id);
        $platformAdmin = $this->createRole([
            'slug' => 'platform_admin',
            'scope' => 'platform',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $user->roles()->attach($platformAdmin->id);

        $directGrant = Permission::factory()->create([
            'slug' => 'dashboard.executive.view',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
            'is_system' => false,
        ]);
        $user->permissions()->attach($directGrant->id);

        $this->assertFalse((new ExecutiveOverviewAccessPolicy())->allows($user, (int) $tenant->id));
    }
    #[Test]
    public function inactive_approved_role_fails_closed(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $role = $this->createRole(['slug' => 'ceo', 'scope' => 'tenant', 'tenant_id' => $tenant->id, 'is_active' => false]);
        $permission = Permission::factory()->create(['slug' => 'dashboard.executive.view', 'scope' => 'tenant', 'tenant_id' => $tenant->id, 'is_active' => true, 'is_system' => false]);
        $role->permissions()->attach($permission->id);
        $this->assignTenantRole($tenant, $user, $role);
        $this->assertFalse((new ExecutiveOverviewAccessPolicy())->allows($user, (int) $tenant->id));
    }

    #[Test]
    public function inactive_executive_permission_fails_closed(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $role = $this->createRole(['slug' => 'ceo', 'scope' => 'tenant', 'tenant_id' => $tenant->id, 'is_active' => true]);
        $permission = Permission::factory()->create(['slug' => 'dashboard.executive.view', 'scope' => 'tenant', 'tenant_id' => $tenant->id, 'is_active' => false, 'is_system' => false]);
        $role->permissions()->attach($permission->id);
        $this->assignTenantRole($tenant, $user, $role);
        $this->assertFalse((new ExecutiveOverviewAccessPolicy())->allows($user, (int) $tenant->id));
    }

    #[Test]
    public function executive_permission_bound_to_another_tenant_fails_closed(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $role = $this->createRole(['slug' => 'ceo', 'scope' => 'tenant', 'tenant_id' => $tenantA->id, 'is_active' => true]);
        $permission = Permission::factory()->create(['slug' => 'dashboard.executive.view', 'scope' => 'tenant', 'tenant_id' => $tenantB->id, 'is_active' => true, 'is_system' => false]);
        $role->permissions()->attach($permission->id);
        $this->assignTenantRole($tenantA, $user, $role);
        $this->assertFalse((new ExecutiveOverviewAccessPolicy())->allows($user, (int) $tenantA->id));
    }

}
