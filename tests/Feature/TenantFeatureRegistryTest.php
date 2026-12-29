<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\ApplicationSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Tests\TestCase;

final class TenantFeatureRegistryTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_settings_do_not_grant_application_entitlements_without_authorization_assignment(): void
    {
        $applications = app(ApplicationSeeder::class)->seed();
        $permissions = app(PermissionSeeder::class)->seed($applications);
        $tenant = Tenant::factory()->create([
            'is_active' => true,
            'settings' => ['features' => ['calendar' => true]],
        ]);
        $user = User::factory()->create(['is_active' => true]);

        DB::table('tenant_memberships')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $calendar = $applications['calendar'];
        $permission = $permissions['app.calendar.access'];
        app(TenantContextService::class)->setTenantById((int) $tenant->id);
        $authorization = app(AuthorizationService::class);

        self::assertFalse(
            $authorization->canAccessApplication('calendar', $user, (int) $tenant->id),
            'A tenant settings feature flag must not bypass permission-based entitlement checks.',
        );

        DB::table('tenant_policy_assignments')->insert([
            'tenant_id' => $tenant->id,
            'assignment_type' => 'permission',
            'target_id' => $permission->id,
            'role_id' => null,
            'permission_id' => $permission->id,
            'status' => 'active',
            'assigned_by' => $user->id,
            'reason' => 'Explicit tenant entitlement for acceptance coverage',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $authorization->clearUserCache($user);

        self::assertTrue(
            $authorization->canAccessApplication('calendar', $user, (int) $tenant->id),
            'A registered active application plus a valid tenant permission assignment should grant access.',
        );

        $calendar->update(['is_active' => false]);
        self::assertFalse(
            $authorization->canAccessApplication('calendar', $user, (int) $tenant->id),
            'An inactive application must deny access even when a tenant entitlement exists.',
        );
    }
}
