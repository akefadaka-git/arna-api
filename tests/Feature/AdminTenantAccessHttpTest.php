<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroup;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AdminTenantAccessHttpTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;
    private Tenant $tenantB;
    private User $admin;
    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenantA=Tenant::factory()->create(['is_active'=>true]);
        $this->tenantB=Tenant::factory()->create(['is_active'=>true]);
        $this->admin=User::factory()->create(['is_active'=>true]);
        $this->member=User::factory()->create(['is_active'=>true]);
        foreach ([[$this->tenantA,$this->admin],[$this->tenantA,$this->member]] as [$tenant,$user]) {
            DB::table('tenant_memberships')->insert(['tenant_id'=>$tenant->id,'user_id'=>$user->id,'status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        }
        $role=Role::query()->create(['name_en'=>'HTTP Access Admin','slug'=>'http-access-admin-'.bin2hex(random_bytes(3)),'scope'=>'tenant','tenant_id'=>$this->tenantA->id,'is_active'=>true]);
        foreach (['app.admin.access','platform.access.assignments.read','platform.access.assignments.manage','platform.access.overrides.manage','platform.access.audit.read'] as $slug) {
            $permission=Permission::query()->firstOrCreate(['slug'=>$slug,'tenant_id'=>$this->tenantA->id],['name_en'=>$slug,'scope'=>'tenant','is_active'=>true]);
            $role->permissions()->attach($permission->id,['assigned_at'=>now()]);
        }
        $this->admin->roles()->attach($role->id, ['assigned_at' => now(), 'assigned_by' => $this->admin->id]);
        DB::table('user_role_assignments')->insert([
            'tenant_id' => $this->tenantA->id, 'user_id' => $this->admin->id, 'role_id' => $role->id,
            'scope_type' => 'tenant', 'scope_id' => $this->tenantA->id, 'status' => 'active',
            'starts_at' => now(), 'assigned_by' => $this->admin->id,
            'reason' => 'Tenant access HTTP test administrator role',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Sanctum::actingAs($this->admin);
    }

    private function tenantHeaders(): array { return ['X-Tenant-ID'=>(string)$this->tenantA->id]; }

    #[Test]
    public function tenant_groups_cannot_inherit_privileged_or_scope_constrained_roles(): void
    {
        $group = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups', [
            'name' => 'Privileged Role Group', 'slug' => 'privileged-role-group',
        ])->assertCreated();
        $role = Role::query()->updateOrCreate(['slug' => 'tenant_admin'], [
            'name_en' => 'Tenant Administrator', 'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$group->json('data.id').'/roles', [
            'role_id' => $role->id, 'reason' => 'Must not inherit tenant administrator authority',
        ])->assertStatus(422);

        $this->assertDatabaseCount('tenant_group_role_assignments', 0);
    }

    #[Test]
    public function group_reads_and_writes_are_tenant_scoped_and_private(): void
    {
        $response=$this->withHeaders($this->tenantHeaders())->getJson('/api/admin/tenant-access/groups');
        $response->assertOk()->assertJsonPath('success',true);
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $created=$this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups',[
            'name'=>'Operations Group','slug'=>'operations-group','tenant_id'=>$this->tenantB->id,'created_by'=>$this->member->id,
        ]);
        $created->assertCreated()->assertJsonPath('data.tenant_id',$this->tenantA->id);
        $this->assertDatabaseHas('tenant_groups',['tenant_id'=>$this->tenantA->id,'slug'=>'operations-group']);
        $this->assertDatabaseMissing('tenant_groups',['tenant_id'=>$this->tenantB->id,'slug'=>'operations-group']);
    }

    #[Test]
    public function cross_tenant_group_identifier_is_not_disclosed(): void
    {
        $foreign=TenantGroup::query()->create(['tenant_id'=>$this->tenantB->id,'name'=>'Foreign','slug'=>'foreign-group','is_active'=>true]);
        $this->withHeaders($this->tenantHeaders())->getJson('/api/admin/tenant-access/groups/'.$foreign->id)->assertNotFound();
    }

    #[Test]
    public function role_detail_does_not_expose_permissions_owned_by_another_tenant(): void
    {
        $role = Role::query()->create([
            'name_en'=>'Tenant A Role','slug'=>'tenant-a-detail-role-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantA->id,'is_active'=>true,
        ]);
        $foreignPermission = Permission::query()->create([
            'name_en'=>'Tenant B Private Permission','slug'=>'tenant-b-private-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantB->id,'is_active'=>true,
        ]);
        $role->permissions()->attach($foreignPermission->id,['assigned_at'=>now()]);

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/roles/'.$role->id)
            ->assertOk()
            ->assertJsonMissing(['slug'=>$foreignPermission->slug]);
    }

    #[Test]
    public function direct_user_role_assignment_rejects_a_foreign_tenant_role(): void
    {
        $foreignRole=Role::query()->create(['name_en'=>'Foreign Role','slug'=>'foreign-role-'.bin2hex(random_bytes(3)),'scope'=>'tenant','tenant_id'=>$this->tenantB->id,'is_active'=>true]);
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles',[
            'role_id'=>$foreignRole->id,'reason'=>'Cross tenant role assignment must fail',
        ])->assertNotFound();
        $this->assertDatabaseMissing('user_role_assignments',['tenant_id'=>$this->tenantA->id,'user_id'=>$this->member->id,'role_id'=>$foreignRole->id]);
    }

    #[Test]
    public function tenant_admin_can_manage_group_members_roles_and_group_permissions_over_http(): void
    {
        $created = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups', [
            'name'=>'HTTP Managed Group','slug'=>'http-managed-group',
        ])->assertCreated();
        $groupId = (int) $created->json('data.id');

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/members', [
            'user_id'=>$this->member->id,
        ])->assertCreated();
        $this->assertDatabaseHas('tenant_group_memberships', [
            'tenant_id'=>$this->tenantA->id,'group_id'=>$groupId,'user_id'=>$this->member->id,'status'=>'active',
        ]);

        $permission = Permission::query()->create([
            'name_en'=>'HTTP Group Permission','slug'=>'http-group-permission-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantA->id,'is_active'=>true,
        ]);
        $role = Role::query()->updateOrCreate(['slug' => 'employee'], [
            'name_en' => 'Employee', 'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id,['assigned_at'=>now()]);

        $roleAssignment = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/roles', [
            'role_id'=>$role->id,'reason'=>'Grant a tenant role to the managed group',
        ])->assertCreated();
        $assignmentId = (int) $roleAssignment->json('data.id');

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/permissions', [
            'permission_id'=>$permission->id,'scope_type'=>'tenant','reason'=>'Grant a scoped permission to the group',
        ])->assertCreated();
        $this->assertDatabaseHas('scoped_permission_assignments', [
            'tenant_id'=>$this->tenantA->id,'subject_type'=>'group','subject_id'=>$groupId,'permission_id'=>$permission->id,
        ]);

        $this->withHeaders($this->tenantHeaders())->deleteJson('/api/admin/tenant-access/group-role-assignments/'.$assignmentId, [
            'reason'=>'Revoke the group role after the test',
        ])->assertOk();
        $this->assertDatabaseHas('tenant_group_role_assignments',['id'=>$assignmentId,'status'=>'revoked']);

        $this->withHeaders($this->tenantHeaders())->deleteJson('/api/admin/tenant-access/groups/'.$groupId.'/members/'.$this->member->id, [
            'reason'=>'Remove the member after the test',
        ])->assertOk();
        $this->assertDatabaseHas('tenant_group_memberships', [
            'tenant_id'=>$this->tenantA->id,'group_id'=>$groupId,'user_id'=>$this->member->id,'status'=>'revoked',
        ]);
    }

    #[Test]
    public function tenant_admin_can_assign_user_roles_and_permissions_and_apply_tenant_policies(): void
    {
        $permission = Permission::query()->create([
            'name_en'=>'HTTP User Permission','slug'=>'http.user.permission.view',
            'scope'=>'tenant','tenant_id'=>$this->tenantA->id,'is_active'=>true,
        ]);
        $role = Role::query()->create([
            'name_en'=>'HTTP User Role','slug'=>'http-user-role-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantA->id,'is_active'=>true,
        ]);
        $role->permissions()->attach($permission->id,['assigned_at'=>now()]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id'=>$role->id,'reason'=>'Assign the approved tenant role to this user',
        ])->assertCreated();
        $this->assertDatabaseHas('user_role_assignments', [
            'tenant_id'=>$this->tenantA->id,'user_id'=>$this->member->id,'role_id'=>$role->id,'status'=>'active',
        ]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/permissions', [
            'permission_id'=>$permission->id,'scope_type'=>'tenant','reason'=>'Grant a direct tenant permission',
        ])->assertCreated();
        $this->assertDatabaseHas('scoped_permission_assignments', [
            'tenant_id'=>$this->tenantA->id,'subject_type'=>'user','subject_id'=>$this->member->id,'permission_id'=>$permission->id,
        ]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/policies/roles', [
            'role_id'=>$role->id,'reason'=>'Tenant-wide role policies must be rejected',
        ])->assertStatus(405);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/policies/permissions', [
            'permission_id'=>$permission->id,'reason'=>'Apply the approved permission as tenant policy',
        ])->assertCreated();
        $this->assertDatabaseHas('tenant_policy_assignments', [
            'tenant_id'=>$this->tenantA->id,'assignment_type'=>'permission','permission_id'=>$permission->id,'status'=>'active',
        ]);
    }

    #[Test]
    public function tenant_access_routes_require_a_resolved_tenant_context(): void
    {
        $this->getJson('/api/admin/tenant-access/groups')->assertStatus(400);
    }

    #[Test]
    public function revoked_tenant_membership_is_denied_before_access_management(): void
    {
        $revoked = User::factory()->create(['is_active' => true]);
        DB::table('tenant_memberships')->insert(['tenant_id'=>$this->tenantA->id,'user_id'=>$revoked->id,'status'=>'revoked','created_at'=>now(),'updated_at'=>now()]);
        Sanctum::actingAs($revoked);
        $this->withHeaders($this->tenantHeaders())->getJson('/api/admin/tenant-access/groups')->assertForbidden();
    }

    #[Test]
    public function member_without_access_management_permission_is_denied(): void
    {
        Sanctum::actingAs($this->member);
        $this->withHeaders($this->tenantHeaders())->getJson('/api/admin/tenant-access/groups')->assertForbidden();
    }

    #[Test]
    public function user_outside_the_resolved_tenant_is_not_disclosed(): void
    {
        $foreign = User::factory()->create(['is_active' => true]);
        DB::table('tenant_memberships')->insert(['tenant_id'=>$this->tenantB->id,'user_id'=>$foreign->id,'status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $this->withHeaders($this->tenantHeaders())->getJson('/api/admin/tenant-access/users/'.$foreign->id)->assertNotFound();
    }

    #[Test]
    public function caller_cannot_supply_actor_or_tenant_authority_fields(): void
    {
        $response=$this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups',[
            'name'=>'Tamper Test','slug'=>'tamper-test','tenant_id'=>$this->tenantB->id,'actor_id'=>$this->member->id,
        ]);
        $response->assertCreated()->assertJsonPath('data.tenant_id',$this->tenantA->id);
        $this->assertDatabaseHas('tenant_groups',['tenant_id'=>$this->tenantA->id,'slug'=>'tamper-test','created_by'=>$this->admin->id]);
    }
    #[Test]
    public function role_and_permission_search_treat_like_wildcards_as_literal_characters(): void
    {
        foreach (['%', '_'] as $wildcard) {
            $encoded = rawurlencode($wildcard);
            $this->withHeaders($this->tenantHeaders())
                ->getJson('/api/admin/tenant-access/roles?search='.$encoded)
                ->assertOk()
                ->assertJsonCount(0, 'data.data');

            $this->withHeaders($this->tenantHeaders())
                ->getJson('/api/admin/tenant-access/permissions?search='.$encoded)
                ->assertOk()
                ->assertJsonCount(0, 'data.data');
        }
    }

    #[Test]
    public function role_assignments_reject_roles_containing_inactive_permissions(): void
    {
        $inactivePermission = Permission::query()->create([
            'name_en' => 'Inactive Tenant Permission',
            'slug' => 'inactive-tenant-permission-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => false,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Role With Inactive Permission',
            'slug' => 'inactive-permission-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($inactivePermission->id, ['assigned_at' => now()]);

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/roles/'.$role->id)
            ->assertOk()
            ->assertJsonMissing(['slug' => $inactivePermission->slug]);
        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/roles?search='.rawurlencode('Role With Inactive Permission'))
            ->assertOk()
            ->assertJsonPath('data.data.0.permissions_count', 0);

        $this->withHeaders($this->tenantHeaders())
            ->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
                'role_id' => $role->id,
                'reason' => 'Reject inactive permission role',
            ])
            ->assertUnprocessable();

        $group = $this->withHeaders($this->tenantHeaders())
            ->postJson('/api/admin/tenant-access/groups', [
                'name' => 'Inactive Permission Test Group',
                'slug' => 'inactive-permission-test-group',
            ])
            ->assertCreated();
        $groupId = (int) $group->json('data.id');

        $this->withHeaders($this->tenantHeaders())
            ->postJson('/api/admin/tenant-access/groups/'.$groupId.'/roles', [
                'role_id' => $role->id,
                'reason' => 'Reject inactive permission role',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('user_role_assignments', [
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->member->id,
            'role_id' => $role->id,
        ]);
        $this->assertDatabaseMissing('tenant_group_role_assignments', [
            'tenant_id' => $this->tenantA->id,
            'group_id' => $groupId,
            'role_id' => $role->id,
        ]);
    }

    #[Test]
    public function user_assignments_include_effective_direct_group_and_read_only_policy_permissions(): void
    {
        $group = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups', [
            'name' => 'Inherited Access Group',
            'slug' => 'inherited-access-group',
        ])->assertCreated();
        $groupId = (int) $group->json('data.id');

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/members', [
            'user_id' => $this->member->id,
        ])->assertCreated();

        $permission = Permission::query()->create([
            'name_en' => 'Inherited Assignment Permission',
            'slug' => 'inherited.assignment.view',
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $role = Role::query()->updateOrCreate(['slug' => 'employee'], [
            'name_en' => 'Employee',
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id,
            'reason' => 'Direct user role for assignment summary',
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/roles', [
            'role_id' => $role->id,
            'reason' => 'Inherited group role for assignment summary',
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/permissions', [
            'permission_id' => $permission->id,
            'scope_type' => 'tenant',
            'reason' => 'Direct user permission for assignment summary',
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/permissions', [
            'permission_id' => $permission->id,
            'scope_type' => 'tenant',
            'reason' => 'Inherited group permission for assignment summary',
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/policies/permissions', [
            'permission_id' => $permission->id,
            'reason' => 'Tenant policy permission for assignment summary',
        ])->assertCreated();

        $response = $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/users/'.$this->member->id.'/assignments')
            ->assertOk();

        $response->assertJsonFragment(['source_type' => 'user', 'role_id' => $role->id]);
        $response->assertJsonFragment(['source_type' => 'group', 'role_id' => $role->id]);
        $response->assertJsonFragment(['source_type' => 'role', 'role_id' => $role->id, 'permission_id' => $permission->id]);
        $response->assertJsonFragment(['source_type' => 'user', 'permission_id' => $permission->id]);
        $response->assertJsonFragment(['source_type' => 'group', 'permission_id' => $permission->id]);
        $response->assertJsonFragment(['source_type' => 'tenant_policy', 'permission_id' => $permission->id]);

        $legacyPermission = Permission::query()->create([
            'name_en' => 'Legacy Direct Tenant Permission',
            'slug' => 'legacy-direct-tenant-permission-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $legacyPermission->users()->attach($this->member->id, [
            'assigned_at' => now(),
            'assigned_by' => $this->admin->id,
        ]);
        $legacyResponse = $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/users/'.$this->member->id.'/assignments')
            ->assertOk();
        // Legacy direct pivots remain for history but are not effective tenant assignments.
        $legacyResponse->assertJsonMissing([
            'permission_id' => $legacyPermission->id,
        ]);
        $response->assertJsonFragment(['id' => $groupId, 'slug' => 'inherited-access-group']);
    }

    #[Test]
    public function user_assignments_exclude_expired_and_revoked_inherited_roles(): void
    {
        $group = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups', [
            'name' => 'Expired Assignment Group',
            'slug' => 'expired-assignment-group',
        ])->assertCreated();
        $groupId = (int) $group->json('data.id');
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/members', [
            'user_id' => $this->member->id,
        ])->assertCreated();

        $role = Role::query()->updateOrCreate(['slug' => 'employee'], [
            'name_en' => 'Employee',
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/roles', [
            'role_id' => $role->id,
            'reason' => 'Role is immediately expired for the response filter',
            'starts_at' => now()->subDay()->toISOString(),
            'ends_at' => now()->subSecond()->toISOString(),
        ])->assertCreated();

        $response = $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/users/'.$this->member->id.'/assignments')
            ->assertOk();
        $response->assertJsonMissing(['role_id' => $role->id]);
    }


    #[Test]
    public function tenant_user_search_matches_persisted_amharic_and_english_name_fields_without_leaking_other_tenants(): void
    {
        // Keep the baseline tenant users deterministic so Faker cannot create
        // a legitimate earlier match for one of the search terms below.
        $this->admin->forceFill([
            'first_name_am' => 'ሙከራአስተዳዳሪ',
            'father_name_am' => 'ቋሚ',
            'grandfather_name_am' => 'ልዩ',
            'first_name_en' => 'FixtureAdmin',
            'father_name_en' => 'ReservedAdmin',
            'grandfather_name_en' => 'BaselineAdmin',
        ])->save();
        $this->member->forceFill([
            'first_name_am' => 'የአባልሙከራ',
            'father_name_am' => 'የአባልቋሚ',
            'grandfather_name_am' => 'የአባልልዩ',
            'first_name_en' => 'FixtureMember',
            'father_name_en' => 'ReservedMember',
            'grandfather_name_en' => 'BaselineMember',
        ])->save();

        $searchable = User::factory()->create([
            'is_active' => true,
            'first_name_am' => 'ሚካኤል',
            'father_name_am' => 'ዳካ',
            'grandfather_name_am' => 'ገብረ',
            'first_name_en' => 'Michael',
            'father_name_en' => 'Daka',
            'grandfather_name_en' => 'Gebre',
            'email' => 'michael.daka@example.test',
        ]);
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $searchable->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $foreign = User::factory()->create([
            'is_active' => true,
            'first_name_am' => 'ሚካኤል',
            'first_name_en' => 'Michael',
        ]);
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $this->tenantB->id,
            'user_id' => $foreign->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (['ሚካኤል', 'ዳካ', 'ገብረ', 'Michael', 'Daka', 'Gebre', 'michael.daka@example.test'] as $term) {
            $response = $this->withHeaders($this->tenantHeaders())
                ->getJson('/api/admin/tenant-access/users?search='.rawurlencode($term))
                ->assertOk()
                ->assertJsonCount(1, 'data.data')
                ->assertJsonPath('data.data.0.id', $searchable->id);

            $response->assertJsonMissing(['id' => $foreign->id]);
        }
    }

    #[Test]
    public function group_detail_and_active_member_counts_exclude_suspended_revoked_and_inactive_tenant_users(): void
    {
        $group = TenantGroup::query()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Membership Visibility Group',
            'slug' => 'membership-visibility-group',
            'is_active' => true,
        ]);

        $suspended = User::factory()->create(['is_active' => true]);
        $revoked = User::factory()->create(['is_active' => true]);
        $inactive = User::factory()->create(['is_active' => false]);

        foreach ([$suspended, $revoked, $inactive] as $user) {
            DB::table('tenant_memberships')->insert([
                'tenant_id' => $this->tenantA->id,
                'user_id' => $user->id,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('tenant_memberships')->where('tenant_id', $this->tenantA->id)
            ->where('user_id', $suspended->id)->update(['status' => 'suspended']);
        DB::table('tenant_memberships')->where('tenant_id', $this->tenantA->id)
            ->where('user_id', $revoked->id)->update(['status' => 'revoked']);

        foreach ([$this->member, $suspended, $revoked, $inactive] as $user) {
            DB::table('tenant_group_memberships')->insert([
                'tenant_id' => $this->tenantA->id,
                'group_id' => $group->id,
                'user_id' => $user->id,
                'status' => 'active',
                'joined_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $detail = $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/groups/'.$group->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.members')
            ->assertJsonPath('data.members.0.id', $this->member->id);

        foreach ([$suspended, $revoked, $inactive] as $excludedUser) {
            $detail->assertJsonMissing(['id' => $excludedUser->id]);
        }

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/groups')
            ->assertOk()
            ->assertJsonPath('data.data.0.active_memberships_count', 1);
    }



    #[Test]
    public function all_tenant_assignment_kinds_can_be_revoked_without_deleting_history_and_are_auditable(): void
    {
        $role = Role::query()->updateOrCreate(['slug' => 'employee'], [
            'name_en' => 'Employee', 'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $permission = Permission::query()->create([
            'name_en' => 'Lifecycle Revocation Permission',
            'slug' => 'lifecycle.permission.view',
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $group = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups', [
            'name' => 'Lifecycle Revocation Group',
            'slug' => 'lifecycle-revocation-group',
        ])->assertCreated();
        $groupId = (int) $group->json('data.id');
        $groupMember = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/members', [
            'user_id' => $this->member->id,
            'reason' => 'Add group member for revocation audit',
        ])->assertCreated();
        $groupRole = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/roles', [
            'role_id' => $role->id,
            'reason' => 'Grant group role for revocation audit',
        ])->assertCreated();

        $userRole = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id,
            'reason' => 'Grant direct role for revocation test',
        ])->assertCreated();
        $userPermission = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/permissions', [
            'permission_id' => $permission->id,
            'scope_type' => 'tenant',
            'reason' => 'Grant direct permission for revocation test',
        ])->assertCreated();
        $groupPermission = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/permissions', [
            'permission_id' => $permission->id,
            'scope_type' => 'tenant',
            'reason' => 'Grant group permission for revocation test',
        ])->assertCreated();
        $policyPermission = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/policies/permissions', [
            'permission_id' => $permission->id,
            'reason' => 'Grant policy permission for revocation test',
        ])->assertCreated();

        $revocations = [
            ['/api/admin/tenant-access/groups/'.$groupId.'/members/'.$this->member->id, 'group_member'],
            ['/api/admin/tenant-access/group-role-assignments/'.$groupRole->json('data.id'), 'group_role'],
            ['/api/admin/tenant-access/user-role-assignments/'.$userRole->json('data.id'), 'user_role'],
            ['/api/admin/tenant-access/scoped-permission-assignments/'.$userPermission->json('data.id'), 'scoped_permission'],
            ['/api/admin/tenant-access/scoped-permission-assignments/'.$groupPermission->json('data.id'), 'scoped_permission'],
            ['/api/admin/tenant-access/tenant-policy-assignments/'.$policyPermission->json('data.id'), 'tenant_policy'],
        ];

        foreach ($revocations as [$url]) {
            $this->withHeaders($this->tenantHeaders())->deleteJson($url, [
                'reason' => 'Revoked by lifecycle acceptance test',
            ])->assertOk()->assertJsonPath('data.status', 'revoked');
        }

        foreach ([
            ['tenant_group_memberships', $groupMember->json('data.id')],
            ['tenant_group_role_assignments', $groupRole->json('data.id')],
            ['user_role_assignments', $userRole->json('data.id')],
            ['scoped_permission_assignments', $userPermission->json('data.id')],
            ['scoped_permission_assignments', $groupPermission->json('data.id')],
            ['tenant_policy_assignments', $policyPermission->json('data.id')],
        ] as [$table, $id]) {
            $this->assertDatabaseHas($table, [
                'id' => $id,
                'tenant_id' => $this->tenantA->id,
                'status' => 'revoked',
                'revoked_by' => $this->admin->id,
                'revocation_reason' => 'Revoked by lifecycle acceptance test',
            ]);
        }

        $foreignUser = User::factory()->create(['is_active' => true]);
        $foreignUser->tenants()->attach($this->tenantB->id, ['status' => 'active', 'joined_at' => now()]);
        $foreignRole = Role::query()->create([
            'name_en' => 'Foreign Audit Role',
            'slug' => 'foreign-audit-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantB->id,
            'is_active' => true,
        ]);
        $foreignUser->roles()->attach($foreignRole->id, ['assigned_at' => now()->subDay(), 'assigned_by' => $this->admin->id]);
        DB::table('user_role_assignments')->insert([
            'tenant_id' => $this->tenantB->id, 'user_id' => $foreignUser->id, 'role_id' => $foreignRole->id,
            'scope_type' => 'tenant', 'scope_id' => $this->tenantB->id, 'status' => 'revoked',
            'starts_at' => now()->subDay(), 'assigned_by' => $this->admin->id,
            'reason' => 'Foreign tenant audit fixture', 'revoked_at' => now(),
            'revoked_by' => $this->admin->id, 'revocation_reason' => 'Foreign tenant audit fixture',
            'created_at' => now()->subDay(), 'updated_at' => now(),
        ]);

        $history = $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/audit-history?status=revoked&per_page=100')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(6, 'data.data');

        $history->assertJsonFragment(['assignment_type' => 'group_membership']);
        $history->assertJsonFragment(['assignment_type' => 'group_role']);
        $history->assertJsonFragment(['assignment_type' => 'user_role']);
        $history->assertJsonFragment(['assignment_type' => 'scoped_permission']);
        $history->assertJsonFragment(['assignment_type' => 'tenant_policy_permission']);
        $history->assertJsonMissing(['role_id' => $foreignRole->id]);
        self::assertStringContainsString('private', (string) $history->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', (string) $history->headers->get('Cache-Control'));
    }

    #[Test]
    public function tenant_access_audit_history_requires_the_dedicated_audit_permission(): void
    {
        $assignment = DB::table('user_role_assignments')
            ->where('tenant_id', $this->tenantA->id)
            ->where('user_id', $this->admin->id)
            ->where('status', 'active')
            ->where('starts_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->first();
        self::assertNotNull($assignment, 'The administrator must have an active direct tenant-role assignment.');
        $role = Role::query()->where('tenant_id', $this->tenantA->id)->findOrFail($assignment->role_id);
        $permission = Permission::query()->where('tenant_id', $this->tenantA->id)
            ->where('slug', 'platform.access.audit.read')->firstOrFail();
        $role->permissions()->detach($permission->id);

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/audit-history')
            ->assertForbidden();
    }



    #[Test]
    public function duplicate_active_assignments_return_conflict_and_expired_assignments_can_be_replaced(): void
    {
        $role = Role::query()->updateOrCreate(['slug' => 'employee'], [
            'name_en' => 'Employee', 'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $permission = Permission::query()->create([
            'name_en' => 'Duplicate Guard Permission',
            'slug' => 'duplicate-guard.view',
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $group = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups', [
            'name' => 'Duplicate Guard Group',
            'slug' => 'duplicate-guard-group',
        ])->assertCreated();
        $groupId = (int) $group->json('data.id');

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/members', [
            'user_id' => $this->member->id,
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/members', [
            'user_id' => $this->member->id,
        ])->assertStatus(409);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id,
            'reason' => 'First direct role assignment',
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id,
            'reason' => 'Duplicate direct role assignment',
        ])->assertStatus(409);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/roles', [
            'role_id' => $role->id,
            'reason' => 'First group role assignment',
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/roles', [
            'role_id' => $role->id,
            'reason' => 'Duplicate group role assignment',
        ])->assertStatus(409);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/permissions', [
            'permission_id' => $permission->id,
            'reason' => 'First direct permission assignment',
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/permissions', [
            'permission_id' => $permission->id,
            'reason' => 'Duplicate direct permission assignment',
        ])->assertStatus(409);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/permissions', [
            'permission_id' => $permission->id,
            'reason' => 'First group permission assignment',
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/permissions', [
            'permission_id' => $permission->id,
            'reason' => 'Duplicate group permission assignment',
        ])->assertStatus(409);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/policies/permissions', [
            'permission_id' => $permission->id,
            'reason' => 'First tenant policy permission',
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/policies/permissions', [
            'permission_id' => $permission->id,
            'reason' => 'Duplicate tenant policy permission',
        ])->assertStatus(409);

        $expiringRole = Role::query()->create([
            'name_en' => 'Expired Replacement Role',
            'slug' => 'expired-replacement-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $elapsed = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $expiringRole->id,
            'reason' => 'Create elapsed role assignment history',
            'starts_at' => now()->subDay()->toISOString(),
            'ends_at' => now()->subSecond()->toISOString(),
        ])->assertCreated();
        $replacement = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $expiringRole->id,
            'reason' => 'Replace elapsed role assignment',
        ])->assertCreated();

        $this->assertDatabaseHas('user_role_assignments', [
            'id' => $elapsed->json('data.id'),
            'status' => 'expired',
        ]);
        self::assertSame('active', $replacement->json('data.status'));
    }



    #[Test]
    public function tenant_ledger_authorization_stops_grants_after_role_or_permission_deactivation(): void
    {
        $permission = Permission::query()->create([
            'name_en' => 'Lifecycle Effective Permission',
            'slug' => 'lifecycle-effective-permission-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            // Shared catalogue permissions are tenant-effective only through a tenant-owned role grant.
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Lifecycle Effective Role',
            'slug' => 'lifecycle-effective-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id,
            'reason' => 'Grant tenant role for lifecycle resolution test',
        ])->assertCreated();

        app(TenantContextService::class)->setTenantById((int) $this->tenantA->id);
        $authorization = app(AuthorizationService::class);
        $this->assertTrue($authorization->hasPermission($permission->slug, $this->member, $this->tenantA->id));

        $permission->update(['is_active' => false]);
        $this->assertFalse($authorization->hasPermission($permission->slug, $this->member, $this->tenantA->id));

        $permission->update(['is_active' => true]);
        $this->assertTrue($authorization->hasPermission($permission->slug, $this->member, $this->tenantA->id));

        $role->update(['is_active' => false]);
        $this->assertFalse($authorization->hasPermission($permission->slug, $this->member, $this->tenantA->id));
    }



    #[Test]
    public function tenant_access_rejects_direct_self_role_and_permission_grants(): void
    {
        $role = Role::query()->create([
            'name_en' => 'Self Grant Role', 'slug' => 'self-grant-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->admin->id.'/roles', [
            'role_id' => $role->id, 'reason' => 'Attempt direct self-role grant',
        ])->assertUnprocessable();

        $permission = Permission::query()->create([
            'name_en' => 'Self Grant Permission', 'slug' => 'self.grant.permission.view',
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->admin->id.'/permissions', [
            'permission_id' => $permission->id, 'reason' => 'Attempt direct self-permission grant',
        ])->assertUnprocessable();
    }

    #[Test]
    public function tenant_access_rejects_group_based_self_escalation(): void
    {
        $group = TenantGroup::query()->create([
            'tenant_id' => $this->tenantA->id, 'name' => 'Admin Group',
            'slug' => 'admin-group-'.bin2hex(random_bytes(3)), 'is_active' => true,
        ]);
        DB::table('tenant_group_memberships')->insert([
            'tenant_id' => $this->tenantA->id, 'group_id' => $group->id, 'user_id' => $this->admin->id,
            'status' => 'active', 'assigned_at' => now(), 'valid_from' => now(),
            'reason' => 'Test actor group membership', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $role = Role::query()->create([
            'name_en' => 'Group Escalation Role', 'slug' => 'group-escalation-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$group->id.'/roles', [
            'role_id' => $role->id, 'reason' => 'Attempt group-based self escalation',
        ])->assertForbidden();
    }

    #[Test]
    public function tenant_wide_policies_reject_write_permissions(): void
    {
        $permission = Permission::query()->create([
            'name_en' => 'Sensitive Write Permission', 'slug' => 'finance.transaction.approve',
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/policies/permissions', [
            'permission_id' => $permission->id, 'reason' => 'Attempt broad tenant write policy',
        ])->assertUnprocessable();
    }

    #[Test]
    public function department_head_role_requires_a_department_scope(): void
    {
        $role = Role::query()->create([
            'name_en' => 'Department Head', 'slug' => 'department_head',
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id, 'reason' => 'Assign department head without scope',
        ])->assertUnprocessable();

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id, 'reason' => 'Assign department head with an unregistered scope', 'department_id' => 10,
        ])->assertUnprocessable();
        $this->assertDatabaseMissing('user_role_assignments', [
            'tenant_id' => $this->tenantA->id, 'user_id' => $this->member->id, 'role_id' => $role->id,
        ]);

        $departmentId = DB::table('organization_units')->insertGetId([
            'tenant_id' => $this->tenantA->id, 'parent_id' => null,
            'code' => 'AUTH-DEPT-'.bin2hex(random_bytes(3)), 'unit_type' => 'department',
            'name_en' => 'Authorization Department', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $assigned = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id, 'reason' => 'Assign department head to registered department',
            'department_id' => $departmentId,
        ])->assertCreated();
        $this->assertDatabaseHas('user_role_assignments', [
            'id' => $assigned->json('data.id'), 'tenant_id' => $this->tenantA->id,
            'user_id' => $this->member->id, 'role_id' => $role->id,
            'scope_type' => 'department', 'scope_id' => $departmentId, 'department_id' => $departmentId,
            'status' => 'active',
        ]);
        app(TenantContextService::class)->setTenantById((int) $this->tenantA->id);
        $this->assertTrue(app(AuthorizationService::class)->hasRole('department_head', $this->member, $this->tenantA->id));
    }



    #[Test]
    public function cfo_assignment_is_bound_to_an_active_legal_entity_in_the_same_tenant(): void
    {
        $entityId = DB::table('legal_entities')->insertGetId([
            'tenant_id' => $this->tenantA->id, 'code' => 'AUTH-CFO-'.bin2hex(random_bytes(3)),
            'name_en' => 'Authorization CFO Entity', 'base_currency' => 'ETB', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $role = Role::query()->create([
            'name_en' => 'Chief Financial Officer', 'slug' => 'cfo',
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $assigned = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id, 'reason' => 'Assign CFO to approved legal entity',
            'financial_entity_id' => $entityId,
        ])->assertCreated();

        $this->assertDatabaseHas('user_role_assignments', [
            'id' => $assigned->json('data.id'), 'scope_type' => 'financial_entity',
            'financial_entity_id' => $entityId, 'tenant_id' => $this->tenantA->id,
        ]);
        $this->withHeaders($this->tenantHeaders())->getJson('/api/admin/tenant-access/users/'.$this->member->id.'/assignments')
            ->assertOk()->assertJsonFragment(['slug' => 'cfo']);
    }

    #[Test]
    public function committee_chair_assignment_requires_a_live_tenant_committee_and_mandate(): void
    {
        $bodyId = DB::table('governance_bodies')->insertGetId([
            'tenant_id' => $this->tenantA->id, 'code' => 'AUTH-COM-'.bin2hex(random_bytes(3)),
            'body_type' => 'committee', 'name_en' => 'Authorization Committee',
            'is_active' => true, 'effective_from' => now()->toDateString(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $role = Role::query()->create([
            'name_en' => 'Committee Chair', 'slug' => 'committee_chair',
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $assigned = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id, 'reason' => 'Assign chair within approved committee mandate',
            'committee_id' => $bodyId,
            'mandate' => [
                'authority' => 'Committee charter authority',
                'starts_at' => now()->subDay()->toIso8601String(),
                'ends_at' => now()->addYear()->toIso8601String(),
            ],
        ])->assertCreated();

        $this->assertDatabaseHas('user_role_assignments', [
            'id' => $assigned->json('data.id'), 'scope_type' => 'committee',
            'committee_id' => $bodyId, 'tenant_id' => $this->tenantA->id,
        ]);
        $this->withHeaders($this->tenantHeaders())->getJson('/api/admin/tenant-access/users/'.$this->member->id.'/assignments')
            ->assertOk()->assertJsonFragment(['slug' => 'committee_chair']);
    }

    #[Test]
    public function tenant_bound_application_role_is_resolved_through_its_scope_ledger(): void
    {
        $applicationId = DB::table('platform_applications')->insertGetId([
            'slug' => 'finance', 'name_en' => 'Finance', 'domain' => 'finance.auth.test',
            'is_active' => true, 'is_frontend_ready' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $entityId = DB::table('legal_entities')->insertGetId([
            'tenant_id' => $this->tenantA->id, 'code' => 'AUTH-FIN-'.bin2hex(random_bytes(3)),
            'name_en' => 'Finance Scope Entity', 'base_currency' => 'ETB', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $permission = Permission::query()->create([
            'name_en' => 'Finance Application Access', 'slug' => 'app.finance.access',
            'scope' => 'application', 'application_id' => $applicationId, 'is_active' => true,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Finance Manager', 'slug' => 'finance_manager',
            'scope' => 'application', 'tenant_id' => $this->tenantA->id,
            'application_id' => $applicationId, 'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id, 'reason' => 'Assign finance role to active legal entity',
            'financial_entity_id' => $entityId,
        ])->assertCreated();

        $this->app->make(TenantContextService::class)->setTenantById($this->tenantA->id);
        $authorization = $this->app->make(AuthorizationService::class);
        self::assertTrue($authorization->hasRole('finance_manager', $this->member, $this->tenantA->id, 'finance'));
        self::assertTrue($authorization->hasPermission('app.finance.access', $this->member, $this->tenantA->id, 'finance'));
    }


}
