<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantAccessManagementService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class TenantAuthorizationSettingsBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_permission_cannot_be_assigned_through_tenant_access_management(): void
    {
        [$tenant, $actor, $member] = $this->tenantActors();
        $permission = Permission::query()->create([
            'name_en' => 'Global control',
            'slug' => 'global-control-'.bin2hex(random_bytes(4)),
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        app(TenantContextService::class)->setTenantById((int) $tenant->id);

        $this->expectException(ModelNotFoundException::class);
        app(TenantAccessManagementService::class)->assignPermission(
            'user',
            (int) $member->id,
            (int) $permission->id,
            (int) $actor->id,
            ['reason' => 'Global permissions are outside tenant administration'],
        );
    }

    public function test_permission_owned_by_another_tenant_cannot_be_assigned(): void
    {
        [$tenant, $actor, $member] = $this->tenantActors();
        $foreignTenant = Tenant::factory()->create(['is_active' => true]);
        $permission = Permission::query()->create([
            'name_en' => 'Foreign tenant permission',
            'slug' => 'foreign-tenant-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $foreignTenant->id,
            'is_active' => true,
        ]);
        app(TenantContextService::class)->setTenantById((int) $tenant->id);

        $this->expectException(ModelNotFoundException::class);
        app(TenantAccessManagementService::class)->assignPermission(
            'user',
            (int) $member->id,
            (int) $permission->id,
            (int) $actor->id,
            ['reason' => 'Foreign tenant permissions must remain isolated'],
        );
    }

    public function test_role_containing_foreign_tenant_permission_cannot_be_assigned(): void
    {
        [$tenant, $actor, $member] = $this->tenantActors();
        $foreignTenant = Tenant::factory()->create(['is_active' => true]);
        $foreignPermission = Permission::query()->create([
            'name_en' => 'Foreign role permission',
            'slug' => 'foreign-role-permission-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $foreignTenant->id,
            'is_active' => true,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Contaminated tenant role',
            'slug' => 'contaminated-role-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($foreignPermission->id, ['assigned_at' => now()]);
        app(TenantContextService::class)->setTenantById((int) $tenant->id);

        try {
            app(TenantAccessManagementService::class)->assignUserRole(
                (int) $member->id,
                (int) $role->id,
                (int) $actor->id,
                ['reason' => 'A role with a foreign permission must be rejected'],
            );
            self::fail('Expected the tenant role validation boundary to reject the assignment.');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
        }

        $this->assertDatabaseMissing('tenant_user_role_assignments', [
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'role_id' => $role->id,
        ]);
    }

    public function test_role_containing_global_permission_cannot_be_assigned(): void
    {
        [$tenant, $actor, $member] = $this->tenantActors();
        $globalPermission = Permission::query()->create([
            'name_en' => 'Global role permission',
            'slug' => 'global-role-permission-'.bin2hex(random_bytes(4)),
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Global permission role',
            'slug' => 'global-permission-role-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($globalPermission->id, ['assigned_at' => now()]);
        app(TenantContextService::class)->setTenantById((int) $tenant->id);

        try {
            app(TenantAccessManagementService::class)->assignUserRole(
                (int) $member->id,
                (int) $role->id,
                (int) $actor->id,
                ['reason' => 'Global permissions cannot be smuggled through a tenant role'],
            );
            self::fail('Expected the tenant role validation boundary to reject the assignment.');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
        }

        $this->assertDatabaseMissing('tenant_user_role_assignments', [
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'role_id' => $role->id,
        ]);
    }

    /** @return array{Tenant, User, User} */
    private function tenantActors(): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $member = User::factory()->create(['is_active' => true]);

        foreach ([$actor, $member] as $user) {
            DB::table('tenant_memberships')->insert([
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return [$tenant, $actor, $member];
    }
}
