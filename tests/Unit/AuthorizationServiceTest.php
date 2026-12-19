<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Authorization\Services\RoleAssignmentLifecycleService;
use MaaleArna\Arna\Core\Exceptions\AuthorizationException;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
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
        $role = Role::create(['slug' => 'editor', 'name' => 'Editor', 'scope' => 'platform']);
        $permission = Permission::factory()->create(['slug' => 'files.upload']);
        $role->permissions()->attach($permission->id);

        app(RoleAssignmentLifecycleService::class)->assign($this->user, $role, [
            'scope_type' => 'platform',
            'status' => 'active',
            'reason' => 'AuthorizationService role-permission test.',
        ], $this->user);

        $has = $this->service->hasPermission('files.upload', $this->user);
        $this->assertTrue($has);
    }

    #[Test]
    public function an_active_deny_override_precedes_a_direct_permission_grant(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'override.deny.test', 'scope' => 'global', 'tenant_id' => null,
        ]);
        $this->user->permissions()->attach($permission->id, ['assigned_at' => now(), 'assigned_by' => $this->user->id]);
        DB::table('user_permission_overrides')->insert([
            'user_id' => $this->user->id, 'permission_id' => $permission->id,
            'tenant_id' => $this->tenant->id, 'effect' => 'deny', 'reason' => 'Regression test',
            'assigned_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertFalse($this->service->hasPermission($permission->slug, $this->user, $this->tenant->id));
    }

    #[Test]
    public function an_active_allow_override_grants_a_permission_without_a_role_or_direct_grant(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'override.allow.test', 'scope' => 'global', 'tenant_id' => null,
        ]);
        DB::table('user_permission_overrides')->insert([
            'user_id' => $this->user->id, 'permission_id' => $permission->id,
            'tenant_id' => $this->tenant->id, 'effect' => 'allow', 'reason' => 'Regression test',
            'assigned_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertTrue($this->service->hasPermission($permission->slug, $this->user, $this->tenant->id));
    }

    #[Test]
    public function deny_override_wins_when_both_allow_and_deny_are_active(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'override.precedence.test', 'scope' => 'global', 'tenant_id' => null,
        ]);
        foreach (['allow', 'deny'] as $effect) {
            DB::table('user_permission_overrides')->insert([
                'user_id' => $this->user->id, 'permission_id' => $permission->id,
                'tenant_id' => $this->tenant->id, 'effect' => $effect, 'reason' => 'Regression test',
                'assigned_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->assertFalse($this->service->hasPermission($permission->slug, $this->user, $this->tenant->id));
    }

    #[Test]
    public function expired_and_revoked_overrides_do_not_change_the_base_permission_result(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'override.inactive.test', 'scope' => 'global', 'tenant_id' => null,
        ]);
        foreach ([
            ['effect' => 'allow', 'expires_at' => now()->subMinute(), 'revoked_at' => null],
            ['effect' => 'allow', 'expires_at' => null, 'revoked_at' => now()],
        ] as $row) {
            DB::table('user_permission_overrides')->insert([
                'user_id' => $this->user->id, 'permission_id' => $permission->id,
                'tenant_id' => $this->tenant->id, 'effect' => $row['effect'], 'reason' => 'Regression test',
                'starts_at' => null, 'expires_at' => $row['expires_at'],
                'revoked_at' => $row['revoked_at'], 'assigned_by' => $this->user->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->assertFalse($this->service->hasPermission($permission->slug, $this->user, $this->tenant->id));
    }

    #[Test]
    public function override_mutation_takes_effect_after_user_authorization_cache_invalidation(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'override.cache.test', 'scope' => 'global', 'tenant_id' => null,
        ]);
        $this->assertFalse($this->service->hasPermission($permission->slug, $this->user, $this->tenant->id));

        DB::table('user_permission_overrides')->insert([
            'user_id' => $this->user->id, 'permission_id' => $permission->id,
            'tenant_id' => $this->tenant->id, 'effect' => 'allow', 'reason' => 'Regression test',
            'assigned_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertFalse($this->service->hasPermission($permission->slug, $this->user, $this->tenant->id));

        $this->service->clearUserCache($this->user);
        $this->assertTrue($this->service->hasPermission($permission->slug, $this->user, $this->tenant->id));
    }

    #[Test]
    public function cfo_financial_entity_assignment_authorizes_finance_permissions(): void
    {
        $application = PlatformApplication::create([
            'slug' => 'finance', 'name_en' => 'Finance', 'domain' => 'finance.example.test',
            'is_active' => true, 'is_frontend_ready' => true,
        ]);
        $role = Role::create([
            'slug' => 'cfo', 'name_en' => 'Chief Financial Officer', 'scope' => 'application',
            'tenant_id' => $this->tenant->id, 'application_id' => $application->id, 'is_active' => true,
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'finance.cfo.test', 'scope' => 'application', 'tenant_id' => null,
            'application_id' => $application->id, 'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);
        $entityId = DB::table('legal_entities')->insertGetId([
            'tenant_id' => $this->tenant->id, 'code' => 'CFO-AUTH-TEST',
            'name_en' => 'CFO authorization test', 'base_currency' => 'ETB', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        app(RoleAssignmentLifecycleService::class)->assign($this->user, $role, [
            'scope_type' => 'financial_entity', 'tenant_id' => $this->tenant->id,
            'application_id' => $application->id, 'financial_entity_id' => $entityId,
            'status' => 'active', 'reason' => 'CFO role scope regression.',
        ], $this->user);

        $this->assertTrue($this->service->hasPermission(
            $permission->slug, $this->user, $this->tenant->id, 'finance'
        ));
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
        $role = Role::create(['slug' => 'admin', 'name' => 'Admin', 'scope' => 'platform']);
        app(RoleAssignmentLifecycleService::class)->assign($this->user, $role, [
            'scope_type' => 'platform',
            'status' => 'active',
            'reason' => 'AuthorizationService role membership test.',
        ], $this->user);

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
        $this->user->roles()->attach($role->id);

        DB::table('user_role_assignments')->insert([
            'user_id' => $this->user->id,
            'role_id' => $role->id,
            'scope_type' => 'platform',
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'expires_at' => now()->subMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertFalse($this->service->hasPermission('assignment.expired.test', $this->user));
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

        DB::table('user_role_assignments')->insert([
            'user_id' => $this->user->id,
            'role_id' => $role->id,
            'scope_type' => 'platform',
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertTrue($this->service->hasPermission('assignment.active.test', $this->user));
    }

}