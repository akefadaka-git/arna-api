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
use MaaleArna\Arna\Core\Security\Models\SecurityEvent;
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
        foreach (['app.admin.access','platform.access.assignments.read','platform.access.assignments.manage','platform.access.overrides.manage','platform.access.audit.read','platform.access.memberships.read','platform.access.memberships.manage'] as $slug) {
            $permission=Permission::query()->firstOrCreate(['slug'=>$slug,'tenant_id'=>$this->tenantA->id],['name_en'=>$slug,'scope'=>'tenant','is_active'=>true]);
            $role->permissions()->attach($permission->id,['assigned_at'=>now()]);
        }
        $this->admin->roles()->attach($role->id,['assigned_at'=>now(),'assigned_by'=>$this->admin->id]);
        Sanctum::actingAs($this->admin);
    }

    private function tenantHeaders(): array
    {
        return ['X-Tenant-ID' => (string) $this->tenantA->id];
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

        $revokedRole = Role::query()->create([
            'name_en' => 'Revoked Inherited Role',
            'slug' => 'revoked-inherited-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $revoked = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/roles', [
            'role_id' => $revokedRole->id,
            'reason' => 'Role is revoked before the response is read',
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())
            ->deleteJson('/api/admin/tenant-access/group-role-assignments/'.$revoked->json('data.id'), [
                'reason' => 'Acceptance test revocation',
            ])->assertOk();

        $response = $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/users/'.$this->member->id.'/assignments')
            ->assertOk();
        $response->assertJsonMissing(['role_id' => $role->id]);
        $response->assertJsonMissing(['role_id' => $revokedRole->id]);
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
    public function tenant_policy_assignments_are_unique_for_role_and_permission_targets(): void
    {
        $role = Role::query()->create([
            'name_en' => 'Unique Policy Role',
            'slug' => 'unique-policy-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $permission = Permission::query()->create([
            'name_en' => 'Unique Policy Permission',
            'slug' => 'unique-policy-permission-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);

        foreach ([1, 2] as $_) {
            $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/policies/roles', [
                'role_id' => $role->id,
                'reason' => 'Idempotent role policy assignment',
            ])->assertCreated();
            $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/policies/permissions', [
                'permission_id' => $permission->id,
                'reason' => 'Idempotent permission policy assignment',
            ])->assertCreated();
        }

        $this->assertDatabaseCount('tenant_policy_assignments', 2);
        $this->assertDatabaseHas('tenant_policy_assignments', [
            'tenant_id' => $this->tenantA->id,
            'assignment_type' => 'role',
            'target_id' => $role->id,
        ]);
        $this->assertDatabaseHas('tenant_policy_assignments', [
            'tenant_id' => $this->tenantA->id,
            'assignment_type' => 'permission',
            'target_id' => $permission->id,
        ]);
    }

    #[Test]
    public function tenant_role_assignment_rejects_global_permissions(): void
    {
        $globalPermission = Permission::query()->create([
            'name_en' => 'Global Permission Must Not Enter Tenant Role',
            'slug' => 'global-permission-'.bin2hex(random_bytes(3)),
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Role With Global Permission',
            'slug' => 'role-with-global-permission-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($globalPermission->id, ['assigned_at' => now()]);

        $this->withHeaders($this->tenantHeaders())
            ->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
                'role_id' => $role->id,
                'reason' => 'Global permissions are not valid tenant role permissions',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('tenant_user_role_assignments', [
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->member->id,
            'role_id' => $role->id,
        ]);
    }


    #[Test]
    public function assignment_revocations_are_audited_and_do_not_delete_history(): void
    {
        $group = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups', [
            'name' => 'Revocation Audit Group',
            'slug' => 'revocation-audit-group',
        ])->assertCreated();
        $groupId = (int) $group->json('data.id');

        $permission = Permission::query()->create([
            'name_en' => 'Revocation Audit Permission',
            'slug' => 'revocation-audit-permission-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Revocation Audit Role',
            'slug' => 'revocation-audit-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/permissions', [
            'permission_id' => $permission->id,
            'reason' => 'Grant group permission before revocation',
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())->deleteJson('/api/admin/tenant-access/groups/'.$groupId.'/permissions/'.$permission->id, [
            'reason' => 'Revoke group permission',
        ])->assertOk();

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id,
            'reason' => 'Grant direct role before revocation',
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())->deleteJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles/'.$role->id, [
            'reason' => 'Revoke direct role',
        ])->assertOk();

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/permissions', [
            'permission_id' => $permission->id,
            'reason' => 'Grant direct permission before revocation',
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())->deleteJson('/api/admin/tenant-access/users/'.$this->member->id.'/permissions/'.$permission->id, [
            'reason' => 'Revoke direct permission',
        ])->assertOk();

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/policies/roles', [
            'role_id' => $role->id,
            'reason' => 'Add role to tenant policy',
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())->deleteJson('/api/admin/tenant-access/policies/roles/'.$role->id, [
            'reason' => 'Remove role from tenant policy',
        ])->assertOk();

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/policies/permissions', [
            'permission_id' => $permission->id,
            'reason' => 'Add permission to tenant policy',
        ])->assertCreated();
        $this->withHeaders($this->tenantHeaders())->deleteJson('/api/admin/tenant-access/policies/permissions/'.$permission->id, [
            'reason' => 'Remove permission from tenant policy',
        ])->assertOk();

        $this->assertDatabaseHas('scoped_permission_assignments', [
            'tenant_id' => $this->tenantA->id,
            'subject_type' => 'group',
            'subject_id' => $groupId,
            'permission_id' => $permission->id,
            'status' => 'revoked',
        ]);
        $this->assertDatabaseHas('tenant_user_role_assignments', [
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->member->id,
            'role_id' => $role->id,
            'status' => 'revoked',
        ]);
        $this->assertDatabaseHas('tenant_policy_assignments', [
            'tenant_id' => $this->tenantA->id,
            'assignment_type' => 'role',
            'target_id' => $role->id,
            'status' => 'revoked',
        ]);
        $this->assertDatabaseHas('security_events', [
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->admin->id,
            'event_type' => 'tenant.access.permission.revoked',
        ]);
        $this->withHeaders($this->tenantHeaders())->getJson('/api/admin/tenant-access/audit')
            ->assertOk()
            ->assertJsonFragment(['event_type' => 'tenant.access.permission.revoked']);
    }

    #[Test]
    public function database_rejects_group_membership_across_tenant_boundaries(): void
    {
        $group = \MaaleArna\Arna\Core\Tenancy\Models\TenantGroup::query()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Tenant A Boundary Group',
            'slug' => 'tenant-a-boundary-group',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $foreignUser = User::factory()->create(['is_active' => true]);
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $this->tenantB->id,
            'user_id' => $foreignUser->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('tenant_group_memberships')->insert([
            'tenant_id' => $this->tenantA->id,
            'group_id' => $group->id,
            'user_id' => $foreignUser->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    #[Test]
    public function canonical_shared_tenant_permissions_can_be_assigned_to_tenant_roles(): void
    {
        $sharedPermission = Permission::query()->create([
            'name_en' => 'Shared Tenant Catalogue Permission',
            'slug' => 'shared-tenant-catalogue-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Shared Catalogue Role',
            'slug' => 'shared-catalogue-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($sharedPermission->id, ['assigned_at' => now()]);

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/roles/'.$role->id)
            ->assertOk()
            ->assertJsonFragment(['slug' => $sharedPermission->slug]);

        $this->withHeaders($this->tenantHeaders())
            ->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
                'role_id' => $role->id,
                'reason' => 'Shared catalogue permissions remain valid inside this tenant role',
            ])->assertCreated();

        $this->withHeaders($this->tenantHeaders())
            ->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/permissions', [
                'permission_id' => $sharedPermission->id,
                'reason' => 'Assign canonical shared tenant permission',
            ])->assertCreated();
    }

    #[Test]
    public function access_mutation_rolls_back_when_security_event_persistence_fails(): void
    {
        SecurityEvent::creating(static function (SecurityEvent $event): void {
            if ($event->event_type === 'tenant.access.group.created') {
                throw new \RuntimeException('Simulated security event persistence failure.');
            }
        });

        $response = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups', [
            'name' => 'Must Roll Back',
            'slug' => 'must-roll-back',
        ]);

        $response->assertServerError();
        $this->assertDatabaseMissing('tenant_groups', [
            'tenant_id' => $this->tenantA->id,
            'slug' => 'must-roll-back',
        ]);
    }

    #[Test]
    public function tenant_access_assignments_are_effective_in_authorization_and_invalidate_cached_denials(): void
    {
        $context = app(TenantContextService::class);
        $authorization = app(\MaaleArna\Arna\Core\Authorization\Services\AuthorizationService::class);
        $hasPermission = function (string $slug) use ($context, $authorization): bool {
            $context->setTenantById($this->tenantA->id);
            return $authorization->hasPermission($slug, $this->member, $this->tenantA->id);
        };
        $hasRole = function (string $slug) use ($context, $authorization): bool {
            $context->setTenantById($this->tenantA->id);
            return $authorization->hasRole($slug, $this->member, $this->tenantA->id);
        };

        $rolePermission = Permission::query()->create([
            'name_en' => 'Assigned Role Permission', 'slug' => 'assigned-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Assigned Tenant Role', 'slug' => 'assigned-tenant-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $role->permissions()->attach($rolePermission->id, ['assigned_at' => now()]);
        self::assertFalse($hasPermission($rolePermission->slug));
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id,
            'reason' => 'Grant direct role for authorization cache invalidation test',
        ])->assertCreated();
        self::assertTrue($hasPermission($rolePermission->slug));
        self::assertTrue($hasRole($role->slug));

        $directPermission = Permission::query()->create([
            'name_en' => 'Direct Assignment Permission', 'slug' => 'direct-assignment-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        self::assertFalse($hasPermission($directPermission->slug));
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/permissions', [
            'permission_id' => $directPermission->id,
            'reason' => 'Grant direct permission for authorization cache invalidation test',
        ])->assertCreated();
        self::assertTrue($hasPermission($directPermission->slug));

        $group = $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups', [
            'name' => 'Authorization Group', 'slug' => 'authorization-group',
        ])->assertCreated();
        $groupId = (int) $group->json('data.id');
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/members', [
            'user_id' => $this->member->id,
        ])->assertCreated();

        $groupPermission = Permission::query()->create([
            'name_en' => 'Group Assignment Permission', 'slug' => 'group-assignment-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        self::assertFalse($hasPermission($groupPermission->slug));
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/permissions', [
            'permission_id' => $groupPermission->id,
        ])->assertCreated();
        self::assertTrue($hasPermission($groupPermission->slug));

        $groupRolePermission = Permission::query()->create([
            'name_en' => 'Group Role Permission', 'slug' => 'group-role-assignment-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $groupRole = Role::query()->create([
            'name_en' => 'Group Assigned Role', 'slug' => 'group-assigned-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $groupRole->permissions()->attach($groupRolePermission->id, ['assigned_at' => now()]);
        self::assertFalse($hasPermission($groupRolePermission->slug));
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/groups/'.$groupId.'/roles', [
            'role_id' => $groupRole->id,
        ])->assertCreated();
        self::assertTrue($hasPermission($groupRolePermission->slug));
        self::assertTrue($hasRole($groupRole->slug));

        $policyRolePermission = Permission::query()->create([
            'name_en' => 'Policy Role Permission', 'slug' => 'policy-role-assignment-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $policyRole = Role::query()->create([
            'name_en' => 'Policy Assigned Role', 'slug' => 'policy-assigned-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        $policyRole->permissions()->attach($policyRolePermission->id, ['assigned_at' => now()]);
        self::assertFalse($hasPermission($policyRolePermission->slug));
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/policies/roles', [
            'role_id' => $policyRole->id,
        ])->assertCreated();
        self::assertTrue($hasPermission($policyRolePermission->slug));
        self::assertTrue($hasRole($policyRole->slug));

        $policyPermission = Permission::query()->create([
            'name_en' => 'Policy Direct Permission', 'slug' => 'policy-direct-assignment-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant', 'tenant_id' => $this->tenantA->id, 'is_active' => true,
        ]);
        self::assertFalse($hasPermission($policyPermission->slug));
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/policies/permissions', [
            'permission_id' => $policyPermission->id,
        ])->assertCreated();
        self::assertTrue($hasPermission($policyPermission->slug));
    }

    #[Test]
    public function tenant_membership_lifecycle_is_admin_managed_and_audited(): void
    {
        $this->withHeaders($this->tenantHeaders())->getJson('/api/admin/tenant-access/memberships?status=active')
            ->assertOk()
            ->assertJsonFragment(['user_id' => $this->member->id, 'status' => 'active']);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/memberships/'.$this->member->id.'/suspend', [
            'reason' => 'Temporary access suspension pending review',
        ])->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id' => $this->tenantA->id, 'user_id' => $this->member->id, 'status' => 'suspended',
        ]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/memberships/'.$this->member->id.'/reactivate', [
            'reason' => 'Review completed and access restored',
        ])->assertOk()->assertJsonPath('data.status', 'active');

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/memberships/'.$this->member->id.'/revoke', [
            'reason' => 'Membership terminated by authorized tenant administrator',
        ])->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->assertDatabaseHas('security_events', [
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->admin->id,
            'event_type' => 'tenant.membership.status_changed',
        ]);
        $this->withHeaders($this->tenantHeaders())->getJson('/api/admin/tenant-access/audit')
            ->assertOk()
            ->assertJsonFragment(['event_type' => 'tenant.membership.status_changed']);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/memberships/'.$this->admin->id.'/revoke', [
            'reason' => 'Self revocation must be blocked',
        ])->assertUnprocessable();
    }

    #[Test]
    public function tenant_membership_admin_cannot_change_a_foreign_tenant_membership(): void
    {
        $foreign = User::factory()->create(['is_active' => true]);
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $this->tenantB->id,
            'user_id' => $foreign->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withHeaders($this->tenantHeaders())
            ->postJson('/api/admin/tenant-access/memberships/'.$foreign->id.'/revoke', [
                'reason' => 'Cross-tenant access must not be possible',
            ])->assertNotFound();

        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id' => $this->tenantB->id,
            'user_id' => $foreign->id,
            'status' => 'active',
        ]);
    }

    #[Test]
    public function direct_role_revocation_cannot_remove_the_last_active_tenant_administrator(): void
    {
        $tenantAdminRole = Role::query()->create([
            'name_en' => 'Tenant Administrator',
            'slug' => 'tenant_admin',
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $tenantAdminRole->id,
        ])->assertUnprocessable();

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $tenantAdminRole->id,
            'reason' => 'Assign the only tenant administrator role for guard coverage',
        ])->assertCreated();

        $this->withHeaders($this->tenantHeaders())->deleteJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles/'.$tenantAdminRole->id, [
            'reason' => 'Attempt to revoke the last active tenant administrator role',
        ])->assertConflict();

        $this->assertDatabaseHas('tenant_user_role_assignments', [
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->member->id,
            'role_id' => $tenantAdminRole->id,
            'status' => 'active',
        ]);
    }

    #[Test]
    public function membership_reads_and_direct_assignment_writes_require_their_specific_permissions(): void
    {
        $limitedRole = Role::query()->create([
            'name_en' => 'Limited Tenant Admin Surface',
            'slug' => 'limited-tenant-admin-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $adminSurface = Permission::query()->firstOrCreate(
            ['slug' => 'app.admin.access', 'tenant_id' => $this->tenantA->id],
            ['name_en' => 'Admin surface', 'scope' => 'tenant', 'is_active' => true],
        );
        $limitedRole->permissions()->attach($adminSurface->id, ['assigned_at' => now()]);
        $this->member->roles()->attach($limitedRole->id, ['assigned_at' => now(), 'assigned_by' => $this->admin->id]);

        $targetRole = Role::query()->create([
            'name_en' => 'Protected Assignment Target',
            'slug' => 'protected-assignment-target-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->member);
        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/memberships/'.$this->member->id)
            ->assertForbidden();

        $this->withHeaders($this->tenantHeaders())
            ->postJson('/api/admin/tenant-access/users/'.$this->admin->id.'/roles', [
                'role_id' => $targetRole->id,
                'reason' => 'A limited administrator must not grant roles',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('tenant_user_role_assignments', [
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->admin->id,
            'role_id' => $targetRole->id,
        ]);
    }

    #[Test]
    public function tenant_membership_detail_is_scoped_and_access_audit_can_be_filtered_by_target_member(): void
    {
        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/memberships/'.$this->member->id)
            ->assertOk()
            ->assertJsonPath('data.tenant_id', $this->tenantA->id)
            ->assertJsonPath('data.user_id', $this->member->id)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.email', $this->member->email);

        $foreign = User::factory()->create(['is_active' => true]);
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $this->tenantB->id,
            'user_id' => $foreign->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/memberships/'.$foreign->id)
            ->assertNotFound();

        $role = Role::query()->create([
            'name_en' => 'Audited Member Role',
            'slug' => 'audited-member-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id,
            'reason' => 'Grant member role for target-filter audit coverage',
        ])->assertCreated();

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->admin->id.'/roles', [
            'role_id' => $role->id,
            'reason' => 'Grant actor role for target-filter audit exclusion',
        ])->assertCreated();

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/admin/tenant-access/audit?user_id='.$this->member->id)
            ->assertOk()
            ->assertJsonFragment(['event_type' => 'tenant.access.user.role_assigned'])
            ->assertJsonFragment(['target_user_id' => $this->member->id])
            ->assertJsonMissing(['target_user_id' => $this->admin->id]);
    }

    #[Test]
    public function tenant_admin_cannot_suspend_or_revoke_the_last_active_tenant_admin(): void
    {
        $tenantAdmin = Role::query()->create([
            'name_en' => 'Tenant Administrator',
            'slug' => 'tenant_admin',
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $this->member->roles()->attach($tenantAdmin->id, ['assigned_at' => now(), 'assigned_by' => $this->admin->id]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/memberships/'.$this->member->id.'/suspend', [
            'reason' => 'Last administrator protection test',
        ])->assertConflict();

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/memberships/'.$this->member->id.'/revoke', [
            'reason' => 'Last administrator protection test',
        ])->assertConflict();

        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id' => $this->tenantA->id, 'user_id' => $this->member->id, 'status' => 'active',
        ]);

        app(TenantContextService::class)->setTenantById($this->tenantA->id);
        try {
            app(\MaaleArna\Arna\Core\Tenancy\Services\TenantMembershipService::class)
                ->suspend($this->tenantA->id, $this->member->id, $this->admin, 'Atomic last administrator guard');
            self::fail('The service-level last-admin guard must reject a direct transition.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('last active tenant administrator', $exception->getMessage());
        }
    }

    #[Test]
    public function role_permission_changes_invalidate_caches_for_tenant_access_assignments(): void
    {
        $context = app(TenantContextService::class);
        $authorization = app(\MaaleArna\Arna\Core\Authorization\Services\AuthorizationService::class);
        $permission = Permission::query()->create([
            'name_en' => 'Mutable Role Permission',
            'slug' => 'mutable-role-permission-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Mutable Assigned Role',
            'slug' => 'mutable-assigned-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);
        $hasPermission = function () use ($context, $authorization, $permission): bool {
            $context->setTenantById($this->tenantA->id);
            return $authorization->hasPermission($permission->slug, $this->member, $this->tenantA->id);
        };

        self::assertFalse($hasPermission());
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id,
            'reason' => 'Grant direct role for cache clearing verification',
        ])->assertCreated();

        self::assertTrue($hasPermission());
        $role->syncPermissions([]);
        self::assertFalse($hasPermission());
    }

    #[Test]
    public function temporal_access_grants_expire_without_waiting_for_the_full_permission_cache_ttl(): void
    {
        $context = app(TenantContextService::class);
        $authorization = app(\MaaleArna\Arna\Core\Authorization\Services\AuthorizationService::class);
        $base = \Illuminate\Support\Carbon::parse('2026-12-21 12:00:00');
        \Illuminate\Support\Carbon::setTestNow($base);

        try {
            $permission = Permission::query()->create([
                'name_en' => 'Time Bound Permission',
                'slug' => 'time-bound-permission-'.bin2hex(random_bytes(3)),
                'scope' => 'tenant',
                'tenant_id' => $this->tenantA->id,
                'is_active' => true,
            ]);

            $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/permissions', [
                'permission_id' => $permission->id,
                'ends_at' => $base->copy()->addMinute()->toIso8601String(),
                'reason' => 'Time-bound access acceptance test',
            ])->assertCreated();

            $context->setTenantById($this->tenantA->id);
            self::assertTrue($authorization->hasPermission($permission->slug, $this->member, $this->tenantA->id));

            \Illuminate\Support\Carbon::setTestNow($base->copy()->addSeconds(61));
            $context->setTenantById($this->tenantA->id);
            self::assertFalse($authorization->hasPermission($permission->slug, $this->member, $this->tenantA->id));
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    #[Test]
    public function tenant_role_assignment_cannot_delegate_application_or_platform_scope_permissions(): void
    {
        $applicationPermission = Permission::query()->create([
            'name_en' => 'Application Admin Permission',
            'slug' => 'application-admin-permission-'.bin2hex(random_bytes(3)),
            'scope' => 'application',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Protected Tenant Role',
            'slug' => 'protected-tenant-role-'.bin2hex(random_bytes(3)),
            'scope' => 'tenant',
            'tenant_id' => $this->tenantA->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($applicationPermission->id, ['assigned_at' => now()]);

        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles', [
            'role_id' => $role->id,
            'reason' => 'Application-scoped authority requires separate owner-controlled assignment',
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('tenant_user_role_assignments', [
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->member->id,
            'role_id' => $role->id,
        ]);
    }
}
