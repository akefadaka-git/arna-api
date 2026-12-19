<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class AccessControlManagementApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_access_management_routes_are_registered_and_permission_gated(): void
    {
        $expected = [
            'api.admin.access.permissions.index' => 'platform.access.permissions.read',
            'api.admin.access.applications.update' => 'platform.access.applications.manage',
            'api.admin.access.data-scopes.index' => 'platform.access.read',
            'api.admin.access.data-scopes.store' => 'platform.access.assignments.manage',
            'api.admin.access.data-scopes.revoke' => 'platform.access.assignments.manage',
            'api.admin.access.permissions.store' => 'platform.access.permissions.manage',
            'api.admin.access.roles.index' => 'platform.access.roles.read',
            'api.admin.access.roles.store' => 'platform.access.roles.manage',
            'api.admin.access.roles.update' => 'platform.access.roles.manage',
            'api.admin.access.roles.permissions.update' => 'platform.access.roles.manage',
            'api.admin.access.users.access' => 'platform.access.assignments.read',
            'api.admin.access.users.roles.assign' => 'platform.access.assignments.manage',
            'api.admin.access.users.roles.revoke' => 'platform.access.assignments.manage',
            'api.admin.access.users.overrides.store' => 'platform.access.overrides.manage',
            'api.admin.access.overrides.revoke' => 'platform.access.overrides.manage',
            'api.admin.access.audit.index' => 'platform.access.audit.read',
        ];

        foreach ($expected as $name => $permission) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth:sanctum', $middleware);
            $this->assertContains('auth.permission:app.admin.access', $middleware);
            $this->assertContains('auth.permission:' . $permission, $middleware);
        }
    }

    public function test_launcher_is_authenticated_and_tenant_scoped_but_not_gated_by_launcher_permission(): void
    {
        $route = Route::getRoutes()->getByName('api.launcher');
        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        $this->assertContains('auth:sanctum', $middleware);
        $this->assertContains('tenant.membership', $middleware);
        $this->assertNotContains('auth.permission:app.launcher.access', $middleware);
    }

    public function test_role_catalogue_endpoint_requires_management_read_authority(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->grant($user, 'app.admin.access');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/access/roles')
            ->assertForbidden();
    }

    public function test_authorized_administrator_can_read_role_catalogue(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->grant($user, 'app.admin.access');
        $this->grant($user, 'platform.access.roles.read');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/access/roles')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_platform_admin_requires_explicit_application_ids_and_creates_global_app_scoped_assignments(): void
    {
        $administrator = User::factory()->create(['is_active' => true]);
        $this->grant($administrator, 'app.admin.access');
        $this->grant($administrator, 'platform.access.assignments.manage');

        $target = User::factory()->create(['is_active' => true]);
        $platformAdminRole = Role::create([
            'name_am' => 'አጠቃላይ መድረክ አስተዳዳሪ',
            'name_en' => 'Platform Administrator',
            'slug' => 'platform_admin',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);

        $applications = collect(['admin', 'calendar', 'governance', 'finance', 'portal', 'arna'])->map(
            static fn (string $slug): PlatformApplication => PlatformApplication::create([
                'slug' => $slug,
                'name_en' => ucfirst($slug),
                'domain' => $slug . '.example.test',
                'is_active' => true,
                'is_frontend_ready' => false,
            ])
        );
        $applicationIds = $applications->keyBy('slug');

        // The platform-admin role receives app-entry permissions for the
        // three matrix-approved platform applications only.
        $adminEntry = Permission::query()->where('slug', 'app.admin.access')->firstOrFail();
        $platformAdminRole->permissions()->attach($adminEntry->id, ['assigned_at' => now()]);
        foreach (['calendar', 'governance', 'finance', 'portal', 'arna'] as $slug) {
            $permission = Permission::factory()->create([
                'slug' => 'app.' . $slug . '.access',
                'scope' => 'application',
                'tenant_id' => null,
                'application_id' => $applicationIds[$slug]->id,
                'is_active' => true,
                'is_system' => false,
            ]);
            if (in_array($slug, ['calendar', 'governance'], true)) {
                $platformAdminRole->permissions()->attach($permission->id, ['assigned_at' => now()]);
            }
        }

        $url = route('api.admin.access.users.roles.assign', ['userId' => $target->id]);

        $this->actingAs($administrator, 'sanctum')
            ->putJson($url, [
                'role_ids' => [$platformAdminRole->id],
                'reason' => 'Approved platform application assignment',
            ])
            ->assertUnprocessable();

        $this->actingAs($administrator, 'sanctum')
            ->putJson($url, [
                'role_ids' => [$platformAdminRole->id],
                'application_ids' => [$applicationIds['admin']->id],
                'reason' => 'Approved platform application assignment',
            ])
            ->assertCreated()
            ->assertJsonPath('success', true);

        $authorization = app(AuthorizationService::class);
        $this->assertTrue($authorization->hasPermission('app.admin.access', $target));
        foreach (['calendar', 'governance', 'finance', 'portal', 'arna'] as $slug) {
            $this->assertFalse($authorization->hasPermission('app.' . $slug . '.access', $target),
                "An Administration assignment must not confer {$slug} entry");
        }

        // Add the other matrix-approved applications. The role has the
        // permissions, but they become effective only after matching app
        // assignments are created; the assignment event must clear cached
        // negative decisions from the first check above.
        $this->actingAs($administrator, 'sanctum')
            ->putJson($url, [
                'role_ids' => [$platformAdminRole->id],
                'application_ids' => [$applicationIds['calendar']->id, $applicationIds['governance']->id],
                'reason' => 'Approved platform application assignment',
            ])
            ->assertCreated()
            ->assertJsonPath('success', true);

        $this->assertDatabaseCount('user_role_assignments', 3);
        foreach ($applications->whereIn('slug', ['admin', 'calendar', 'governance']) as $application) {
            $this->assertDatabaseHas('user_role_assignments', [
                'user_id' => $target->id,
                'role_id' => $platformAdminRole->id,
                'application_id' => $application->id,
                'tenant_id' => null,
                'scope_type' => 'application',
                'status' => 'active',
            ]);
        }
        foreach (['admin', 'calendar', 'governance'] as $slug) {
            $this->assertTrue($authorization->hasPermission('app.' . $slug . '.access', $target));
        }
        foreach (['finance', 'portal', 'arna'] as $slug) {
            $this->assertFalse($authorization->hasPermission('app.' . $slug . '.access', $target),
                "Platform Administrator must not inherit {$slug} entry from another application assignment");
        }
    }


    public function test_tenant_catalogues_expose_global_and_current_tenant_records_only(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $administrator = User::factory()->create(['is_active' => true]);
        $this->grant($administrator, 'app.admin.access');
        $this->grant($administrator, 'platform.access.permissions.read');
        $this->grant($administrator, 'platform.access.roles.read');
        $this->addTenantMembership($administrator, $tenantA);

        $globalPermission = Permission::factory()->create([
            'slug' => 'catalogue.global.visible',
            'scope' => 'global',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $tenantPermission = Permission::factory()->create([
            'slug' => 'custom.' . $tenantA->id . '.visible',
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'application_id' => null,
            'is_active' => true,
        ]);
        $foreignPermission = Permission::factory()->create([
            'slug' => 'custom.' . $tenantB->id . '.hidden',
            'scope' => 'tenant',
            'tenant_id' => $tenantB->id,
            'application_id' => null,
            'is_active' => true,
        ]);

        $globalRole = Role::create([
            'name_en' => 'Global Platform Role',
            'slug' => 'catalogue-global-role',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $tenantRole = Role::create([
            'name_en' => 'Tenant A Role',
            'slug' => 'tenant-a-custom-role',
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'application_id' => null,
            'is_active' => true,
        ]);
        $foreignRole = Role::create([
            'name_en' => 'Tenant B Role',
            'slug' => 'tenant-b-custom-role',
            'scope' => 'tenant',
            'tenant_id' => $tenantB->id,
            'application_id' => null,
            'is_active' => true,
        ]);

        $headers = ['X-Tenant-ID' => (string) $tenantA->id];
        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/admin/access/permissions', $headers)
            ->assertOk()
            ->assertJsonFragment(['slug' => $globalPermission->slug])
            ->assertJsonFragment(['slug' => $tenantPermission->slug])
            ->assertJsonMissing(['slug' => $foreignPermission->slug]);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/admin/access/roles', $headers)
            ->assertOk()
            ->assertJsonFragment(['slug' => $globalRole->slug])
            ->assertJsonFragment(['slug' => $tenantRole->slug])
            ->assertJsonMissing(['slug' => $foreignRole->slug]);
    }

    public function test_user_access_response_is_confined_to_current_tenant_assignments_and_overrides(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $administrator = User::factory()->create(['is_active' => true]);
        $target = User::factory()->create(['is_active' => true]);

        $this->grant($administrator, 'app.admin.access');
        $this->grant($administrator, 'platform.access.assignments.read');
        $this->addTenantMembership($administrator, $tenantA);
        $this->addTenantMembership($target, $tenantA);
        $this->addTenantMembership($target, $tenantB);

        $globalRole = Role::create([
            'name_en' => 'Global Platform Role',
            'slug' => 'assignment-global-role',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $tenantRole = Role::create([
            'name_en' => 'Tenant A Role',
            'slug' => 'assignment-tenant-a-role',
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'application_id' => null,
            'is_active' => true,
        ]);
        $foreignRole = Role::create([
            'name_en' => 'Tenant B Role',
            'slug' => 'assignment-tenant-b-role',
            'scope' => 'tenant',
            'tenant_id' => $tenantB->id,
            'application_id' => null,
            'is_active' => true,
        ]);

        foreach ([
            [$globalRole, null],
            [$tenantRole, $tenantA->id],
            [$foreignRole, $tenantB->id],
        ] as [$role, $assignmentTenantId]) {
            DB::table('user_has_roles')->insert([
                'user_id' => $target->id,
                'role_id' => $role->id,
                'tenant_id' => $assignmentTenantId,
                'assigned_at' => now(),
                'assigned_by' => $administrator->id,
                'starts_at' => null,
                'expires_at' => null,
                'revoked_at' => null,
                'revoked_by' => null,
                'reason' => 'Cross-tenant read isolation fixture',
                'approval_reference' => null,
            ]);
        }

        $globalPermission = Permission::factory()->create([
            'slug' => 'override.global',
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $tenantPermission = Permission::factory()->create([
            'slug' => 'override.tenant-a',
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'is_active' => true,
        ]);
        $foreignPermission = Permission::factory()->create([
            'slug' => 'override.tenant-b',
            'scope' => 'tenant',
            'tenant_id' => $tenantB->id,
            'is_active' => true,
        ]);

        foreach ([
            [$globalPermission, null],
            [$tenantPermission, $tenantA->id],
            [$foreignPermission, $tenantB->id],
        ] as [$permission, $overrideTenantId]) {
            DB::table('user_permission_overrides')->insert([
                'user_id' => $target->id,
                'permission_id' => $permission->id,
                'tenant_id' => $overrideTenantId,
                'effect' => 'deny',
                'reason' => 'Cross-tenant read isolation fixture',
                'starts_at' => null,
                'expires_at' => null,
                'revoked_at' => null,
                'assigned_by' => $administrator->id,
                'revoked_by' => null,
                'approval_reference' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->actingAs($administrator, 'sanctum')
            ->getJson(route('api.admin.access.users.access', ['userId' => $target->id]), [
                'X-Tenant-ID' => (string) $tenantA->id,
            ])
            ->assertOk()
            ->assertJsonFragment(['slug' => $tenantRole->slug])
            ->assertJsonMissing(['slug' => $globalRole->slug])
            ->assertJsonMissing(['slug' => $foreignRole->slug])
            ->assertJsonFragment(['slug' => $tenantPermission->slug])
            ->assertJsonMissing(['slug' => $globalPermission->slug])
            ->assertJsonMissing(['slug' => $foreignPermission->slug]);
    }

    public function test_tenant_admin_cannot_update_or_regrant_permissions_to_another_tenants_role(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $administrator = User::factory()->create(['is_active' => true]);
        $this->grant($administrator, 'app.admin.access');
        $this->grant($administrator, 'platform.access.roles.manage');
        $this->addTenantMembership($administrator, $tenantA);

        $foreignRole = Role::create([
            'name_en' => 'Tenant B Protected Role',
            'slug' => 'tenant-b-protected-role',
            'scope' => 'tenant',
            'tenant_id' => $tenantB->id,
            'application_id' => null,
            'is_active' => true,
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'tenant-a.role.permission',
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'application_id' => null,
            'is_active' => true,
        ]);

        $headers = ['X-Tenant-ID' => (string) $tenantA->id];
        $this->actingAs($administrator, 'sanctum')
            ->putJson(route('api.admin.access.roles.update', ['roleId' => $foreignRole->id]), [
                'name_en' => 'Tampered by Tenant A',
                'reason' => 'Negative cross-tenant role update test',
            ], $headers)
            ->assertNotFound();

        $this->actingAs($administrator, 'sanctum')
            ->putJson(route('api.admin.access.roles.permissions.update', ['roleId' => $foreignRole->id]), [
                'permission_ids' => [$permission->id],
                'reason' => 'Negative cross-tenant permission grant test',
            ], $headers)
            ->assertNotFound();

        $this->assertDatabaseHas('roles', [
            'id' => $foreignRole->id,
            'name_en' => 'Tenant B Protected Role',
            'tenant_id' => $tenantB->id,
        ]);
        $this->assertDatabaseMissing('permission_role', [
            'role_id' => $foreignRole->id,
            'permission_id' => $permission->id,
        ]);
    }

    public function test_tenant_admin_can_create_only_tenant_scoped_roles(): void
    {
        $tenantA = Tenant::factory()->create();
        $administrator = User::factory()->create(['is_active' => true]);
        $this->grant($administrator, 'app.admin.access');
        $this->grant($administrator, 'platform.access.roles.manage');
        $this->addTenantMembership($administrator, $tenantA);
        $headers = ['X-Tenant-ID' => (string) $tenantA->id];

        $this->actingAs($administrator, 'sanctum')
            ->postJson(route('api.admin.access.roles.store'), [
                'slug' => 'tenant-a-default-scope-role',
                'name_en' => 'Tenant A Default Scope Role',
                'reason' => 'Tenant role creation regression test',
            ], $headers)
            ->assertCreated()
            ->assertJsonPath('data.scope', 'tenant')
            ->assertJsonPath('data.tenant_id', $tenantA->id);

        foreach (['platform', 'application'] as $scope) {
            $this->actingAs($administrator, 'sanctum')
                ->postJson(route('api.admin.access.roles.store'), [
                    'slug' => 'tenant-a-forbidden-' . $scope . '-role',
                    'name_en' => 'Forbidden ' . $scope . ' Role',
                    'scope' => $scope,
                    'application_id' => $scope === 'application' ? 1 : null,
                    'reason' => 'Tenant administrators cannot create global roles',
                ], $headers)
                ->assertForbidden();
        }

        $this->assertDatabaseMissing('roles', ['slug' => 'tenant-a-forbidden-platform-role']);
        $this->assertDatabaseMissing('roles', ['slug' => 'tenant-a-forbidden-application-role']);
    }

    public function test_tenant_admin_cannot_assign_global_super_admin_or_platform_admin_roles(): void
    {
        $tenantA = Tenant::factory()->create();
        $administrator = User::factory()->create(['is_active' => true]);
        $target = User::factory()->create(['is_active' => true]);
        $this->grant($administrator, 'app.admin.access');
        $this->grant($administrator, 'platform.access.assignments.manage');
        $this->addTenantMembership($administrator, $tenantA);
        $this->addTenantMembership($target, $tenantA);

        $superAdmin = Role::create([
            'name_en' => 'Super Administrator',
            'slug' => 'super_admin',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $platformAdmin = Role::create([
            'name_en' => 'Platform Administrator',
            'slug' => 'platform_admin',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $application = PlatformApplication::create([
            'slug' => 'tenant-boundary-test-app',
            'name_en' => 'Tenant Boundary Test App',
            'domain' => 'tenant-boundary.example.test',
            'is_active' => true,
            'is_frontend_ready' => false,
        ]);
        $headers = ['X-Tenant-ID' => (string) $tenantA->id];
        $url = route('api.admin.access.users.roles.assign', ['userId' => $target->id]);

        $this->actingAs($administrator, 'sanctum')
            ->putJson($url, [
                'role_ids' => [$superAdmin->id],
                'reason' => 'Tenant administrator must not assign global super admin',
            ], $headers)
            ->assertUnprocessable();

        $this->actingAs($administrator, 'sanctum')
            ->putJson($url, [
                'role_ids' => [$platformAdmin->id],
                'application_ids' => [$application->id],
                'reason' => 'Tenant administrator must not assign global platform admin',
            ], $headers)
            ->assertUnprocessable();

        $this->assertDatabaseMissing('user_role_assignments', [
            'user_id' => $target->id,
            'role_id' => $superAdmin->id,
        ]);
        $this->assertDatabaseMissing('user_role_assignments', [
            'user_id' => $target->id,
            'role_id' => $platformAdmin->id,
        ]);
    }

    public function test_tenant_admin_cannot_create_allow_or_deny_overrides_for_foreign_tenant_permissions(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $administrator = User::factory()->create(['is_active' => true]);
        $target = User::factory()->create(['is_active' => true]);
        $this->grant($administrator, 'app.admin.access');
        $this->grant($administrator, 'platform.access.overrides.manage');
        $this->addTenantMembership($administrator, $tenantA);
        $this->addTenantMembership($target, $tenantA);

        $foreignPermission = Permission::factory()->create([
            'slug' => 'tenant-b.foreign.override.permission',
            'scope' => 'tenant',
            'tenant_id' => $tenantB->id,
            'application_id' => null,
            'is_active' => true,
            'is_system' => false,
        ]);
        $url = route('api.admin.access.users.overrides.store', ['userId' => $target->id]);
        $headers = ['X-Tenant-ID' => (string) $tenantA->id];

        foreach (['allow', 'deny'] as $effect) {
            $this->actingAs($administrator, 'sanctum')
                ->postJson($url, [
                    'permission_id' => $foreignPermission->id,
                    'effect' => $effect,
                    'reason' => 'Foreign permission override must be rejected',
                ], $headers)
                ->assertNotFound();
        }

        $this->assertDatabaseMissing('user_permission_overrides', [
            'user_id' => $target->id,
            'permission_id' => $foreignPermission->id,
            'tenant_id' => $tenantA->id,
        ]);
    }

    private function addTenantMembership(User $user, Tenant $tenant): void
    {
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'joined_at' => now(),
            'status' => 'active',
            'settings' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function grant(User $user, string $slug): void
    {
        $permission = Permission::factory()->create([
            'slug' => $slug,
            'scope' => 'global',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
            'is_system' => false,
        ]);

        $user->permissions()->attach($permission->id, [
            'assigned_at' => now(),
            'assigned_by' => $user->id,
        ]);
    }
}
