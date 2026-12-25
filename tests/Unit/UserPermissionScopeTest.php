<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class UserPermissionScopeTest extends TestCase
{
    use RefreshDatabase;

    private AuthorizationService $authorization;
    private User $user;
    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->authorization = new AuthorizationService();
        $this->tenant = Tenant::factory()->create(['is_active' => true]);
        $this->user = User::factory()->create([
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $this->user->tenants()->attach($this->tenant->id);

        // Each ordinary scoped-permission test runs with an explicit trusted
        // tenant context. Tests that exercise missing context clear it locally.
        app(TenantContextService::class)->setTenantById($this->tenant->id);
    }

    #[Test]
    public function tenant_scoped_permission_is_granted_only_for_its_tenant(): void
    {
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $permission = Permission::factory()->create([
            'slug' => 'records.view',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
        ]);

        $this->grantTenantPermissionFixture($this->user, $permission, (int) $this->tenant->id);

        $this->assertTrue(
            $this->authorization->hasPermission('records.view', $this->user, $this->tenant->id)
        );
        $this->assertFalse(
            $this->authorization->hasPermission('records.view', $this->user, $otherTenant->id)
        );
    }

    #[Test]
    public function explicit_tenant_scope_is_denied_when_it_differs_from_trusted_context(): void
    {
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $permission = Permission::factory()->create([
            'slug' => 'records.view',
            'scope' => 'tenant',
            'tenant_id' => $otherTenant->id,
            'is_active' => true,
        ]);
        $role = Role::create([
            'slug' => 'tenant-admin',
            'name_en' => 'Tenant Admin',
            'scope' => 'tenant',
            'tenant_id' => $otherTenant->id,
            'is_active' => true,
        ]);
        $this->user->permissions()->attach($permission->id);
        $this->user->roles()->attach($role->id);

        $this->assertFalse(
            $this->authorization->hasPermission('records.view', $this->user, $otherTenant->id)
        );
        $this->assertFalse(
            $this->authorization->hasRole('tenant-admin', $this->user, $otherTenant->id)
        );
    }

    #[Test]
    public function legacy_tenant_permission_and_role_pivots_do_not_authorize(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'records.legacy-pivot.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $role = Role::create([
            'slug' => 'tenant-legacy-role-'.bin2hex(random_bytes(3)),
            'name_en' => 'Legacy Tenant Role',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);

        $role->permissions()->attach($permission->id);
        $this->user->permissions()->attach($permission->id);
        $this->user->roles()->attach($role->id);

        $this->assertFalse($this->authorization->hasPermission($permission->slug, $this->user, $this->tenant->id));
        $this->assertFalse($this->authorization->hasRole($role->slug, $this->user, $this->tenant->id));
    }

    #[Test]
    public function time_expired_and_revoked_scoped_direct_assignments_are_denied(): void
    {
        $expiredPermission = Permission::factory()->create([
            'slug' => 'records.expired-ledger.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $revokedPermission = Permission::factory()->create([
            'slug' => 'records.revoked-ledger.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);

        $assignedAt = now()->subDay();
        $expiredAt = now()->subMinute();
        DB::table('scoped_permission_assignments')->insert([
            [
                'tenant_id' => $this->tenant->id,
                'subject_type' => 'user',
                'subject_id' => $this->user->id,
                'permission_id' => $expiredPermission->id,
                'scope_type' => 'tenant',
                'status' => 'active',
                'assigned_at' => $assignedAt,
                'assigned_by' => null,
                'reason' => 'Expired assignment regression fixture.',
                'valid_from' => $assignedAt,
                'valid_until' => $expiredAt,
                'revoked_at' => null,
                'revoked_by' => null,
                'revocation_reason' => null,
                'expired_at' => null,
                'created_at' => $assignedAt,
                'updated_at' => $assignedAt,
            ],
            [
                'tenant_id' => $this->tenant->id,
                'subject_type' => 'user',
                'subject_id' => $this->user->id,
                'permission_id' => $revokedPermission->id,
                'scope_type' => 'tenant',
                'status' => 'revoked',
                'assigned_at' => $assignedAt,
                'assigned_by' => null,
                'reason' => 'Revoked assignment regression fixture.',
                'valid_from' => $assignedAt,
                'valid_until' => null,
                'revoked_at' => $expiredAt,
                'revoked_by' => null,
                'revocation_reason' => 'Explicitly revoked in fixture.',
                'expired_at' => null,
                'created_at' => $assignedAt,
                'updated_at' => $assignedAt,
            ],
        ]);

        $this->assertFalse($this->authorization->hasPermission($expiredPermission->slug, $this->user, $this->tenant->id));
        $this->assertFalse($this->authorization->hasPermission($revokedPermission->slug, $this->user, $this->tenant->id));
    }

    #[Test]
    public function time_expired_and_revoked_tenant_role_assignments_do_not_grant_roles_or_permissions(): void
    {
        $expiredRole = Role::create([
            'slug' => 'expired-tenant-role-'.bin2hex(random_bytes(3)),
            'name_en' => 'Expired Tenant Role',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $revokedRole = Role::create([
            'slug' => 'revoked-tenant-role-'.bin2hex(random_bytes(3)),
            'name_en' => 'Revoked Tenant Role',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $expiredPermission = Permission::factory()->create([
            'slug' => 'records.expired-role-permission.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $revokedPermission = Permission::factory()->create([
            'slug' => 'records.revoked-role-permission.'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $expiredRole->permissions()->attach($expiredPermission->id);
        $revokedRole->permissions()->attach($revokedPermission->id);

        $assignedAt = now()->subDay();
        $expiredAt = now()->subMinute();
        DB::table('tenant_user_role_assignments')->insert([
            [
                'tenant_id' => $this->tenant->id,
                'user_id' => $this->user->id,
                'role_id' => $expiredRole->id,
                'status' => 'active',
                'assigned_at' => $assignedAt,
                'assigned_by' => null,
                'reason' => 'Time-expired tenant role regression fixture.',
                'valid_from' => $assignedAt,
                'valid_until' => $expiredAt,
                'revoked_at' => null,
                'revoked_by' => null,
                'revocation_reason' => null,
                'expired_at' => null,
                'created_at' => $assignedAt,
                'updated_at' => $assignedAt,
            ],
            [
                'tenant_id' => $this->tenant->id,
                'user_id' => $this->user->id,
                'role_id' => $revokedRole->id,
                'status' => 'revoked',
                'assigned_at' => $assignedAt,
                'assigned_by' => null,
                'reason' => 'Revoked tenant role regression fixture.',
                'valid_from' => $assignedAt,
                'valid_until' => null,
                'revoked_at' => $expiredAt,
                'revoked_by' => null,
                'revocation_reason' => 'Explicitly revoked in fixture.',
                'expired_at' => null,
                'created_at' => $assignedAt,
                'updated_at' => $assignedAt,
            ],
        ]);

        $this->assertFalse($this->authorization->hasRole($expiredRole->slug, $this->user, $this->tenant->id));
        $this->assertFalse($this->authorization->hasPermission($expiredPermission->slug, $this->user, $this->tenant->id));
        $this->assertFalse($this->authorization->hasRole($revokedRole->slug, $this->user, $this->tenant->id));
        $this->assertFalse($this->authorization->hasPermission($revokedPermission->slug, $this->user, $this->tenant->id));
    }

    private function simulateRoutedHttpRequestWithoutTenantContext(): void
    {
        $request = app('request');
        $route = new \Illuminate\Routing\Route(['GET'], '/authorization-scope-test', static fn () => null);

        $request->setRouteResolver(static fn () => $route);
    }

    #[Test]
    public function explicit_tenant_scope_is_denied_when_trusted_context_is_missing(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'records.view',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $role = Role::create([
            'slug' => 'tenant-admin',
            'name_en' => 'Tenant Admin',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $this->user->permissions()->attach($permission->id);
        $this->user->roles()->attach($role->id);

        app(TenantContextService::class)->clearTenant();
        $this->simulateRoutedHttpRequestWithoutTenantContext();

        $this->assertFalse(
            $this->authorization->hasPermission('records.view', $this->user, $this->tenant->id)
        );
        $this->assertFalse(
            $this->authorization->hasRole('tenant-admin', $this->user, $this->tenant->id)
        );
    }

    #[Test]
    public function tenant_scoped_permission_is_not_granted_without_tenant_context(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'records.view',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
        ]);

        $this->user->permissions()->attach($permission->id);

        app(TenantContextService::class)->clearTenant();
        $this->simulateRoutedHttpRequestWithoutTenantContext();

        $this->assertFalse(
            $this->authorization->hasPermission('records.view', $this->user)
        );
    }

    #[Test]
    public function tenant_scoped_role_is_not_granted_without_tenant_context(): void
    {
        $role = Role::create([
            'slug' => 'tenant-admin',
            'name_en' => 'Tenant Admin',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);

        $this->user->roles()->attach($role->id);
        app(TenantContextService::class)->clearTenant();
        $this->simulateRoutedHttpRequestWithoutTenantContext();

        $this->assertFalse(
            $this->authorization->hasRole('tenant-admin', $this->user),
            'A tenant-scoped role must not grant access when trusted tenant context is absent.'
        );
    }

    #[Test]
    public function tenant_scoped_permission_inherited_from_role_is_denied_without_tenant_context(): void
    {
        $role = Role::create([
            'slug' => 'tenant-records-viewer',
            'name_en' => 'Tenant Records Viewer',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'records.view',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);

        $role->permissions()->attach($permission->id);
        $this->user->roles()->attach($role->id);
        app(TenantContextService::class)->clearTenant();
        $this->simulateRoutedHttpRequestWithoutTenantContext();

        $this->assertFalse(
            $this->authorization->hasPermission('records.view', $this->user)
        );
    }

    #[Test]
    public function inactive_permissions_and_roles_do_not_grant_access(): void
    {
        $role = Role::create([
            'slug' => 'inactive-records-viewer',
            'name_en' => 'Inactive Records Viewer',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'records.view',
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => false,
        ]);

        $role->permissions()->attach($permission->id);
        $this->user->roles()->attach($role->id);

        $this->assertFalse(
            $this->authorization->hasPermission('records.view', $this->user, $this->tenant->id)
        );
    }

    #[Test]
    public function inactive_direct_permission_does_not_grant_access(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'records.view',
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => false,
        ]);
        $this->user->permissions()->attach($permission->id);

        $this->assertFalse(
            $this->authorization->hasPermission('records.view', $this->user, $this->tenant->id)
        );
    }

    #[Test]
    public function inactive_role_does_not_grant_an_active_permission(): void
    {
        $role = Role::create([
            'slug' => 'inactive-records-viewer',
            'name_en' => 'Inactive Records Viewer',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => false,
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'records.view',
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
        ]);

        $role->permissions()->attach($permission->id);
        $this->user->roles()->attach($role->id);

        $this->assertFalse(
            $this->authorization->hasPermission('records.view', $this->user, $this->tenant->id)
        );
    }
}
