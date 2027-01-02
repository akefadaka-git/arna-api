<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroup;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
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
        $this->admin->roles()->attach($role->id,['assigned_at'=>now(),'assigned_by'=>$this->admin->id]);
        Sanctum::actingAs($this->admin);
    }

    private function tenantHeaders(): array { return ['X-Tenant-ID'=>(string)$this->tenantA->id]; }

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
        $this->assertDatabaseMissing('tenant_user_role_assignments',['tenant_id'=>$this->tenantA->id,'user_id'=>$this->member->id,'role_id'=>$foreignRole->id]);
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
        $role = Role::query()->create([
            'name_en'=>'HTTP Tenant Role','slug'=>'http-tenant-role-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantA->id,'is_active'=>true,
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
            'name_en'=>'HTTP User Permission','slug'=>'http-user-permission-'.bin2hex(random_bytes(3)),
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
        $this->assertDatabaseHas('tenant_user_role_assignments', [
            'tenant_id'=>$this->tenantA->id,'user_id'=>$this->member->id,'role_id'=>$role->id,'status'=>'active',
        ]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/permissions', [
            'permission_id'=>$permission->id,'scope_type'=>'tenant','reason'=>'Grant a direct tenant permission',
        ])->assertCreated();
        $this->assertDatabaseHas('scoped_permission_assignments', [
            'tenant_id'=>$this->tenantA->id,'subject_type'=>'user','subject_id'=>$this->member->id,'permission_id'=>$permission->id,
        ]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/policies/roles', [
            'role_id'=>$role->id,'reason'=>'Apply the approved role as tenant policy',
        ])->assertCreated();
        $this->assertDatabaseHas('tenant_policy_assignments', [
            'tenant_id'=>$this->tenantA->id,'assignment_type'=>'role','role_id'=>$role->id,'status'=>'active',
        ]);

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

        $this->assertDatabaseMissing('tenant_user_role_assignments', [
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
    public function user_assignments_include_effective_direct_group_and_tenant_policy_roles_and_permissions(): void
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
            'slug' => 'inherited-assignment-permission-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Inherited Assignment Role',
            'slug' => 'inherited-assignment-role-'.bin2hex(random_bytes(3)),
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
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/policies/roles', [
            'role_id' => $role->id,
            'reason' => 'Tenant policy role for assignment summary',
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
        $response->assertJsonFragment(['source_type' => 'tenant_policy', 'role_id' => $role->id]);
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
        $legacyResponse->assertJsonFragment([
            'source_type' => 'legacy_user',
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

        $role = Role::query()->create([
            'name_en' => 'Expired Inherited Role',
            'slug' => 'expired-inherited-role-'.bin2hex(random_bytes(3)),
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

        // Use a per-test marker so unrelated seeded users or Faker output
        // cannot become accidental matches for these search assertions.
        $searchMarker = bin2hex(random_bytes(6));
        $searchable = User::factory()->create([
            'is_active' => true,
            'first_name_am' => 'ሚካኤል'.$searchMarker,
            'father_name_am' => 'ዳካ'.$searchMarker,
            'grandfather_name_am' => 'ገብረ'.$searchMarker,
            'first_name_en' => 'Michael'.$searchMarker,
            'father_name_en' => 'Daka'.$searchMarker,
            'grandfather_name_en' => 'Gebre'.$searchMarker,
            'email' => 'michael.daka.'.$searchMarker.'@example.test',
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
            'first_name_am' => 'ሚካኤል'.$searchMarker,
            'first_name_en' => 'Michael'.$searchMarker,
        ]);
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $this->tenantB->id,
            'user_id' => $foreign->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([
            'ሚካኤል'.$searchMarker,
            'ዳካ'.$searchMarker,
            'ገብረ'.$searchMarker,
            'Michael'.$searchMarker,
            'Daka'.$searchMarker,
            'Gebre'.$searchMarker,
            'michael.daka.'.$searchMarker.'@example.test',
        ] as $term) {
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
    public function read_only_administrator_can_read_but_cannot_mutate_any_tenant_access_assignments(): void
    {
        $readOnlyRole = Role::query()->create([
            'name_en' => 'HTTP Read Only Admin',
            'slug' => 'http-read-only-admin-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);

        foreach (['app.admin.access', 'platform.access.assignments.read'] as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug, 'tenant_id' => $this->tenantA->id],
                ['name_en' => $slug, 'scope' => 'tenant', 'is_active' => true],
            );
            $readOnlyRole->permissions()->attach($permission->id, ['assigned_at' => now()]);
        }

        $this->admin->roles()->detach();
        $this->admin->roles()->attach($readOnlyRole->id, [
            'assigned_at' => now(),
            'assigned_by' => $this->admin->id,
        ]);

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/groups')
            ->assertOk();

        $this->withHeaders($this->tenantHeaders())
            ->postJson('/api/admin/tenant-access/groups', [
                'name' => 'Read Only Must Not Create',
                'slug' => 'read-only-must-not-create',
            ])
            ->assertForbidden();

        $group = TenantGroup::query()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Read Only Membership Target',
            'slug' => 'read-only-membership-target',
            'is_active' => true,
        ]);

        $this->withHeaders($this->tenantHeaders())
            ->postJson('/api/admin/tenant-access/groups/'.$group->id.'/members', [
                'user_id' => $this->member->id,
            ])
            ->assertForbidden();

        $this->withHeaders($this->tenantHeaders())
            ->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
                'role_id' => 1,
            ])
            ->assertForbidden();

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/users/'.$this->member->id.'/assignments')
            ->assertForbidden();
    }

    #[Test]
    public function app_admin_access_without_assignment_read_permission_cannot_read_groups(): void
    {
        $appOnlyRole = Role::query()->create([
            'name_en' => 'HTTP App Admin Only',
            'slug' => 'http-app-admin-only-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'app.admin.access', 'tenant_id' => $this->tenantA->id],
            ['name_en' => 'app.admin.access', 'scope' => 'tenant', 'is_active' => true],
        );
        $appOnlyRole->permissions()->attach($permission->id, ['assigned_at' => now()]);
        $this->admin->roles()->detach();
        $this->admin->roles()->attach($appOnlyRole->id, [
            'assigned_at' => now(),
            'assigned_by' => $this->admin->id,
        ]);

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/groups')
            ->assertForbidden();
    }

    #[Test]
    public function inactive_account_is_denied_before_tenant_access_management(): void
    {
        $this->admin->forceFill(['is_active' => false])->save();

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/groups')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'AUTH_ACCOUNT_INACTIVE');
    }

    #[Test]
    public function active_account_without_active_tenant_membership_is_denied(): void
    {
        $outside = User::factory()->create(['is_active' => true]);
        $role = $this->admin->roles()->firstOrFail();
        $outside->roles()->attach($role->id, [
            'assigned_at' => now(),
            'assigned_by' => $this->admin->id,
        ]);
        Sanctum::actingAs($outside);

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/groups')
            ->assertForbidden();
    }


    #[Test]
    public function effective_assignments_exclude_soft_deleted_groups_and_foreign_tenant_roles(): void
    {
        $permission = Permission::query()->create([
            'name_en' => 'Tenant A Effective Permission',
            'slug' => 'tenant-a-effective-permission-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);

        $foreignRole = Role::query()->create([
            'name_en' => 'Tenant B Foreign Role',
            'slug' => 'tenant-b-foreign-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantB->id,
            'is_active' => true,
        ]);
        $foreignRole->permissions()->attach($permission->id, ['assigned_at' => now()]);

        DB::table('tenant_user_role_assignments')->insert([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->member->id,
            'role_id' => $foreignRole->id,
            'status' => 'active',
            'assigned_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $deletedGroup = TenantGroup::query()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Deleted Effective Group',
            'slug' => 'deleted-effective-group',
            'is_active' => true,
        ]);
        DB::table('tenant_group_memberships')->insert([
            'tenant_id' => $this->tenantA->id,
            'group_id' => $deletedGroup->id,
            'user_id' => $this->member->id,
            'status' => 'active',
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tenant_group_role_assignments')->insert([
            'tenant_id' => $this->tenantA->id,
            'group_id' => $deletedGroup->id,
            'role_id' => $this->admin->roles()->firstOrFail()->id,
            'status' => 'active',
            'assigned_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $deletedGroup->delete();

        $response = $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/users/'.$this->member->id.'/assignments')
            ->assertOk();

        $response->assertJsonMissing(['role_id' => $foreignRole->id]);
        $response->assertJsonMissing(['permission_id' => $permission->id]);
        $response->assertJsonMissing(['slug' => 'deleted-effective-group']);
    }



    #[Test]
    public function tenant_admin_can_inspect_effective_access_with_permission_provenance(): void
    {
        $permission = Permission::query()->create([
            'name_en'=>'HTTP Effective Permission','slug'=>'http-effective-permission-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantA->id,'is_active'=>true,
        ]);
        $role = Role::query()->create([
            'name_en'=>'HTTP Effective Role','slug'=>'http-effective-role-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantA->id,'is_active'=>true,
        ]);
        $role->permissions()->attach($permission->id,['assigned_at'=>now()]);
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id'=>$role->id,'reason'=>'Assign role for effective access inspection',
        ])->assertCreated();

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/users/'.$this->member->id.'/effective-access')
            ->assertOk()
            ->assertJsonPath('data.scope.tenant_id', $this->tenantA->id)
            ->assertJsonPath('data.effective_permissions.0.slug', $permission->slug)
            ->assertJsonPath('data.effective_permissions.0.sources.0.source_type', 'role')
            ->assertJsonPath('data.role_assignments.0.role.slug', $role->slug);
    }

    #[Test]
    public function tenant_admin_can_suspend_reactivate_and_revoke_membership_with_reason(): void
    {
        $base = '/api/admin/tenant-access/users/'.$this->member->id.'/membership';

        $this->withHeaders($this->tenantHeaders())->postJson($base.'/suspend', [
            'reason'=>'Temporary access suspension',
        ])->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id'=>$this->tenantA->id,'user_id'=>$this->member->id,'status'=>'suspended',
        ]);

        $this->withHeaders($this->tenantHeaders())->postJson($base.'/reactivate', [
            'reason'=>'Suspension review completed',
        ])->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id'=>$this->tenantA->id,'user_id'=>$this->member->id,'status'=>'active',
        ]);

        $this->withHeaders($this->tenantHeaders())->postJson($base.'/revoke', [
            'reason'=>'Membership ended by tenant authority',
        ])->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id'=>$this->tenantA->id,'user_id'=>$this->member->id,'status'=>'revoked',
        ]);
    }

    #[Test]
    public function membership_lifecycle_requires_a_reason_and_does_not_reactivate_revoked_members(): void
    {
        $base = '/api/admin/tenant-access/users/'.$this->member->id.'/membership';
        $this->withHeaders($this->tenantHeaders())->postJson($base.'/suspend', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);

        $this->withHeaders($this->tenantHeaders())->postJson($base.'/revoke', [
            'reason'=>'Membership ended',
        ])->assertOk();

        $this->withHeaders($this->tenantHeaders())->postJson($base.'/reactivate', [
            'reason'=>'Invalid resurrection attempt',
        ])->assertServerError();

        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id'=>$this->tenantA->id,'user_id'=>$this->member->id,'status'=>'revoked',
        ]);
    }


    #[Test]
    public function tenant_admin_can_replace_a_tenant_roles_permission_set_and_audit_the_change(): void
    {
        $application = PlatformApplication::factory()->create(['is_active' => true]);
        $applicationPermission = Permission::query()->create([
            'name_en'=>'Preserved Application Entry Permission',
            'slug'=>'preserved-application-entry-'.bin2hex(random_bytes(3)),
            'scope'=>'application',
            'tenant_id'=>null,
            'application_id'=>$application->id,
            'is_active'=>true,
        ]);
        $oldPermission = Permission::query()->create([
            'name_en'=>'Old Role Permission','slug'=>'old-role-permission-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantA->id,'is_active'=>true,
        ]);
        $newPermission = Permission::query()->create([
            'name_en'=>'New Role Permission','slug'=>'new-role-permission-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantA->id,'is_active'=>true,
        ]);
        $role = Role::query()->create([
            'name_en'=>'Editable Tenant Role','slug'=>'editable-tenant-role-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantA->id,'is_active'=>true,
        ]);
        $role->permissions()->attach($oldPermission->id,['assigned_at'=>now()]);
        $role->permissions()->attach($applicationPermission->id,['assigned_at'=>now()]);

        $this->withHeaders($this->tenantHeaders())
            ->putJson('/api/admin/tenant-access/roles/'.$role->id.'/permissions', [
                'permission_ids'=>[$newPermission->id],
                'reason'=>'Align role permissions with the approved tenant scope',
            ])
            ->assertOk()
            ->assertJsonPath('data.permissions.0.id', $newPermission->id)
            ->assertJsonMissing(['slug'=>$oldPermission->slug]);

        $this->assertDatabaseMissing('role_has_permissions', [
            'role_id'=>$role->id,'permission_id'=>$oldPermission->id,
        ]);
        $this->assertDatabaseHas('role_has_permissions', [
            'role_id'=>$role->id,'permission_id'=>$newPermission->id,
        ]);
        $this->assertDatabaseHas('role_has_permissions', [
            'role_id'=>$role->id,'permission_id'=>$applicationPermission->id,
        ]);
        $this->assertDatabaseHas('security_events', [
            'event_type'=>'tenant.role.permissions_changed',
            'tenant_id'=>$this->tenantA->id,
            'user_id'=>$this->admin->id,
        ]);
    }

    #[Test]
    public function tenant_role_permission_editor_rejects_foreign_tenant_permissions_without_mutation(): void
    {
        $existing = Permission::query()->create([
            'name_en'=>'Existing Tenant Permission','slug'=>'existing-tenant-permission-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantA->id,'is_active'=>true,
        ]);
        $foreign = Permission::query()->create([
            'name_en'=>'Foreign Tenant Permission','slug'=>'foreign-tenant-permission-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantB->id,'is_active'=>true,
        ]);
        $role = Role::query()->create([
            'name_en'=>'Tenant Role Boundary','slug'=>'tenant-role-boundary-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantA->id,'is_active'=>true,
        ]);
        $role->permissions()->attach($existing->id,['assigned_at'=>now()]);

        $this->withHeaders($this->tenantHeaders())
            ->putJson('/api/admin/tenant-access/roles/'.$role->id.'/permissions', [
                'permission_ids'=>[$foreign->id],
                'reason'=>'Attempt cross-tenant permission assignment',
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('role_has_permissions', [
            'role_id'=>$role->id,'permission_id'=>$existing->id,
        ]);
        $this->assertDatabaseMissing('role_has_permissions', [
            'role_id'=>$role->id,'permission_id'=>$foreign->id,
        ]);
    }


    #[Test]
    public function suspended_and_revoked_members_remain_visible_for_lifecycle_management_but_have_no_effective_access(): void
    {
        $base = '/api/admin/tenant-access/users/'.$this->member->id.'/membership';
        $this->withHeaders($this->tenantHeaders())->postJson($base.'/suspend', [
            'reason'=>'Temporary suspension for access review',
        ])->assertOk();

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/memberships?status=suspended')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $this->member->id)
            ->assertJsonPath('data.data.0.membership_status', 'suspended');

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/users/'.$this->member->id.'/effective-access')
            ->assertOk()
            ->assertJsonPath('data.membership_status', 'suspended')
            ->assertJsonPath('data.effective_permissions', []);
    }


    #[Test]
    public function tenant_admin_can_revoke_individual_direct_user_role_and_permission_assignments_with_audit(): void
    {
        $permission = Permission::query()->create([
            'name_en'=>'Revocable Direct Permission','slug'=>'revocable-direct-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantA->id,'is_active'=>true,
        ]);
        $role = Role::query()->create([
            'name_en'=>'Revocable Direct Role','slug'=>'revocable-role-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantA->id,'is_active'=>true,
        ]);
        $role->permissions()->attach($permission->id,['assigned_at'=>now()]);

        $roleAssignment = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id'=>$role->id,'reason'=>'Grant direct role for revocation test',
        ])->assertCreated();
        $roleAssignmentId = (int) $roleAssignment->json('data.id');

        $permissionAssignment = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/permissions', [
            'permission_id'=>$permission->id,'scope_type'=>'tenant','reason'=>'Grant direct permission for revocation test',
        ])->assertCreated();
        $permissionAssignmentId = (int) $permissionAssignment->json('data.id');

        $this->withHeaders($this->tenantHeaders())->getJson('/api/admin/tenant-access/users/'.$this->member->id.'/effective-access')
            ->assertOk()
            ->assertJsonFragment(['source_type'=>'user','assignment_id'=>$roleAssignmentId])
            ->assertJsonFragment(['source_type'=>'user','assignment_id'=>$permissionAssignmentId]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/role-assignments/'.$roleAssignmentId.'/revoke', [
            'reason'=>'Remove direct role after access review',
        ])->assertOk();
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/permission-assignments/'.$permissionAssignmentId.'/revoke', [
            'reason'=>'Remove direct permission after access review',
        ])->assertOk();

        $this->assertDatabaseHas('tenant_user_role_assignments', [
            'id'=>$roleAssignmentId,'tenant_id'=>$this->tenantA->id,'user_id'=>$this->member->id,
            'status'=>'revoked','revoked_by'=>$this->admin->id,'reason'=>'Remove direct role after access review',
        ]);
        $this->assertDatabaseHas('scoped_permission_assignments', [
            'id'=>$permissionAssignmentId,'tenant_id'=>$this->tenantA->id,'subject_type'=>'user',
            'subject_id'=>$this->member->id,'status'=>'revoked','revoked_by'=>$this->admin->id,
            'reason'=>'Remove direct permission after access review',
        ]);
        $this->assertDatabaseHas('security_events',['event_type'=>'tenant.user_role_assignment.revoked','tenant_id'=>$this->tenantA->id]);
        $this->assertDatabaseHas('security_events',['event_type'=>'tenant.user_permission_assignment.revoked','tenant_id'=>$this->tenantA->id]);
    }

    #[Test]
    public function tenant_admin_can_create_and_update_tenant_role_metadata_without_creating_permission_slugs(): void
    {
        $created = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/roles', [
            'name_en'=>'Regional Auditor','name_am'=>'የክልል ኦዲተር',
            'slug'=>'regional-auditor-'.bin2hex(random_bytes(3)),
            'description_en'=>'Reviews tenant-scoped activity.',
            'reason'=>'Create a tenant-specific auditor role',
        ])->assertCreated();
        $roleId = (int) $created->json('data.id');
        $this->assertDatabaseHas('roles', [
            'id'=>$roleId,'tenant_id'=>$this->tenantA->id,'scope'=>'tenant',
            'name_en'=>'Regional Auditor','name_am'=>'የክልል ኦዲተር',
        ]);

        $this->withHeaders($this->tenantHeaders())->patchJson('/api/admin/tenant-access/roles/'.$roleId, [
            'name_en'=>'Senior Regional Auditor',
            'description_en'=>'Reviews and reports tenant-scoped activity.',
            'reason'=>'Update the role title and description',
        ])->assertOk()->assertJsonPath('data.name_en','Senior Regional Auditor');

        $this->assertDatabaseHas('roles',['id'=>$roleId,'name_en'=>'Senior Regional Auditor']);
        $this->assertDatabaseHas('security_events',['event_type'=>'tenant.role.created','tenant_id'=>$this->tenantA->id]);
        $this->assertDatabaseHas('security_events',['event_type'=>'tenant.role.metadata_updated','tenant_id'=>$this->tenantA->id]);
    }

    #[Test]
    public function direct_assignment_revocation_cannot_target_another_tenant_or_another_user(): void
    {
        $foreignUser = User::factory()->create(['is_active'=>true]);
        DB::table('tenant_memberships')->insert([
            'tenant_id'=>$this->tenantB->id,'user_id'=>$foreignUser->id,'status'=>'active',
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $role = Role::query()->create([
            'name_en'=>'Foreign Assignment Role','slug'=>'foreign-assignment-role-'.bin2hex(random_bytes(3)),
            'scope'=>'tenant','tenant_id'=>$this->tenantB->id,'is_active'=>true,
        ]);
        $foreignAssignment = DB::table('tenant_user_role_assignments')->insertGetId([
            'tenant_id'=>$this->tenantB->id,'user_id'=>$foreignUser->id,'role_id'=>$role->id,
            'status'=>'active','assigned_by'=>$this->admin->id,'created_at'=>now(),'updated_at'=>now(),
        ]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/role-assignments/'.$foreignAssignment.'/revoke', [
            'reason'=>'Must not revoke another tenant assignment',
        ])->assertNotFound();
        $this->assertDatabaseHas('tenant_user_role_assignments',['id'=>$foreignAssignment,'status'=>'active']);
    }

}
