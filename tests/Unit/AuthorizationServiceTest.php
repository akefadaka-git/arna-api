<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\UserRoleAssignment;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Exceptions\AuthorizationException;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantMembershipService;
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

        $this->user->permissions()->attach($permission->id);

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
        $role = Role::create(['slug' => 'editor', 'name' => 'Editor', 'scope' => 'platform', 'is_active' => true]);
        $permission = Permission::factory()->create(['slug' => 'files.upload']);
        $role->permissions()->attach($permission->id);

        $this->user->roles()->attach($role->id);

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

        $this->user->permissions()->attach($permission->id);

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
        $role = Role::create(['slug' => 'admin', 'name' => 'Admin', 'scope' => 'platform', 'is_active' => true]);
        $this->user->roles()->attach($role->id);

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
    public function an_expired_first_class_role_assignment_cannot_authorize_a_permission(): void
    {
        $role = Role::create([
            'slug' => 'expired-assignment-role',
            'name' => 'Expired assignment role',
            'scope' => 'platform',
            'is_active' => true,
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'assignment.expired.test',
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id);
        DB::table('user_has_roles')->insert([
            'user_id' => $this->user->id,
            'role_id' => $role->id,
            'assigned_at' => now()->subDays(2),
            'assigned_by' => null,
        ]);
        UserRoleAssignment::query()->create([
            'user_id' => $this->user->id,
            'role_id' => $role->id,
            'scope_type' => 'platform',
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'expires_at' => now()->subMinute(),
        ]);

        $this->assertFalse($this->service->hasPermission('assignment.expired.test', $this->user));
    }

    #[Test]
    public function a_legacy_pivot_without_a_canonical_assignment_never_grants_a_role_or_permission(): void
    {
        $role = Role::create([
            'slug' => 'legacy-pivot-only-role',
            'name' => 'Legacy pivot only role',
            'scope' => 'platform',
            'is_active' => true,
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'legacy.pivot.only.permission',
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id);
        DB::table('user_has_roles')->insert([
            'user_id' => $this->user->id,
            'role_id' => $role->id,
            'assigned_at' => now(),
            'assigned_by' => null,
        ]);

        $this->assertFalse($this->service->hasRole('legacy-pivot-only-role', $this->user));
        $this->assertFalse($this->service->hasPermission('legacy.pivot.only.permission', $this->user));
    }

    #[Test]
    public function assignment_keys_allow_multiple_scopes_for_the_same_user_and_role(): void
    {
        $role = Role::create([
            'slug' => 'multi-scope-manager',
            'name' => 'Multi-scope manager',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $base = [
            'user_id' => $this->user->id,
            'role_id' => $role->id,
            'tenant_id' => $this->tenant->id,
            'scope_type' => 'department',
        ];

        $first = UserRoleAssignment::assignmentKey($base + ['department_id' => 101]);
        $second = UserRoleAssignment::assignmentKey($base + ['department_id' => 102]);

        $this->assertNotSame($first, $second);
    }

    #[Test]
    public function an_active_first_class_role_assignment_can_authorize_a_global_permission(): void
    {
        $role = Role::create([
            'slug' => 'active-assignment-role',
            'name' => 'Active assignment role',
            'scope' => 'platform',
            'is_active' => true,
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'assignment.active.test',
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id);
        $this->user->roles()->attach($role->id);

        $assignment = UserRoleAssignment::query()
            ->where('user_id', $this->user->id)
            ->where('role_id', $role->id)
            ->firstOrFail();
        $assignment->update([
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addDay(),
            'status' => 'active',
        ]);

        $this->assertTrue($this->service->hasPermission('assignment.active.test', $this->user));
    }

    #[Test]
    public function explicit_deny_override_wins_over_a_direct_permission_grant(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'override.deny.test',
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
            'is_system' => false,
        ]);
        $this->user->permissions()->attach($permission->id);
        DB::table('user_permission_overrides')->insert([
            'user_id' => $this->user->id,
            'permission_id' => $permission->id,
            'tenant_id' => null,
            'effect' => 'deny',
            'reason' => 'Deny precedence regression.',
            'starts_at' => now()->subMinute(),
            'expires_at' => null,
            'revoked_at' => null,
            'assigned_by' => null,
            'revoked_by' => null,
            'approval_reference' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertFalse($this->service->hasPermission('override.deny.test', $this->user));
    }

    #[Test]
    public function allow_override_cannot_grant_a_system_critical_permission(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'override.system.allow.test',
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
            'is_system' => true,
        ]);
        DB::table('user_permission_overrides')->insert([
            'user_id' => $this->user->id,
            'permission_id' => $permission->id,
            'tenant_id' => null,
            'effect' => 'allow',
            'reason' => 'System permission allow guard regression.',
            'starts_at' => now()->subMinute(),
            'expires_at' => null,
            'revoked_at' => null,
            'assigned_by' => null,
            'revoked_by' => null,
            'approval_reference' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertFalse($this->service->hasPermission('override.system.allow.test', $this->user));
    }

    #[Test]
    public function revoking_a_canonical_role_assignment_invalidates_cached_permissions(): void
    {
        $role = Role::create([
            'slug' => 'revocable-role',
            'name' => 'Revocable role',
            'scope' => 'platform',
            'is_active' => true,
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'assignment.revocation.test',
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id);
        $this->user->roles()->attach($role->id);

        $this->assertTrue($this->service->hasPermission('assignment.revocation.test', $this->user));

        $assignment = UserRoleAssignment::query()
            ->where('user_id', $this->user->id)
            ->where('role_id', $role->id)
            ->firstOrFail();
        $assignment->update(['status' => 'revoked', 'revoked_at' => now()]);

        $this->assertFalse($this->service->hasPermission('assignment.revocation.test', $this->user));
    }

    #[Test]
    public function detaching_a_direct_permission_invalidates_cached_permissions(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'direct.revocation.test',
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $this->user->permissions()->attach($permission->id);
        $this->assertTrue($this->service->hasPermission('direct.revocation.test', $this->user));

        $this->user->permissions()->detach($permission->id);

        $this->assertFalse($this->service->hasPermission('direct.revocation.test', $this->user));
    }

    #[Test]
    public function suspending_tenant_membership_invalidates_tenant_permissions(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'tenant.membership.guard.test',
            'scope' => 'tenant',
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $this->user->permissions()->attach($permission->id);
        $this->assertTrue($this->service->hasPermission(
            'tenant.membership.guard.test',
            $this->user,
            $this->tenant->id,
        ));

        app(TenantMembershipService::class)->suspend(
            $this->tenant->id,
            $this->user->id,
            $this->user,
            'Authorization membership guard regression.',
        );

        $this->assertFalse($this->service->hasPermission(
            'tenant.membership.guard.test',
            $this->user,
            $this->tenant->id,
        ));
    }


}