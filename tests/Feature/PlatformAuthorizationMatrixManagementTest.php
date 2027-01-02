<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\Data\RolePermissionGrants;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Audit\Models\AuditLog;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class PlatformAuthorizationMatrixManagementTest extends TestCase
{
    use RefreshDatabase;

    private PlatformApplication $adminApplication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminApplication = PlatformApplication::query()->create([
            'name_am' => 'አስተዳደር',
            'name_en' => 'Administration',
            'slug' => 'admin',
            'domain' => 'admin.test',
            'is_active' => true,
        ]);
    }

    private function permission(string $slug, bool $system = false, string $scope = 'global'): Permission
    {
        return Permission::query()->where('slug', $slug)->first()
            ?? Permission::query()->create([
                'name_am' => $slug,
                'name_en' => $slug,
                'slug' => $slug,
                'category' => 'test',
                'scope' => $scope,
                'tenant_id' => null,
                'application_id' => $slug === 'app.admin.access' ? $this->adminApplication->id : null,
                'is_active' => true,
                'is_system' => $system,
            ]);
    }

    private function role(string $slug): Role
    {
        return Role::query()->create([
            'name_am' => $slug,
            'name_en' => $slug,
            'slug' => $slug,
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
    }

    private function actorWith(array $slugs): User
    {
        $user = User::factory()->create();
        $role = $this->role('actor_' . $user->id);
        foreach (array_unique(['app.admin.access', ...$slugs]) as $slug) {
            $permission = Permission::query()->where('slug', $slug)->first()
                ?? $this->permission($slug, in_array($slug, [
                    'app.admin.access',
                    'platform.authorization.matrix.view',
                    'platform.authorization.matrix.manage',
                    'platform.authorization.matrix.approve',
                ], true), $slug === 'app.admin.access' ? 'application' : 'global');
            $role->permissions()->attach($permission->id, ['assigned_at' => now()]);
        }
        $user->roles()->attach($role->id, ['assigned_at' => now(), 'assigned_by' => $user->id]);
        return $user;
    }

    private function proposal(User $actor, Role $target, array $permissionIds): int
    {
        Sanctum::actingAs($actor);
        $response = $this->postJson('/api/admin/platform/authorization-matrix/proposals', [
            'role_id' => $target->id,
            'permission_ids' => $permissionIds,
            'reason' => 'Approved matrix change request',
        ]);
        $response->assertCreated();
        return (int) $response->json('data.change_set_id');
    }

    #[Test]
    public function a_manager_cannot_delegate_a_permission_they_do_not_hold(): void
    {
        $view = $this->permission('platform.authorization.matrix.view', true);
        $manage = $this->permission('platform.authorization.matrix.manage', true);
        $secret = $this->permission('finance.personal.transaction.view_own');
        $actor = $this->actorWith([$view->slug, $manage->slug]);
        $target = $this->role('custom_finance_viewer');

        Sanctum::actingAs($actor);
        $this->postJson('/api/admin/platform/authorization-matrix/proposals', [
            'role_id' => $target->id,
            'permission_ids' => [$secret->id],
            'reason' => 'Attempt unauthorized delegation',
        ])->assertForbidden();

        $this->assertDatabaseCount('authorization_matrix_change_sets', 0);
    }

    #[Test]
    public function super_admin_and_system_permissions_are_protected(): void
    {
        $view = $this->permission('platform.authorization.matrix.view', true);
        $manage = $this->permission('platform.authorization.matrix.manage', true);
        $actor = $this->actorWith([$view->slug, $manage->slug]);
        $superAdmin = $this->role('super_admin');
        $custom = $this->role('custom_protected_test');
        $protected = $this->permission('app.admin.access', true, 'application');
        $custom->permissions()->attach($protected->id, ['assigned_at' => now()]);

        Sanctum::actingAs($actor);
        $this->postJson('/api/admin/platform/authorization-matrix/proposals', [
            'role_id' => $superAdmin->id,
            'permission_ids' => [],
            'reason' => 'Attempt protected role change',
        ])->assertForbidden();

        $this->postJson('/api/admin/platform/authorization-matrix/proposals', [
            'role_id' => $custom->id,
            'permission_ids' => [],
            'reason' => 'Attempt protected permission removal',
        ])->assertUnprocessable();
    }

    #[Test]
    public function matrix_publish_requires_independent_approval_and_records_scope_and_audit(): void
    {
        $view = $this->permission('platform.authorization.matrix.view', true);
        $manage = $this->permission('platform.authorization.matrix.manage', true);
        $approve = $this->permission('platform.authorization.matrix.approve', true);
        $personal = $this->permission('finance.personal.transaction.view_own', false, 'tenant');
        $actor = $this->actorWith([$view->slug, $manage->slug, $approve->slug, $personal->slug]);
        $target = $this->role('custom_personal_finance_viewer');

        $changeSet = $this->proposal($actor, $target, [$personal->id]);

        Sanctum::actingAs($actor);
        $this->postJson('/api/admin/platform/authorization-matrix/proposals/' . $changeSet . '/approve', [
            'reason' => 'Attempt self approval',
        ])->assertForbidden();

        $secondApprover = $this->actorWith([$view->slug, $approve->slug]);
        Sanctum::actingAs($secondApprover);
        $this->postJson('/api/admin/platform/authorization-matrix/proposals/' . $changeSet . '/approve', [
            'reason' => 'Independent security review',
        ])->assertOk();

        $this->postJson('/api/admin/platform/authorization-matrix/proposals/' . $changeSet . '/publish', [])
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        $this->assertTrue($target->fresh()->hasPermission($personal->slug));
        $this->assertDatabaseHas('authorization_matrix_change_sets', [
            'id' => $changeSet,
            'status' => 'published',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'authorization.matrix.proposed',
            'resource_id' => (string) $target->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'authorization.matrix.approved',
            'resource_id' => (string) $target->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'authorization.matrix.published',
            'resource_id' => (string) $target->id,
        ]);

        $snapshot = json_decode(
            (string) $this->db()->table('authorization_matrix_change_sets')->where('id', $changeSet)->value('scope_snapshot'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame('own_record', $snapshot[0]['data_scope']);
    }

    #[Test]
    public function user_role_assignment_is_delegation_limited_and_never_self_service(): void
    {
        $view = $this->permission('platform.authorization.matrix.view', true);
        $manage = $this->permission('platform.authorization.matrix.manage', true);
        $restricted = $this->permission('finance.journal.post');
        $actor = $this->actorWith([$view->slug, $manage->slug]);
        $targetUser = User::factory()->create();
        $role = $this->role('custom_finance_poster');
        $role->permissions()->attach($restricted->id, ['assigned_at' => now()]);

        Sanctum::actingAs($actor);
        $this->postJson('/api/admin/platform/users/' . $targetUser->id . '/roles', [
            'role_id' => $role->id,
            'reason' => 'Attempt to delegate a permission not held',
        ])->assertForbidden();

        $this->postJson('/api/admin/platform/users/' . $actor->id . '/roles', [
            'role_id' => $role->id,
            'reason' => 'Attempt self role escalation',
        ])->assertForbidden();

        $this->assertDatabaseMissing('user_has_roles', [
            'user_id' => $targetUser->id,
            'role_id' => $role->id,
        ]);
    }

    #[Test]
    public function custom_roles_are_audited_and_canonical_role_metadata_is_protected(): void
    {
        $manage = $this->permission('platform.authorization.matrix.manage', true);
        $actor = $this->actorWith([$manage->slug]);

        Sanctum::actingAs($actor);
        $response = $this->postJson('/api/admin/platform/roles', [
            'slug' => 'custom_department_reader',
            'name_en' => 'Department Reader',
            'name_am' => 'የዲፓርትመንት አንባቢ',
            'reason' => 'Create scoped custom role',
        ])->assertCreated();

        $roleId = (int) $response->json('data.id');
        $this->assertDatabaseHas('roles', [
            'id' => $roleId,
            'slug' => 'custom_department_reader',
            'scope' => 'platform',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'authorization.matrix.role_created',
            'resource_id' => (string) $roleId,
        ]);

        $canonical = $this->role('employee');
        $this->patchJson('/api/admin/platform/roles/' . $canonical->id, [
            'name_en' => 'Escalated Employee',
            'reason' => 'Attempt canonical role mutation',
        ])->assertForbidden();
    }

    #[Test]
    public function canonical_seeder_revokes_legacy_executive_and_governance_grants(): void
    {
        $cfo = $this->role('cfo');
        $executive = $this->permission('dashboard.executive.view');
        $financeAccess = $this->permission('app.finance.access');
        $cfo->permissions()->attach($executive->id, ['assigned_at' => now()]);

        (new RolePermissionSeeder())->seed(
            ['cfo' => $cfo],
            [
                'dashboard.executive.view' => $executive,
                'app.finance.access' => $financeAccess,
            ],
        );

        $this->assertDatabaseMissing('role_has_permissions', [
            'role_id' => $cfo->id,
            'permission_id' => $executive->id,
        ]);
        self::assertContains('dashboard.executive.view', RolePermissionGrants::REVOKED_GRANTS['cfo']);
        self::assertContains('app.governance.access', RolePermissionGrants::REVOKED_GRANTS['committee_chair']);
    }

    #[Test]
    public function global_role_assignment_rejects_tenant_application_and_inactive_roles(): void
    {
        $view = $this->permission('platform.authorization.matrix.view', true);
        $manage = $this->permission('platform.authorization.matrix.manage', true);
        $actor = $this->actorWith([$view->slug, $manage->slug]);
        $target = User::factory()->create();

        $tenantRole = Role::query()->create([
            'name_am' => 'Tenant role', 'name_en' => 'Tenant role',
            'slug' => 'tenant_scoped_assignment_test', 'scope' => 'tenant',
            'tenant_id' => null, 'application_id' => null, 'is_active' => true,
        ]);
        $applicationRole = Role::query()->create([
            'name_am' => 'Application role', 'name_en' => 'Application role',
            'slug' => 'application_scoped_assignment_test', 'scope' => 'application',
            'tenant_id' => null, 'application_id' => $this->adminApplication->id, 'is_active' => true,
        ]);
        $inactivePlatformRole = Role::query()->create([
            'name_am' => 'Inactive platform role', 'name_en' => 'Inactive platform role',
            'slug' => 'inactive_platform_assignment_test', 'scope' => 'platform',
            'tenant_id' => null, 'application_id' => null, 'is_active' => false,
        ]);

        Sanctum::actingAs($actor);
        foreach ([$tenantRole, $applicationRole, $inactivePlatformRole] as $role) {
            $this->postJson('/api/admin/platform/users/' . $target->id . '/roles', [
                'role_id' => $role->id, 'reason' => 'Reject non assignable role',
            ])->assertNotFound();
            $this->assertDatabaseMissing('user_has_roles', ['user_id' => $target->id, 'role_id' => $role->id]);
        }
    }

    #[Test]
    public function tenant_and_application_roles_do_not_grant_global_matrix_delegation_authority(): void
    {
        $view = $this->permission('platform.authorization.matrix.view', true);
        $manage = $this->permission('platform.authorization.matrix.manage', true);
        $restricted = $this->permission('finance.journal.post');
        $actor = $this->actorWith([$view->slug, $manage->slug]);
        $tenantRole = Role::query()->create([
            'name_am' => 'Tenant authority', 'name_en' => 'Tenant authority',
            'slug' => 'tenant_matrix_authority_test', 'scope' => 'tenant',
            'tenant_id' => null, 'application_id' => null, 'is_active' => true,
        ]);
        $tenantRole->permissions()->attach($restricted->id, ['assigned_at' => now()]);
        $actor->roles()->attach($tenantRole->id, ['assigned_at' => now(), 'assigned_by' => $actor->id]);

        $target = $this->role('custom_global_finance_poster');
        $target->permissions()->attach($restricted->id, ['assigned_at' => now()]);

        Sanctum::actingAs($actor);
        $this->postJson('/api/admin/platform/users/' . User::factory()->create()->id . '/roles', [
            'role_id' => $target->id, 'reason' => 'Reject tenant-only delegation authority',
        ])->assertForbidden();
    }

    private function db(): \Illuminate\Database\Connection
    {
        return app('db')->connection();
    }
}
