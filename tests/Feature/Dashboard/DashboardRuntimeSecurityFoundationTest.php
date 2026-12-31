<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardFamilyManifestValidator;
use MaaleArna\Arna\Core\Dashboard\Security\DashboardFamilyWidgetAuthorizer;
use MaaleArna\Arna\Core\Dashboard\Security\DashboardRuntimeContext;
use MaaleArna\Arna\Core\Dashboard\Security\DashboardRuntimeContextResolver;
use MaaleArna\Arna\Core\Dashboard\Security\DashboardRuntimePermissionGate;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Exceptions\TenantException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class DashboardRuntimeSecurityFoundationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function context_ignores_client_tenant_selectors_and_uses_the_server_default_with_active_membership(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create([
            'is_active' => true,
            'default_tenant_id' => $tenantA->id,
        ]);
        $user->tenants()->attach($tenantA->id, ['status' => 'active']);
        $user->tenants()->attach($tenantB->id, ['status' => 'active']);

        $request = Request::create('/api/dashboard/v1/families', 'GET', ['tenant_id' => $tenantB->id]);
        $request->headers->set('X-Tenant-ID', (string) $tenantB->id);
        $request->setUserResolver(static fn () => $user);

        app(TenantContextService::class)->setTenantById((int) $tenantA->id);
        $context = app(DashboardRuntimeContextResolver::class)->resolve($request);

        self::assertSame((int) $user->id, $context->principalId);
        self::assertSame((int) $tenantA->id, $context->tenantId);
        self::assertNull($context->legalEntityId);
        self::assertNull($context->currencyCode);
    }


    #[Test]
    public function context_fails_closed_when_trusted_tenant_context_is_missing(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create([
            'is_active' => true,
            'default_tenant_id' => $tenant->id,
        ]);
        $user->tenants()->attach($tenant->id, ['status' => 'active']);

        $request = Request::create('/api/dashboard/v1/families', 'GET');
        $request->setUserResolver(static fn () => $user);

        $this->expectException(TenantException::class);
        app(DashboardRuntimeContextResolver::class)->resolve($request);
    }

    #[Test]
    public function context_fails_closed_when_trusted_tenant_context_differs_from_user_default(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create([
            'is_active' => true,
            'default_tenant_id' => $tenantA->id,
        ]);
        $user->tenants()->attach($tenantA->id, ['status' => 'active']);

        app(TenantContextService::class)->setTenantById((int) $tenantB->id);

        $request = Request::create('/api/dashboard/v1/families', 'GET');
        $request->setUserResolver(static fn () => $user);

        $this->expectException(TenantException::class);
        app(DashboardRuntimeContextResolver::class)->resolve($request);
    }

    #[Test]
    public function platform_gate_rejects_global_direct_permission_bound_to_an_application(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $application = PlatformApplication::factory()->create(['is_active' => true]);
        $permission = $this->permission('dashboard.family.view');
        $permission->forceFill(['application_id' => $application->id])->save();
        $user->permissions()->attach($permission->id, ['assigned_at' => now()]);

        $gate = new DashboardRuntimePermissionGate(app(AuthorizationService::class));

        self::assertFalse($gate->allows(
            $user,
            $this->platformContext((int) $user->id),
            'dashboard.family.view',
        ));
    }

    #[Test]
    public function platform_gate_rejects_platform_role_with_application_scoped_permission(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $application = PlatformApplication::factory()->create(['is_active' => true]);
        $permission = $this->permission('dashboard.family.view');
        $permission->forceFill(['application_id' => $application->id])->save();
        $role = Role::query()->create([
            'name_en' => 'Platform role with invalid application binding',
            'slug' => 'platform-invalid-app-binding',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);
        $user->roles()->attach($role->id, ['assigned_at' => now()]);

        $gate = new DashboardRuntimePermissionGate(app(AuthorizationService::class));

        self::assertFalse($gate->allows(
            $user,
            $this->platformContext((int) $user->id),
            'dashboard.family.view',
        ));
    }

    #[Test]
    public function family_permission_is_required_before_widget_permission_is_considered(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $widgetPermission = $this->permission('dashboard.widget.view');
        $user->permissions()->attach($widgetPermission->id, ['assigned_at' => now()]);

        $authorizer = $this->authorizer();
        $context = $this->platformContext((int) $user->id);

        self::assertFalse($authorizer->allowsWidget($user, $context, $this->manifest(), 'overview.kpi'));
    }

    #[Test]
    public function family_and_widget_permissions_are_independent_and_checked_separately(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $familyPermission = $this->permission('dashboard.family.view');
        $widgetPermission = $this->permission('dashboard.widget.view');
        $user->permissions()->attach($familyPermission->id, ['assigned_at' => now()]);

        $authorizer = $this->authorizer();
        $context = $this->platformContext((int) $user->id);

        self::assertTrue($authorizer->allowsFamily($user, $context, $this->manifest()));
        self::assertFalse($authorizer->allowsWidget($user, $context, $this->manifest(), 'overview.kpi'));

        $user->permissions()->attach($widgetPermission->id, ['assigned_at' => now()]);
        self::assertTrue($authorizer->allowsWidget($user, $context, $this->manifest(), 'overview.kpi'));
        self::assertFalse($authorizer->allowsWidget($user, $context, $this->manifest(), 'unknown.widget'));
    }

    #[Test]
    public function malformed_manifest_fails_closed_without_authorizing_family_or_widget(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $authorizer = $this->authorizer();
        $context = $this->platformContext((int) $user->id);
        $manifest = $this->manifest();
        $manifest['schema_version'] = '2.0.0';

        self::assertFalse($authorizer->allowsFamily($user, $context, $manifest));
        self::assertFalse($authorizer->allowsWidget($user, $context, $manifest, 'overview.kpi'));
    }

    private function authorizer(): DashboardFamilyWidgetAuthorizer
    {
        return new DashboardFamilyWidgetAuthorizer(
            new DashboardFamilyManifestValidator(),
            new DashboardRuntimePermissionGate(app(AuthorizationService::class)),
        );
    }

    private function platformContext(int $principalId): DashboardRuntimeContext
    {
        return new DashboardRuntimeContext(
            principalId: $principalId,
            tenantId: null,
            legalEntityId: null,
            currencyCode: null,
            applicationSlug: null,
            resolvedAt: new \DateTimeImmutable(),
        );
    }

    private function permission(string $slug): Permission
    {
        return Permission::query()->create([
            'slug' => $slug,
            'scope' => 'global',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
            'is_system' => false,
        ]);
    }

    private function manifest(): array
    {
        return [
            'schema_version' => '1.1.0',
            'family_id' => 'db02.executive',
            'entry_permission' => 'dashboard.family.view',
            'audiences' => ['executive'],
            'widgets' => [[
                'id' => 'overview.kpi',
                'provider' => 'overview.kpi',
                'permission' => 'dashboard.widget.view',
                'audiences' => ['executive'],
                'scope' => ['tenant' => 'platform', 'legal_entity' => 'not_applicable', 'currency' => 'not_applicable'],
                'freshness' => ['max_age_seconds' => 60],
                'cache' => ['mode' => 'private_no_store'],
                'empty_state' => 'unavailable',
                'lineage' => ['domain' => 'executive', 'source_key' => 'overview', 'calculation_version' => 'v1'],
            ]],
        ];
    }
}
