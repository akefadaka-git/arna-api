<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\UserRoleAssignment;
use MaaleArna\Arna\Core\Authorization\Services\RoleAssignmentLifecycleService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class RoleAssignmentLifecycleServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_assignment_writes_pivot_and_scope_record_atomically_and_idempotently(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create([
            'slug' => 'lifecycle-test-role',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $service = app(RoleAssignmentLifecycleService::class);
        $attributes = [
            'scope_type' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'status' => 'active',
            'reason' => 'Lifecycle service contract test.',
        ];

        $first = $service->assign($user, $role, $attributes, $user);
        $second = $service->assign($user, $role, $attributes, $user);

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseHas('user_has_roles', [
            'user_id' => $user->id,
            'role_id' => $role->id,
            'revoked_at' => null,
        ]);
        $this->assertDatabaseHas('user_role_assignments', [
            'id' => $first->id,
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_type' => 'platform',
            'status' => 'active',
            'revoked_at' => null,
        ]);
        $this->assertSame(1, UserRoleAssignment::query()
            ->where('user_id', $user->id)->where('role_id', $role->id)->count());
    }

    public function test_suspended_platform_admin_can_be_assigned_before_application_scope_is_configured(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create([
            'slug' => 'platform_admin',
            'scope' => 'application',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);

        $assignment = app(RoleAssignmentLifecycleService::class)->assign($user, $role, [
            'scope_type' => 'application',
            'tenant_id' => null,
            'application_id' => null,
            'status' => 'suspended',
            'reason' => 'Application scope is not configured yet.',
        ], $user);

        $this->assertDatabaseHas('user_role_assignments', [
            'id' => $assignment->id,
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_type' => 'application',
            'application_id' => null,
            'status' => 'suspended',
        ]);
    }

    public function test_revocation_updates_scope_record_and_canonical_pivot_together(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create([
            'slug' => 'lifecycle-revoke-role',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $service = app(RoleAssignmentLifecycleService::class);
        $assignment = $service->assign($user, $role, [
            'scope_type' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'status' => 'active',
            'reason' => 'Initial grant.',
        ], $user);

        $service->revoke($assignment, $user, 'Lifecycle revocation test.');

        $this->assertDatabaseHas('user_role_assignments', [
            'id' => $assignment->id,
            'status' => 'revoked',
            'revoked_by' => $user->id,
        ]);
        $this->assertDatabaseHas('user_has_roles', [
            'user_id' => $user->id,
            'role_id' => $role->id,
            'revoked_by' => $user->id,
        ]);
    }

    public function test_department_assignment_rejects_an_organization_unit_owned_by_another_tenant(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create([
            'slug' => 'manager',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'application_id' => null,
            'is_active' => true,
        ]);
        $foreignUnitId = DB::table('organization_units')->insertGetId([
            'tenant_id' => $otherTenant->id,
            'parent_id' => null,
            'legal_entity_id' => null,
            'code' => 'FOREIGN-DEPT-' . $otherTenant->id,
            'unit_type' => 'department',
            'name_am' => null,
            'name_en' => 'Foreign department',
            'status' => 'active',
            'lifecycle_reason' => 'Cross-tenant assignment regression.',
            'created_by' => $user->id,
            'updated_by' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            app(RoleAssignmentLifecycleService::class)->assign($user, $role, [
                'scope_type' => 'department',
                'tenant_id' => $tenant->id,
                'application_id' => null,
                'department_id' => $foreignUnitId,
                'status' => 'active',
                'reason' => 'Must reject cross-tenant department.',
            ], $user);
            $this->fail('Cross-tenant department assignment was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $this->assertDatabaseMissing('user_has_roles', [
            'user_id' => $user->id,
            'role_id' => $role->id,
        ]);
        $this->assertDatabaseMissing('user_role_assignments', [
            'user_id' => $user->id,
            'role_id' => $role->id,
        ]);
    }

    public function test_role_tenant_must_match_assignment_tenant(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create([
            'slug' => 'tenant-bound-role',
            'scope' => 'tenant',
            'tenant_id' => $otherTenant->id,
            'application_id' => null,
            'is_active' => true,
        ]);

        try {
            app(RoleAssignmentLifecycleService::class)->assign($user, $role, [
                'scope_type' => 'tenant',
                'tenant_id' => $tenant->id,
                'application_id' => null,
                'status' => 'active',
                'reason' => 'Must reject mismatched role tenant.',
            ], $user);
            $this->fail('Cross-tenant role assignment was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
    }

    public function test_all_eight_scope_dimensions_accept_local_records_and_reject_foreign_tenant_records(): void
    {
        $dimensions = ['department_id'=>'department','financial_entity_id'=>'financial_entity',
            'financial_account_id'=>'financial_account','financial_period_id'=>'financial_period',
            'hr_unit_id'=>'hr_unit','governance_body_id'=>'governance_body',
            'position_id'=>'position','committee_id'=>'committee'];
        foreach ($dimensions as $column=>$kind) {
            $tenant=Tenant::factory()->create(['is_active'=>true]);
            $foreign=Tenant::factory()->create(['is_active'=>true]);
            $actor=User::factory()->create(['is_active'=>true]);
            $role=Role::factory()->create(['slug'=>'scope-matrix-'.$kind,'scope'=>'tenant',
                'tenant_id'=>$tenant->id,'application_id'=>null,'is_active'=>true]);
            $valid=$this->scopeFixture($kind,$tenant->id,$actor->id,'valid-'.$kind);
            $attrs=['scope_type'=>'tenant','tenant_id'=>$tenant->id,'application_id'=>null,
                $column=>$valid['id'],'status'=>'active'];
            if(isset($valid['financial_entity_id'])) $attrs['financial_entity_id']=$valid['financial_entity_id'];
            if(isset($valid['governance_body_id'])) $attrs['governance_body_id']=$valid['governance_body_id'];
            app(RoleAssignmentLifecycleService::class)->assign($actor,$role,$attrs,$actor);
            $this->assertDatabaseHas('user_role_assignments',['user_id'=>$actor->id,'role_id'=>$role->id,$column=>$valid['id']]);

            $invalid=$this->scopeFixture($kind,$foreign->id,$actor->id,'foreign-'.$kind);
            $bad=['scope_type'=>'tenant','tenant_id'=>$tenant->id,'application_id'=>null,
                $column=>$invalid['id'],'status'=>'active'];
            if(isset($invalid['financial_entity_id'])) $bad['financial_entity_id']=$invalid['financial_entity_id'];
            if(isset($invalid['governance_body_id'])) $bad['governance_body_id']=$invalid['governance_body_id'];
            try {
                app(RoleAssignmentLifecycleService::class)->assign(User::factory()->create(['is_active'=>true]),$role,$bad,$actor);
                $this->fail('Foreign tenant scope dimension was accepted: '.$column);
            } catch (HttpException $e) { $this->assertSame(422,$e->getStatusCode()); }
        }
    }

    public function test_financial_child_scopes_require_their_parent_entity(): void
    {
        $tenant=Tenant::factory()->create(['is_active'=>true]); $actor=User::factory()->create(['is_active'=>true]);
        $role=Role::factory()->create(['slug'=>'financial-parent-test','scope'=>'tenant','tenant_id'=>$tenant->id,
            'application_id'=>null,'is_active'=>true]);
        $account=$this->scopeFixture('financial_account',$tenant->id,$actor->id,'account-child');
        $period=$this->scopeFixture('financial_period',$tenant->id,$actor->id,'period-child');
        foreach ([['financial_account_id'=>$account['id']],['financial_period_id'=>$period['id']]] as $child) {
            try {
                app(RoleAssignmentLifecycleService::class)->assign(User::factory()->create(['is_active'=>true]),$role,
                    ['scope_type'=>'tenant','tenant_id'=>$tenant->id,...$child],$actor);
                $this->fail('Financial child without parent entity was accepted.');
            } catch (HttpException $e) { $this->assertSame(422,$e->getStatusCode()); }
        }
        $wrong=$this->scopeFixture('financial_entity',$tenant->id,$actor->id,'wrong-entity');
        foreach ([['financial_account_id'=>$account['id']],['financial_period_id'=>$period['id']]] as $child) {
            try {
                app(RoleAssignmentLifecycleService::class)->assign(User::factory()->create(['is_active'=>true]),$role,
                    ['scope_type'=>'tenant','tenant_id'=>$tenant->id,'financial_entity_id'=>$wrong['id'],...$child],$actor);
                $this->fail('Financial child with mismatched parent entity was accepted.');
            } catch (HttpException $e) { $this->assertSame(422,$e->getStatusCode()); }
        }
    }

    public function test_governance_position_requires_its_owning_body(): void
    {
        $tenant=Tenant::factory()->create(['is_active'=>true]); $actor=User::factory()->create(['is_active'=>true]);
        $role=Role::factory()->create(['slug'=>'governance-parent-test','scope'=>'tenant','tenant_id'=>$tenant->id,
            'application_id'=>null,'is_active'=>true]);
        $position=$this->scopeFixture('position',$tenant->id,$actor->id,'position-child');
        $otherBody=$this->scopeFixture('governance_body',$tenant->id,$actor->id,'other-body');
        foreach ([['position_id'=>$position['id']],['position_id'=>$position['id'],'governance_body_id'=>$otherBody['id']]] as $scope) {
            try {
                app(RoleAssignmentLifecycleService::class)->assign(User::factory()->create(['is_active'=>true]),$role,
                    ['scope_type'=>'tenant','tenant_id'=>$tenant->id,...$scope],$actor);
                $this->fail('Governance position without its owning body was accepted.');
            } catch (HttpException $e) { $this->assertSame(422,$e->getStatusCode()); }
        }
    }

    public function test_cfo_assignment_requires_a_tenant_owned_financial_entity_scope(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create([
            'slug' => 'cfo',
            'scope' => 'financial_entity',
            'tenant_id' => $tenant->id,
            'application_id' => null,
            'is_active' => true,
        ]);
        $service = app(RoleAssignmentLifecycleService::class);

        try {
            $service->assign(User::factory()->create(['is_active' => true]), $role, [
                'scope_type' => 'financial_entity',
                'tenant_id' => $tenant->id,
                'status' => 'active',
                'reason' => 'CFO requires an explicit legal entity.',
            ], $actor);
            $this->fail('CFO assignment without a legal entity was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $foreignEntity = $this->scopeFixture('financial_entity', $otherTenant->id, $actor->id, 'foreign-cfo');
        try {
            $service->assign(User::factory()->create(['is_active' => true]), $role, [
                'scope_type' => 'financial_entity',
                'tenant_id' => $tenant->id,
                'financial_entity_id' => $foreignEntity['id'],
                'status' => 'active',
                'reason' => 'CFO cannot cross tenant legal entities.',
            ], $actor);
            $this->fail('CFO assignment to a foreign legal entity was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $localEntity = $this->scopeFixture('financial_entity', $tenant->id, $actor->id, 'local-cfo');
        $assignedUser = User::factory()->create(['is_active' => true]);
        $assignment = $service->assign($assignedUser, $role, [
            'scope_type' => 'financial_entity',
            'tenant_id' => $tenant->id,
            'financial_entity_id' => $localEntity['id'],
            'status' => 'active',
            'reason' => 'CFO legal-entity scope approved.',
        ], $actor);

        $this->assertSame('financial_entity', $assignment->scope_type);
        $this->assertSame($tenant->id, (int) $assignment->tenant_id);
        $this->assertSame($localEntity['id'], (int) $assignment->financial_entity_id);
    }

    private function scopeFixture(string $kind,int $tenantId,int $actorId,string $suffix): array
    {
        $now=now();
        if(in_array($kind,['department','hr_unit'],true)) return ['id'=>DB::table('organization_units')->insertGetId([
            'tenant_id'=>$tenantId,'parent_id'=>null,'legal_entity_id'=>null,'code'=>strtoupper($suffix),
            'unit_type'=>$kind,'name_am'=>null,'name_en'=>$suffix,'status'=>'active','lifecycle_reason'=>'Scope test',
            'created_by'=>$actorId,'updated_by'=>$actorId,'created_at'=>$now,'updated_at'=>$now])];
        if(in_array($kind,['financial_entity','financial_account','financial_period'],true)) {
            $entity=DB::table('legal_entities')->insertGetId(['tenant_id'=>$tenantId,'code'=>strtoupper($suffix.'-entity'),
                'name_am'=>null,'name_en'=>$suffix,'base_currency'=>'ETB','status'=>'active','created_at'=>$now,'updated_at'=>$now]);
            if($kind==='financial_entity') return ['id'=>$entity];
            if($kind==='financial_account') return ['id'=>DB::table('ledger_accounts')->insertGetId([
                'tenant_id'=>$tenantId,'legal_entity_id'=>$entity,'parent_id'=>null,'code'=>strtoupper($suffix.'-account'),
                'name_am'=>null,'name_en'=>$suffix,'account_type'=>'asset','normal_balance'=>'debit',
                'is_posting_allowed'=>true,'status'=>'active','created_at'=>$now,'updated_at'=>$now]),'financial_entity_id'=>$entity];
            return ['id'=>DB::table('accounting_periods')->insertGetId(['tenant_id'=>$tenantId,'legal_entity_id'=>$entity,
                'code'=>strtoupper($suffix.'-period'),'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'closed',
                'created_at'=>$now,'updated_at'=>$now]),'financial_entity_id'=>$entity];
        }
        if(in_array($kind,['governance_body','committee','position'],true)) {
            $body=DB::table('governance_bodies')->insertGetId(['tenant_id'=>$tenantId,'code'=>strtoupper($suffix.'-body'),
                'body_type'=>$kind==='committee'?'committee':'board','name_am'=>null,'name_en'=>$suffix,'parent_body_id'=>null,
                'purpose'=>null,'mandate'=>null,'quorum_rule_json'=>null,'meeting_frequency'=>null,'reporting_body_id'=>null,
                'effective_from'=>null,'effective_until'=>null,'is_active'=>true,'deleted_at'=>null,'created_at'=>$now,'updated_at'=>$now]);
            if($kind!=='position') return ['id'=>$body];
            return ['id'=>DB::table('governance_positions')->insertGetId(['tenant_id'=>$tenantId,'governance_body_id'=>$body,
                'code'=>strtoupper($suffix.'-position'),'name_am'=>null,'name_en'=>$suffix,'description_am'=>null,
                'description_en'=>null,'is_voting'=>false,'is_officer'=>false,'sort_order'=>0,'is_active'=>true,
                'deleted_at'=>null,'created_at'=>$now,'updated_at'=>$now]),'governance_body_id'=>$body];
        }
        throw new \InvalidArgumentException('Unknown scope fixture: '.$kind);
    }


}
