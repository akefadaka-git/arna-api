<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Config;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Middleware\TenantMembershipMiddleware;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\RequestTenantResolver;
use MaaleArna\Arna\Core\Tenancy\Services\TenantAccessManagementService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class Phase0AuthorizationDenialTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('arna.tenant.context_resolver', RequestTenantResolver::class);
        Config::set('arna.tenant.isolation_enabled', true);
        $this->app['router']->aliasMiddleware(
            'tenant.membership',
            TenantMembershipMiddleware::class
        );
    }

    #[Test]
    public function authenticated_non_member_is_denied_cross_tenant_file_access(): void
    {
        $memberTenant = Tenant::factory()->create(['is_active' => true]);
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $user->tenants()->attach($memberTenant->id);

        $response = $this->actingAs($user, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $otherTenant->id)
            ->getJson('/api/files');

        $response->assertForbidden();
    }

    #[Test]
    public function tenant_a_permission_does_not_authorize_the_same_http_action_in_tenant_b(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $member = User::factory()->create(['is_active' => true]);

        foreach ([$tenantA, $tenantB] as $tenant) {
            foreach ([$actor, $member] as $user) {
                DB::table('tenant_memberships')->insert([
                    'tenant_id' => $tenant->id,
                    'user_id' => $user->id,
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $permission = Permission::query()->create([
            'name_en' => 'P1.1 tenant A HTTP probe permission',
            'slug' => 'p11.tenant-a.http-probe.'.bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'is_active' => true,
        ]);
        $role = Role::query()->create([
            'name_en' => 'P1.1 tenant A HTTP probe role',
            'slug' => 'p11-tenant-a-http-probe-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);

        app(TenantContextService::class)->setTenantById((int) $tenantA->id);
        app(TenantAccessManagementService::class)->assignUserRole(
            (int) $member->id,
            (int) $role->id,
            (int) $actor->id,
            ['reason' => 'P1.1 tenant-bound authorization regression'],
        );

        $route = '/_test/p1-1-tenant-bound-permission';
        $this->app['router']->get($route, static function () {
            return response()->json(['success' => true]);
        })->middleware([
            'auth:sanctum',
            'tenant.membership',
            'auth.permission:'.$permission->slug,
        ]);

        $allowed = $this->actingAs($member, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenantA->id)
            ->getJson($route);
        $allowed->assertOk();

        $denied = $this->withHeader('X-Tenant-ID', (string) $tenantB->id)
            ->getJson($route);
        $denied->assertForbidden();
        $denied->assertJsonPath('error.code', 'AUTH_PERMISSION_DENIED');
    }

    #[Test]
    public function tenant_member_without_file_list_permission_is_denied(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $user->tenants()->attach($tenant->id);

        $response = $this->actingAs($user, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/files');

        $response->assertForbidden();
    }
}
