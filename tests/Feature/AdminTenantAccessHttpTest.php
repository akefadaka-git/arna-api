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
    public function direct_user_role_assignment_rejects_a_foreign_tenant_role(): void
    {
        $foreignRole=Role::query()->create(['name_en'=>'Foreign Role','slug'=>'foreign-role-'.bin2hex(random_bytes(3)),'scope'=>'tenant','tenant_id'=>$this->tenantB->id,'is_active'=>true]);
        $this->withHeaders($this->tenantHeaders())->postJson('/api/admin/tenant-access/users/'.$this->member->id.'/roles',[
            'role_id'=>$foreignRole->id,'reason'=>'Cross tenant role assignment must fail',
        ])->assertNotFound();
        $this->assertDatabaseMissing('tenant_user_role_assignments',['tenant_id'=>$this->tenantA->id,'user_id'=>$this->member->id,'role_id'=>$foreignRole->id]);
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
}
