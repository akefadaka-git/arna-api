<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Tests\TestCase;

final class TenantAuthorizationSettingsBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('A1 tenant settings boundary acceptance requires disposable MySQL.');
        }
    }

    public function test_tenant_configuration_and_membership_preferences_have_separate_owners(): void
    {
        $tenantA = Tenant::factory()->create([
            'is_active' => true,
            'settings' => ['locale' => 'am', 'timezone' => 'Africa/Addis_Ababa', 'tenant_marker' => 'tenant-a'],
        ]);
        $tenantB = Tenant::factory()->create([
            'is_active' => true,
            'settings' => ['locale' => 'en', 'timezone' => 'UTC', 'tenant_marker' => 'tenant-b'],
        ]);
        $user = User::factory()->create(['is_active' => true]);

        $user->tenants()->attach($tenantA->id, [
            'joined_at' => now(),
            'status' => 'active',
            'settings' => json_encode(['dashboard_layout' => 'compact', 'membership_marker' => 'a']),
        ]);
        $user->tenants()->attach($tenantB->id, [
            'joined_at' => now(),
            'status' => 'active',
            'settings' => json_encode(['dashboard_layout' => 'expanded', 'membership_marker' => 'b']),
        ]);

        $membershipA = DB::table('tenant_memberships')
            ->where('tenant_id', $tenantA->id)
            ->where('user_id', $user->id)
            ->first();
        $membershipB = DB::table('tenant_memberships')
            ->where('tenant_id', $tenantB->id)
            ->where('user_id', $user->id)
            ->first();

        $this->assertSame('tenant-a', $tenantA->fresh()->settings['tenant_marker']);
        $this->assertSame('tenant-b', $tenantB->fresh()->settings['tenant_marker']);
        $this->assertSame('a', json_decode($membershipA->settings, true)['membership_marker']);
        $this->assertSame('b', json_decode($membershipB->settings, true)['membership_marker']);

        DB::table('tenant_memberships')
            ->where('tenant_id', $tenantA->id)
            ->where('user_id', $user->id)
            ->update([
                'settings' => json_encode(['dashboard_layout' => 'comfortable', 'membership_marker' => 'a-updated']),
                'updated_at' => now(),
            ]);

        $this->assertSame('tenant-a', $tenantA->fresh()->settings['tenant_marker']);
        $this->assertSame('tenant-b', $tenantB->fresh()->settings['tenant_marker']);
        $this->assertSame(
            'b',
            json_decode(
                DB::table('tenant_memberships')
                    ->where('tenant_id', $tenantB->id)
                    ->where('user_id', $user->id)
                    ->value('settings'),
                true,
            )['membership_marker'],
        );
    }

    public function test_tenant_settings_permission_from_another_tenant_is_not_authority_in_current_context(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $user->tenants()->attach($tenantA->id, ['status' => 'active']);
        $user->tenants()->attach($tenantB->id, ['status' => 'active']);

        $roleA = Role::query()->create([
            'name_en' => 'Tenant A Settings Administrator',
            'slug' => 'a1-settings-a-' . bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'is_active' => true,
        ]);
        $roleB = Role::query()->create([
            'name_en' => 'Tenant B Settings Administrator',
            'slug' => 'a1-settings-b-' . bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenantB->id,
            'is_active' => true,
        ]);
        $permissionA = Permission::query()->create([
            'name_en' => 'Manage Tenant A settings',
            'slug' => 'a1.tenant-a.settings.manage.' . bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'is_active' => true,
        ]);
        $permissionB = Permission::query()->create([
            'name_en' => 'Manage Tenant B settings',
            'slug' => 'a1.tenant-b.settings.manage.' . bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenantB->id,
            'is_active' => true,
        ]);

        $roleA->permissions()->attach($permissionA->id, ['assigned_at' => now()]);
        $roleB->permissions()->attach($permissionB->id, ['assigned_at' => now()]);
        $user->roles()->attach($roleA->id, ['assigned_at' => now()]);
        $user->roles()->attach($roleB->id, ['assigned_at' => now()]);

        $context = app(TenantContextService::class);
        $context->setTenantById((int) $tenantA->id);
        $authorization = app(AuthorizationService::class);

        $this->assertTrue($authorization->hasPermission($permissionA->slug, $user));
        $this->assertFalse($authorization->hasPermission($permissionB->slug, $user));

        $context->clearTenant();
    }
}
