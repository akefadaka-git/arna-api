<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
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
