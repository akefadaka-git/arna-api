<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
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

        // The user is an active member of both tenants. A grant in B must not
        // become effective in A, even when A's settings contain the same slug.
        $user->tenants()->attach([$tenantA->id, $tenantB->id]);

        $permission = Permission::query()->create([
            'name_en' => 'Tenant Settings Override',
            'slug' => 'tenant.settings.override',
            'category' => 'security',
            'scope' => 'tenant',
            'tenant_id' => $tenantB->id,
            'is_active' => true,
            'is_system' => false,
        ]);

        // Tenant-scoped authority lives in scoped_permission_assignments;
        // the legacy user_has_permissions pivot is deliberately not used.
        $this->grantTenantScopedPermission($user, $tenantB, $permission);

        $tenantContext = app(TenantContextService::class);
        $authorization = app(AuthorizationService::class);

        self::assertNotNull($tenantContext->setTenantById($tenantA->id));
        self::assertFalse($authorization->hasPermission(
            'tenant.settings.override',
            $user,
            $tenantA->id,
        ));
        self::assertDatabaseMissing('scoped_permission_assignments', [
            'tenant_id' => $tenantA->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'permission_id' => $permission->id,
        ]);

        self::assertNotNull($tenantContext->setTenantById($tenantB->id));
        self::assertTrue($authorization->hasPermission(
            'tenant.settings.override',
            $user,
            $tenantB->id,
        ));
        self::assertDatabaseHas('scoped_permission_assignments', [
            'tenant_id' => $tenantB->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'permission_id' => $permission->id,
            'scope_type' => 'tenant',
            'status' => 'active',
        ]);

        $tenantContext->clearTenant();
    }
}
