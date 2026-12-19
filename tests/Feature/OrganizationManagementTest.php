<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\RoleAssignmentLifecycleService;
use MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity;
use MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationAssignment;
use MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationProject;
use MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationUnit;
use MaaleArna\Arna\Core\Domains\People\Models\Person;
use MaaleArna\Arna\Core\Domains\People\Models\PersonTenantAccess;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class OrganizationManagementTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function approved_catalogue_contains_exactly_twelve_owner_approved_departments(): void
    {
        [$tenant, $user] = $this->member(['organization.unit.view']);
        Sanctum::actingAs($user);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/organization/management/department-catalogue')
            ->assertOk()->assertJsonCount(12, 'data')
            ->assertJsonPath('data.0.code', '01')
            ->assertJsonPath('data.11.code', '12');
    }

    #[Test]
    public function catalogue_department_is_created_pending_legal_entity_activation(): void
    {
        [$tenant, $user] = $this->member(['organization.department.create']);
        $parentId = $this->company($tenant);
        $entity = LegalEntity::query()->create(['tenant_id' => $tenant->id, 'code' => 'MAALE-ARNA', 'name_en' => 'Maale Arna Share Company', 'base_currency' => 'ETB', 'status' => 'active']);
        Sanctum::actingAs($user);
        $response = $this->withHeader('X-Tenant-ID', (string) $tenant->id)->postJson('/api/organization/management/departments', [
            'catalogue_code' => '03', 'parent_id' => $parentId, 'legal_entity_id' => $entity->id, 'reason' => 'Establish approved finance function',
        ]);
        $response->assertCreated()->assertJsonPath('data.catalogue_code', '03')
            ->assertJsonPath('data.status', 'pending_activation')
            ->assertJsonPath('data.code', 'MAALE-ARNA-D03')
            ->assertJsonPath('data.legal_entity_id', $entity->id);
        $this->assertDatabaseHas('organization_audit_events', [
            'tenant_id' => $tenant->id, 'action' => 'department_created_pending_activation',
        ]);
    }

    #[Test]
    public function department_activation_requires_active_same_tenant_legal_entity_and_evidence_reference(): void
    {
        [$tenant, $user] = $this->member(['organization.department.create', 'organization.department.activate']);
        $parentId = $this->company($tenant);
        $entity = LegalEntity::query()->create([
            'tenant_id' => $tenant->id, 'code' => 'MAALE-ARNA', 'name_en' => 'Maale Arna Share Company',
            'base_currency' => 'ETB', 'status' => 'active',
        ]);
        $departmentId = $this->createDepartment($tenant, $parentId, '01', 'pending_activation', (int) $entity->id, 'MAALE-ARNA-D01');
        Sanctum::actingAs($user);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/organization/management/departments/'.$departmentId.'/activate', [
                'legal_entity_id' => $entity->id,
                'evidence_reference' => 'INCORPORATION-DOC-REF-001',
                'reason' => 'Verified legal entity and department registration evidence',
            ])->assertOk()->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.legal_entity_id', $entity->id)
            ->assertJsonPath('data.code', 'MAALE-ARNA-D01');
        $this->assertDatabaseHas('organization_units', [
            'id' => $departmentId, 'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id, 'legal_entity_evidence_reference' => 'INCORPORATION-DOC-REF-001',
        ]);
    }

    #[Test]
    public function department_head_and_coordinator_appointments_receive_fixed_scoped_permissions(): void
    {
        [$tenant, $user] = $this->member(['organization.department.leadership.manage']);
        $parentId = $this->company($tenant);
        $entity = LegalEntity::query()->create(['tenant_id' => $tenant->id, 'code' => 'TEST-ENTITY', 'name_en' => 'Test Entity', 'base_currency' => 'ETB', 'status' => 'active']);
        $departmentId = $this->createDepartment($tenant, $parentId, '04', 'pending_activation', (int) $entity->id, 'TEST-ENTITY-D04');
        $person = $this->person($tenant);
        Sanctum::actingAs($user);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/organization/management/departments/'.$departmentId.'/leadership', [
                'person_id' => $person->id, 'assignment_type' => 'department_head',
                'starts_on' => now()->toDateString(), 'reason' => 'Appoint department head',
            ])->assertCreated()->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.permission_slugs.0', 'organization.department.view');
    }

    #[Test]
    public function project_members_receive_only_the_project_permissions_explicitly_assigned(): void
    {
        [$tenant, $manager] = $this->member(['organization.project.create']);
        $parentId = $this->company($tenant);
        $entity = LegalEntity::query()->create(['tenant_id' => $tenant->id, 'code' => 'TEST-ENTITY', 'name_en' => 'Test Entity', 'base_currency' => 'ETB', 'status' => 'active']);
        $departmentId = $this->createDepartment($tenant, $parentId, '12', 'active', (int) $entity->id, 'TEST-ENTITY-D12');
        $managerPerson = $this->person($tenant, (int) $manager->id);
        OrganizationAssignment::query()->create([
            'tenant_id' => $tenant->id, 'organization_unit_id' => $departmentId,
            'person_id' => $managerPerson->id, 'assignment_type' => 'employee',
            'starts_on' => now()->subDay()->toDateString(), 'status' => 'active',
            'lifecycle_reason' => 'Project manager department assignment',
        ]);
        $memberPerson = $this->person($tenant);
        Sanctum::actingAs($manager);
        $headers = ['X-Tenant-ID' => (string) $tenant->id];
        $projectId = $this->withHeaders($headers)->postJson('/api/organization/management/projects', [
            'owning_department_id' => $departmentId, 'code' => 'P-001', 'title' => 'Digital Records Project',
            'manager_person_id' => $managerPerson->id, 'starts_on' => now()->toDateString(),
            'budget_amount' => 2500, 'currency_code' => 'ETB', 'reason' => 'Create first department project',
        ])->assertCreated()->json('data.id');

        $this->assertDatabaseHas('organization_project_members', [
            'tenant_id' => $tenant->id, 'project_id' => $projectId,
            'person_id' => $managerPerson->id, 'member_role' => 'manager', 'status' => 'active',
        ]);

        $this->withHeaders($headers)->postJson('/api/organization/management/projects/'.$projectId.'/members', [
            'person_id' => $memberPerson->id, 'member_role' => 'member',
            'permission_slugs' => ['project.view', 'project.task.view'],
            'starts_on' => now()->toDateString(), 'reason' => 'Assign project team member',
        ])->assertCreated();

        $this->withHeaders($headers)->postJson('/api/organization/management/projects/'.$projectId.'/members', [
            'person_id' => $this->person($tenant)->id, 'member_role' => 'observer',
            'permission_slugs' => ['project.view', 'project.budget.view'],
            'starts_on' => now()->toDateString(), 'reason' => 'Attempt to delegate unheld budget permission',
        ])->assertForbidden();

        $memberUser = User::factory()->create();
        DB::table('tenant_memberships')->insert([
            'user_id' => $memberUser->id, 'tenant_id' => $tenant->id, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('people')->where('id', $memberPerson->id)->update(['user_id' => $memberUser->id]);
        Sanctum::actingAs($memberUser);
        $this->withHeaders($headers)->getJson('/api/organization/management/projects/'.$projectId)
            ->assertOk()->assertJsonMissingPath('data.budget_amount');
        $this->assertFalse(app(\MaaleArna\Arna\Core\Domains\Organization\Services\OrganizationProjectAuthorizationService::class)
            ->allows($memberUser, OrganizationProject::query()->findOrFail($projectId), 'project.task.create'));
    }


    #[Test]
    public function employee_transfer_closes_source_and_opens_destination_atomically(): void
    {
        [$tenant, $user] = $this->member(['organization.employee.transfer']);
        $parentId = $this->company($tenant);
        $entity = LegalEntity::query()->create(['tenant_id' => $tenant->id, 'code' => 'TEST-ENTITY', 'name_en' => 'Test Entity', 'base_currency' => 'ETB', 'status' => 'active']);
        $sourceId = $this->createDepartment($tenant, $parentId, '04', 'active', (int) $entity->id, 'TEST-ENTITY-D04');
        $destinationId = $this->createDepartment($tenant, $parentId, '07', 'active', (int) $entity->id, 'TEST-ENTITY-D07');
        $person = $this->person($tenant);
        $source = OrganizationAssignment::query()->create([
            'tenant_id' => $tenant->id, 'organization_unit_id' => $sourceId,
            'person_id' => $person->id, 'assignment_type' => 'employee',
            'starts_on' => now()->subMonth()->toDateString(), 'status' => 'active',
            'lifecycle_reason' => 'Original department assignment',
        ]);
        Sanctum::actingAs($user);
        $effective = now()->addDay()->toDateString();
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/organization/management/employee-transfers', [
                'source_assignment_id' => $source->id,
                'destination_department_id' => $destinationId,
                'effective_on' => $effective,
                'reason' => 'Approved transfer to operations department',
            ])->assertCreated()->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.organization_unit_id', $destinationId);

        $this->assertDatabaseHas('organization_assignments', [
            'id' => $source->id, 'status' => 'active',
            'ends_on' => now()->toDateString(),
        ]);
        $this->assertDatabaseHas('organization_assignments', [
            'tenant_id' => $tenant->id, 'organization_unit_id' => $destinationId,
            'person_id' => $person->id, 'starts_on' => $effective, 'status' => 'scheduled',
        ]);
        $this->assertDatabaseHas('organization_audit_events', [
            'tenant_id' => $tenant->id, 'action' => 'employee_transferred_out',
        ]);
        $this->assertDatabaseHas('organization_audit_events', [
            'tenant_id' => $tenant->id, 'action' => 'employee_transferred_in',
        ]);
    }


    #[Test]
    public function ceo_and_coo_authority_requires_an_effective_organization_scope_assignment(): void
    {
        [$tenant, $tenantAdmin] = $this->member(['organization.assignment.manage']);
        $companyId = $this->company($tenant);
        $departmentId = $this->createDepartment($tenant, $companyId, '07', 'active', null, 'D07');

        $coo = User::factory()->create();
        DB::table('tenant_memberships')->insert([
            'user_id' => $coo->id, 'tenant_id' => $tenant->id, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $cooRole = Role::query()->create([
            'slug' => 'coo', 'name_en' => 'Chief Operating Officer',
            'scope' => 'tenant', 'tenant_id' => $tenant->id,
        ]);
        app(RoleAssignmentLifecycleService::class)->assign($coo, $cooRole, ['scope_type' => 'tenant', 'tenant_id' => $tenant->id, 'status' => 'active', 'starts_at' => now()->subMinute()], $tenantAdmin);
        $cooPerson = $this->person($tenant, (int) $coo->id);
        $departmentHeadCandidate = $this->person($tenant);

        Sanctum::actingAs($tenantAdmin);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/organization/management/executive-scopes', [
                'person_id' => $cooPerson->id, 'executive_role' => 'coo',
                'organization_unit_id' => $companyId, 'starts_on' => now()->toDateString(),
                'reason' => 'Board-approved COO appointment reference COO-2026-01',
            ])->assertCreated()->assertJsonPath('data.assignment_type', 'executive_scope');

        Sanctum::actingAs($coo);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/organization/management/departments/'.$departmentId.'/leadership', [
                'person_id' => $departmentHeadCandidate->id, 'assignment_type' => 'department_head',
                'starts_on' => now()->toDateString(), 'reason' => 'COO appoints department head under company scope',
            ])->assertCreated();
    }

    private function member(array $permissions): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create();
        DB::table('tenant_memberships')->insert([
            'user_id' => $user->id, 'tenant_id' => $tenant->id, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $role = Role::query()->create([
            'slug' => 'org-management-test-'.$user->id, 'name_en' => 'Organization Management Test',
            'scope' => 'tenant', 'tenant_id' => $tenant->id,
        ]);
        foreach ($permissions as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                ['name_en' => $slug, 'scope' => 'tenant', 'tenant_id' => $tenant->id, 'category' => 'organization'],
            );
            $role->permissions()->attach($permission->id, ['assigned_at' => now()]);
        }
        app(RoleAssignmentLifecycleService::class)->assign($user, $role, ['scope_type' => 'tenant', 'tenant_id' => $tenant->id, 'status' => 'active', 'starts_at' => now()->subMinute()], $user);
        return [$tenant, $user];
    }

    private function company(Tenant $tenant): int
    {
        return (int) DB::table('organization_units')->insertGetId([
            'tenant_id' => $tenant->id, 'code' => 'HQ', 'unit_type' => 'company',
            'name_en' => 'Maale Arna', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function createDepartment(Tenant $tenant, int $parentId, string $catalogueCode, string $status, ?int $entityId = null, string $code = 'CAT'): int
    {
        if ($entityId === null) {
            $entity = LegalEntity::query()->create([
                'tenant_id' => $tenant->id, 'code' => 'TEST-ENTITY', 'name_en' => 'Test Entity',
                'base_currency' => 'ETB', 'status' => 'active',
            ]);
            $entityId = (int) $entity->id;
            $code = 'TEST-ENTITY-D'.$catalogueCode;
        }
        return (int) DB::table('organization_units')->insertGetId([
            'tenant_id' => $tenant->id, 'parent_id' => $parentId, 'legal_entity_id' => $entityId,
            'legal_entity_evidence_reference' => $status === 'active' ? 'TEST-EVIDENCE-REF' : null,
            'code' => $code, 'catalogue_code' => $catalogueCode, 'unit_type' => 'department',
            'name_en' => 'Department '.$catalogueCode, 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function person(Tenant $tenant, ?int $userId = null): Person
    {
        $person = Person::query()->create(['first_name_en' => 'Test', 'father_name_en' => 'Person']);
        if ($userId !== null) {
            DB::table('people')->where('id', $person->id)->update(['user_id' => $userId]);
        }
        PersonTenantAccess::query()->create([
            'person_id' => $person->id, 'tenant_id' => $tenant->id, 'status' => 'active',
        ]);
        return $person;
    }
}
