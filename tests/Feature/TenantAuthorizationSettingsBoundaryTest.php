<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Tests\TestCase;

final class TenantAuthorizationSettingsBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_settings_do_not_grant_permissions_and_tenant_scoped_grants_do_not_cross_tenants(): void
    {
        $tenantA = Tenant::factory()->create([
            'settings' => ['permissions' => ['tenant.settings.override']],
        ]);
        $tenantB = Tenant::factory()->create();
        $user = User::factory()->create();

        $permission = Permission::query()->create([
            'name_en' => 'Tenant Settings Override',
            'slug' => 'tenant.settings.override',
            'category' => 'security',
            'scope' => 'tenant',
            'tenant_id' => $tenantB->id,
            'is_active' => true,
            'is_system' => false,
        ]);
        $user->permissions()->attach($permission->id, [
            'assigned_at' => now(),
            'assigned_by' => $user->id,
        ]);

        $tenantContext = app(TenantContextService::class);
        $authorization = app(\MaaleArna\Arna\Core\Authorization\Services\AuthorizationService::class);

        self::assertNotNull($tenantContext->setTenantById($tenantA->id));
        self::assertFalse($authorization->hasPermission(
            'tenant.settings.override',
            $user,
            $tenantA->id,
        ));

        self::assertNotNull($tenantContext->setTenantById($tenantB->id));
        self::assertTrue($authorization->hasPermission(
            'tenant.settings.override',
            $user,
            $tenantB->id,
        ));

        $tenantContext->clearTenant();
    }
}
