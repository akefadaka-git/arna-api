<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Support\UserAttacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Exceptions\AuthorizationException;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AuthorizationServiceTest extends TestCase
{
    use RefreshDatabase;

    private AuthorizationService $service;
    private Tenant $tenant;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new AuthorizationService();

        $this->tenant = Tenant::factory()->create(['is_active' => true]);

        $this->user = User::factory()->create([
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $this->user->tenants()->attach($this->tenant->id);
    }

    // =========================================================================
    // hasPermission – correct order: slug first, user second
    // =========================================================================

    #[Test]
    public function it_returns_true_when_user_has_permission_globally(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'files.upload',
            'scope' => 'global',
            'tenant_id' => null,
        ]);

        $this->user->permissions()->attach($permission->id);

        $has = $this->service->hasPermission('files.upload', $this->user);
        $this->assertTrue($has);
    }

    #[Test]
    public function it_returns_true_when_user_has_permission_tenant_scoped(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'files.upload',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
        ]);

        app(TenantContextService::class)->setTenantById((int) $this->tenant->id);
        $this->grantTenantPermissionFixture($this->user, $permission, (int) $this->tenant->id);

        $has = $this->service->hasPermission(
            'files.upload',
            $this->user,
            $this->tenant->id
        );
        $this->assertTrue($has);
    }

    #[Test]
    public function it_returns_false_when_user_lacks_permission(): void
    {
        app(TenantContextService::class)->clearTenant();

        $has = $this->service->hasPermission('non.existent', $this->user);
        $this->assertFalse($has);
    }

    #[Test]
    public function it_returns_false_when_permission_exists_but_not_assigned(): void
    {
        Permission::factory()->create(['slug' => 'files.upload']);

        $has = $this->service->hasPermission('files.upload', $this->user);
        $this->assertFalse($has);
    }

    #[Test]
    public function it_checks_tenant_scoped_permission_with_wrong_tenant(): void
    {
        $otherTenant = Tenant::factory()->create();

        $permission = Permission::factory()->create([
            'slug' => 'files.upload',
            'scope' => 'tenant',
            'tenant_id' => $otherTenant->id,
        ]);

        $this->user->permissions()->attach($permission->id);

        $has = $this->service->hasPermission(
            'files.upload',
            $this->user,
            $this->tenant->id
        );
        $this->assertFalse($has);
    }

    #[Test]
    public function it_returns_true_when_user_has_permission_via_role(): void
    {
        // Create role manually (no factory needed)
        $role = Role::create(['slug' => 'editor', 'name_en' => 'Editor', 'scope' => 'platform', 'tenant_id' => null, 'is_active' => true]);
        $permission = Permission::factory()->create(['slug' => 'files.upload', 'scope' => 'global', 'tenant_id' => null, 'is_active' => true]);
        $role->permissions()->attach($permission->id);

        (new UserAttacher())->attachRole($this->user, $role, null);

        $has = $this->service->hasPermission('files.upload', $this->user);
        $this->assertTrue($has);
    }

    // =========================================================================
    // requirePermission – correct order: slug first, user second
    // =========================================================================

    #[Test]
    public function it_does_not_throw_exception_when_user_has_permission(): void
    {
        $permission = Permission::factory()->create(['slug' => 'files.upload']);
        $this->user->permissions()->attach($permission->id);

        $this->service->requirePermission('files.upload', $this->user);
        $this->assertTrue(true);
    }

    #[Test]
    public function it_throws_authorization_exception_when_user_lacks_permission(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->service->requirePermission('files.upload', $this->user);
    }

    #[Test]
    public function it_throws_exception_with_tenant_context_when_missing(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'files.upload',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
        ]);

        app(TenantContextService::class)->setTenantById((int) $this->tenant->id);
        $this->grantTenantPermissionFixture($this->user, $permission, (int) $this->tenant->id);

        // Correct tenant – no exception.
        $this->service->requirePermission('files.upload', $this->user, $this->tenant->id);
        $this->assertTrue(true);

        // Wrong tenant – should throw.
        $this->expectException(AuthorizationException::class);
        $this->service->requirePermission('files.upload', $this->user, 99999);
    }

    // =========================================================================
    // hasRole – correct order: slug first, user second
    // =========================================================================

    #[Test]
    public function it_returns_true_when_user_has_role(): void
    {
        $role = Role::create(['slug' => 'admin', 'name_en' => 'Admin', 'scope' => 'platform', 'tenant_id' => null, 'is_active' => true]);
        (new UserAttacher())->attachRole($this->user, $role, null);

        $has = $this->service->hasRole('admin', $this->user);
        $this->assertTrue($has);
    }

    #[Test]
    public function it_returns_false_when_user_lacks_role(): void
    {
        $has = $this->service->hasRole('admin', $this->user);
        $this->assertFalse($has);
    }

    // =========================================================================
    // Edge Cases
    // =========================================================================

    #[Test]
    public function it_handles_null_tenant_gracefully_for_global_permissions(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'files.upload',
            'scope' => 'global',
            'tenant_id' => null,
        ]);

        $this->user->permissions()->attach($permission->id);

        $has = $this->service->hasPermission('files.upload', $this->user, null);
        $this->assertTrue($has);

        $has = $this->service->hasPermission('files.upload', $this->user, $this->tenant->id);
        $this->assertTrue($has);
    }

    #[Test]
    public function it_handles_missing_user_gracefully(): void
    {
        $has = $this->service->hasPermission('files.upload', null);
        $this->assertFalse($has);

        $this->expectException(AuthorizationException::class);
        $this->service->requirePermission('files.upload', null);
    }

    #[Test]
    public function legacy_role_pivots_cannot_grant_tenant_scoped_permissions(): void
    {
        $role = Role::create([
            'slug' => 'legacy-tenant-role-'.bin2hex(random_bytes(3)),
            'name_en' => 'Legacy Tenant Role',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'tenant.only.permission',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id);
        $this->user->roles()->attach($role->id);
        app(TenantContextService::class)->setTenantById((int) $this->tenant->id);

        $this->assertFalse($this->service->hasRole($role->slug, $this->user, $this->tenant->id));
        $this->assertFalse($this->service->hasPermission(
            'tenant.only.permission',
            $this->user,
            $this->tenant->id
        ));
    }

    #[Test]
    public function role_lifecycle_cache_invalidation_removes_cached_legacy_role_grants(): void
    {
        $role = Role::create([
            'slug' => 'cache-role-'.bin2hex(random_bytes(3)),
            'name_en' => 'Cache Role',
            'scope' => 'platform',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'cache.role.permission',
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id);
        (new UserAttacher())->attachRole($this->user, $role, null);

        $this->assertTrue($this->service->hasPermission('cache.role.permission', $this->user));
        $role->update(['is_active' => false]);
        $this->service->clearRoleCache($role);

        $this->assertFalse($this->service->hasPermission('cache.role.permission', $this->user));
    }

    #[Test]
    public function permission_lifecycle_cache_invalidation_removes_cached_direct_grants(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'cache.direct.permission',
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $this->user->permissions()->attach($permission->id);

        $this->assertTrue($this->service->hasPermission('cache.direct.permission', $this->user));
        $permission->update(['is_active' => false]);
        $this->service->clearPermissionCache($permission);

        $this->assertFalse($this->service->hasPermission('cache.direct.permission', $this->user));
    }



    #[Test]
    public function tenant_role_checks_use_the_tenant_assignment_ledger_not_legacy_role_pivots(): void
    {
        $role = Role::create([
            'slug' => 'ledger-tenant-role-'.bin2hex(random_bytes(3)),
            'name_en' => 'Ledger Tenant Role',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $this->user->roles()->attach($role->id);
        app(TenantContextService::class)->setTenantById((int) $this->tenant->id);

        $this->assertFalse($this->service->hasRole($role->slug, $this->user, $this->tenant->id));

        DB::table('user_role_assignments')->insert([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->user->id, 'role_id' => $role->id,
            'scope_type' => 'tenant', 'scope_id' => $this->tenant->id,
            'status' => 'active', 'starts_at' => now(),
            'reason' => 'Authorize role through canonical tenant assignment ledger',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertTrue($this->service->hasRole($role->slug, $this->user, $this->tenant->id));

        DB::table('user_role_assignments')->where('tenant_id', $this->tenant->id)
            ->where('user_id', $this->user->id)->where('role_id', $role->id)
            ->update(['status' => 'revoked', 'revoked_at' => now(), 'revocation_reason' => 'Regression test revocation.']);
        $this->assertFalse($this->service->hasRole($role->slug, $this->user, $this->tenant->id));

        DB::table('user_role_assignments')->insert([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->user->id, 'role_id' => $role->id,
            'scope_type' => 'tenant', 'scope_id' => $this->tenant->id, 'status' => 'active',
            'reason' => 'Expired canonical ledger grant regression.',
            'starts_at' => now()->subDays(2), 'expires_at' => now()->subDay(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertFalse($this->service->hasRole($role->slug, $this->user, $this->tenant->id));
    }



    #[Test]
    public function tenant_scoped_direct_grants_require_active_tenant_membership(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'membership.required.permission',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $this->grantTenantPermissionFixture($this->user, $permission, (int) $this->tenant->id);
        app(TenantContextService::class)->setTenantById((int) $this->tenant->id);

        $this->assertTrue($this->service->hasPermission(
            'membership.required.permission',
            $this->user,
            $this->tenant->id
        ));

        $this->user->tenants()->detach($this->tenant->id);

        $this->assertFalse($this->service->hasPermission(
            'membership.required.permission',
            $this->user,
            $this->tenant->id
        ));
    }



    #[Test]
    public function legacy_direct_permission_pivots_cannot_authorize_tenant_owned_permissions(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'legacy.direct.tenant.permission',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $this->user->permissions()->attach($permission->id);
        app(TenantContextService::class)->setTenantById((int) $this->tenant->id);

        $this->assertFalse($this->service->hasPermission(
            'legacy.direct.tenant.permission',
            $this->user,
            $this->tenant->id
        ));
    }

    #[Test]
    public function legacy_direct_grants_do_not_treat_shared_catalogue_permissions_as_tenant_owned(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'shared.catalogue.direct.grant',
            'scope' => 'tenant',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $this->user->permissions()->attach($permission->id);
        app(TenantContextService::class)->setTenantById((int) $this->tenant->id);

        $this->assertFalse($this->service->hasPermission(
            'shared.catalogue.direct.grant',
            $this->user,
            $this->tenant->id
        ));
    }



    #[Test]
    public function platform_roles_cannot_grant_a_tenant_owned_permission_row(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'tenant.owned.permission',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $role = Role::create([
            'slug' => 'platform-role-'.bin2hex(random_bytes(3)),
            'name_en' => 'Platform Role',
            'scope' => 'platform',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id);
        (new UserAttacher())->attachRole($this->user, $role, null);
        app(TenantContextService::class)->setTenantById((int) $this->tenant->id);

        $this->assertFalse($this->service->hasPermission(
            'tenant.owned.permission',
            $this->user,
            $this->tenant->id
        ));
    }


    private function grantTenantPermissionFixture(User $user, Permission $permission, int $tenantId): void
    {
        DB::table('scoped_permission_assignments')->insert([
            'tenant_id' => $tenantId,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'permission_id' => $permission->id,
            'scope_type' => 'tenant',
            'status' => 'active',
            'assigned_at' => now(),
            'assigned_by' => null,
            'reason' => 'Test fixture for tenant-scoped permission authorization',
            'valid_from' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }


}