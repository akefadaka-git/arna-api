<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\DB;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Authorization\\Models\\Permission;
use MaaleArna\\Arna\\Core\\Tenancy\\Models\\ScopedPermissionAssignment;
use MaaleArna\\Arna\\Core\\Tenancy\\Models\\Tenant;
use MaaleArna\\Arna\\Core\\Tenancy\\Services\\TenantContextService;
use Tests\\TestCase;

final class TenantAuthorizationSettingsBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_settings_do_not_grant_permissions_and_scoped_assignments_do_not_cross_tenants(): void
    {
        $tenantA = Tenant::factory()->create([
            'settings' => ['permissions' => ['tenant.settings.override']],
        ]);
        $tenantB = Tenant::factory()->create();
        $user = User::factory()->create();

        foreach ([$tenantA, $tenantB] as $tenant) {
            DB::table('tenant_memberships')->insert([
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $permission = Permission::query()->create([
            'name_en' => 'Tenant Settings Override',
            'slug' => 'tenant.settings.override',
            'category' => 'security',
            'scope' => 'tenant',
            'tenant_id' => $tenantB->id,
            'is_active' => true,
            'is_system' => false,
        ]);

        // A legacy direct pivot is deliberately present: tenant-scoped
        // authorization must ignore it and use the tenant assignment ledger.
        $user->permissions()->attach($permission->id, [
            'assigned_at' => now(),
            'assigned_by' => $user->id,
        ]);

        ScopedPermissionAssignment::query()->create([
            'tenant_id' => $tenantB->id,
            'subject_type' => ScopedPermissionAssignment::SUBJECT_USER,
            'subject_id' => $user->id,
            'permission_id' => $permission->id,
            'scope_type' => ScopedPermissionAssignment::SCOPE_TENANT,
            'status' => ScopedPermissionAssignment::STATUS_ACTIVE,
            'assigned_at' => now(),
            'assigned_by' => $user->id,
            'reason' => 'A1 tenant-boundary acceptance assignment',
            'valid_from' => now()->subMinute(),
        ]);

        $tenantContext = app(TenantContextService::class);
        $authorization = app(\\MaaleArna\\Arna\\Core\\Authorization\\Services\\AuthorizationService::class);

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
