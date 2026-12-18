<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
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
        $role = Role::create(['slug' => 'editor', 'name' => 'Editor']);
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
        $role = Role::create(['slug' => 'admin', 'name' => 'Admin']);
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

    #[Test]
    public function cache_generation_makes_late_writes_from_an_invalidated_generation_unreachable(): void
    {
        $permission = Permission::factory()->create([
            'slug' => 'cache.generation.probe',
            'scope' => 'global',
            'tenant_id' => null,
        ]);
        $this->user->permissions()->attach($permission->id);

        self::assertTrue($this->service->hasPermission($permission->slug, $this->user));

        $versionKey = 'auth:user_version:'.$this->user->id;
        $oldVersion = (int) Cache::get($versionKey);
        $this->user->permissions()->detach($permission->id);
        $this->service->clearUserCache($this->user);

        $newVersion = (int) Cache::get($versionKey);
        self::assertGreaterThan($oldVersion, $newVersion);

        // Simulate an in-flight request writing its stale result after invalidation.
        $resolvedTenantId = arna_tenant_id();
        $membership = $resolvedTenantId === null ? null : DB::table('tenant_memberships')
            ->where('tenant_id', $resolvedTenantId)->where('user_id', $this->user->id)
            ->first(['status', 'updated_at']);
        $membershipFingerprint = $resolvedTenantId === null
            ? 'global'
            : ($membership === null
                ? 'missing'
                : hash('sha256', (string) $membership->status.'|'.(string) $membership->updated_at));
        $lateOldGenerationKey = sprintf(
            'auth:permission:%d:v%d:%s:%s:null:%s',
            $this->user->id,
            $oldVersion,
            $permission->slug,
            $resolvedTenantId ?: 'null',
            $membershipFingerprint,
        );
        Cache::put($lateOldGenerationKey, true, 300);

        self::assertFalse(
            $this->service->hasPermission($permission->slug, $this->user),
            'A late cache write under an old generation must not be visible after invalidation.',
        );
    }

}