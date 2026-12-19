<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationAssignment;
use MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationAuditEvent;
use MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationProject;
use MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationProjectMember;
use MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationUnit;
use MaaleArna\Arna\Core\Domains\Organization\Policies\OrganizationHierarchyPolicy;
use MaaleArna\Arna\Core\Domains\Organization\Services\OrganizationProjectAuthorizationService;
use MaaleArna\Arna\Core\Domains\People\Models\Person;
use MaaleArna\Arna\Core\Domains\People\Models\PersonTenantAccess;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class OrganizationManagementController extends Controller
{
    private const DEPARTMENTS = [
        '01' => ['am' => 'የቦርድ ጽሕፈት ቤት', 'en' => 'Board Secretariat'],
        '02' => ['am' => 'ዋና ሥራ አስኪያጅ ጽሕፈት ቤት', 'en' => 'General Management Office'],
        '03' => ['am' => 'ፋይናንስ ክፍል', 'en' => 'Finance Department'],
        '04' => ['am' => 'የሰው ሀብት ክፍል', 'en' => 'Human Resources'],
        '05' => ['am' => 'ግዢና አቅርቦት ክፍል', 'en' => 'Procurement and Supply'],
        '06' => ['am' => 'ሕግና ተገዢነት ክፍል', 'en' => 'Legal and Compliance'],
        '07' => ['am' => 'ኦፕሬሽን ክፍል', 'en' => 'Operations'],
        '08' => ['am' => 'ሽያጭና ግብይት ክፍል', 'en' => 'Sales and Marketing'],
        '09' => ['am' => 'ቴክኖሎጂና ዲጂታል አገልግሎት', 'en' => 'Technology and Digital Services'],
        '10' => ['am' => 'ውስጥ ኦዲትና ሥጋት', 'en' => 'Internal Audit and Risk'],
        '11' => ['am' => 'ሰነድና መዝገብ ቤት', 'en' => 'Records and Registry Office'],
        '12' => ['am' => 'ፕሮጀክት አስተዳደር', 'en' => 'Project Management Office'],
    ];

    private const EXECUTIVE_SCOPE_PERMISSIONS = [
        'ceo' => [
            'organization.unit.view', 'organization.assignment.view', 'organization.department.create',
            'organization.department.activate', 'organization.department.view', 'organization.department.leadership.manage', 'organization.department.coordinator.assign',
            'organization.employee.view', 'organization.employee.transfer', 'organization.project.view',
            'organization.project.create', 'organization.project.manage', 'organization.project.member.assign',
        ],
        'coo' => [
            'organization.unit.view', 'organization.assignment.view', 'organization.department.create',
            'organization.department.activate', 'organization.department.view', 'organization.department.leadership.manage',
            'organization.employee.view', 'organization.employee.transfer', 'organization.project.view',
            'organization.project.create', 'organization.project.manage', 'organization.project.member.assign',
        ],
    ];

    private const DEPARTMENT_ROLE_PERMISSIONS = [
        'department_head' => [
            'organization.department.view', 'organization.department.member.view',
            'organization.department.coordinator.assign', 'organization.project.view',
            'organization.project.create', 'organization.project.member.assign',
        ],
        'department_coordinator' => [
            'organization.department.view', 'organization.department.member.view',
            'organization.project.view', 'organization.project.member.assign',
        ],
    ];

    public function __construct(
        private readonly TenantContextService $tenantContext,
        private readonly AuthorizationService $authorization,
        private readonly OrganizationProjectAuthorizationService $projectAuthorization,
        private readonly OrganizationHierarchyPolicy $hierarchy,
    ) {
    }

    public function catalogue(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => collect(self::DEPARTMENTS)->map(
            fn (array $labels, string $code): array => ['code' => $code, 'name_am' => $labels['am'], 'name_en' => $labels['en'], 'owner_approved' => true]
        )->values()]);
    }

    public function departments(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $user = $request->user();
        $globalView = $this->authorization->hasPermission('organization.unit.view', $user, $tenantId)
            || $this->authorization->hasPermission('organization.employee.view', $user, $tenantId)
            || $this->authorization->hasPermission('organization.department.view', $user, $tenantId);
        $query = OrganizationUnit::query()->where('tenant_id', $tenantId)->where('unit_type', 'department');
        if (!$globalView) {
            $visible = $query->get()->filter(fn (OrganizationUnit $unit): bool =>
                $this->hasScopedPermission($user, (int) $unit->id, 'organization.department.view')
                || $this->hasScopedPermission($user, (int) $unit->id, 'organization.unit.view')
            )->pluck('id')->all();
            if ($visible === [] && !$this->authorization->hasPermission('organization.management.access', $user, $tenantId)) {
                abort(403, 'Department view is not authorized.');
            }
            $query->whereIn('id', $visible);
        }
        $items = $query->orderBy('catalogue_code')->orderBy('code')
            ->paginate(min(max($request->integer('per_page', 50), 1), 100));
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function createDepartment(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $actor = $request->user();
        $data = $request->validate([
            'catalogue_code' => ['required', 'string', Rule::in(array_keys(self::DEPARTMENTS))],
            'parent_id' => ['required', 'integer'],
            'legal_entity_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $labels = self::DEPARTMENTS[$data['catalogue_code']];
        $this->authorizeDepartment($actor, (int) $data['parent_id'], 'organization.department.create');

        $unit = DB::transaction(function () use ($tenantId, $actor, $data, $labels): OrganizationUnit {
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();
            $parent = OrganizationUnit::query()->where('tenant_id', $tenantId)->whereKey($data['parent_id'])->lockForUpdate()->first();
            if (!$parent || $parent->status !== 'active') {
                throw new NotFoundHttpException('The active parent organization unit was not found in this tenant.');
            }
            $this->hierarchy->assertParentType('department', $parent);
            $entity = \MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity::query()
                ->where('tenant_id', $tenantId)->whereKey($data['legal_entity_id'])
                ->where('status', 'active')->lockForUpdate()->first();
            if (!$entity) {
                throw new NotFoundHttpException('An active legal entity in this tenant is required to create a department.');
            }
            if ($parent->legal_entity_id !== null && (int) $parent->legal_entity_id !== (int) $entity->id) {
                throw new ConflictHttpException('The department legal entity must match its parent unit.');
            }
            if (OrganizationUnit::query()->where('tenant_id', $tenantId)->where('legal_entity_id', $entity->id)
                ->where('unit_type', 'department')->where('catalogue_code', $data['catalogue_code'])->exists()) {
                throw new ConflictHttpException('This approved department catalogue entry already exists for the legal entity.');
            }
            $unit = OrganizationUnit::query()->create([
                'tenant_id' => $tenantId, 'parent_id' => $parent->id, 'legal_entity_id' => $entity->id,
                'code' => strtoupper($entity->code.'-D'.$data['catalogue_code']), 'catalogue_code' => $data['catalogue_code'],
                'unit_type' => 'department', 'name_am' => $labels['am'], 'name_en' => $labels['en'],
                'status' => 'pending_activation', 'lifecycle_reason' => $data['reason'],
                'created_by' => $actor->getAuthIdentifier(), 'updated_by' => $actor->getAuthIdentifier(),
            ]);
            $this->audit($tenantId, $actor, 'department_created_pending_activation', $unit->id, $data['reason'], null, $unit->toArray(), null);
            return $unit;
        });

        return response()->json(['success' => true, 'data' => $unit], 201);
    }


    public function activateDepartment(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->tenantId();
        $actor = $request->user();
        $this->authorizeDepartment($actor, $id, 'organization.department.activate');
        $data = $request->validate([
            'legal_entity_id' => ['required', 'integer'],
            'evidence_reference' => ['required', 'string', 'min:5', 'max:255'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        $department = DB::transaction(function () use ($request, $data, $tenantId, $id, $actor): OrganizationUnit {
            $unit = OrganizationUnit::query()->where('tenant_id', $tenantId)->where('unit_type', 'department')
                ->lockForUpdate()->findOrFail($id);
            if ($unit->status !== 'pending_activation' || !$unit->catalogue_code) {
                throw new ConflictHttpException('Only a catalogue-backed department awaiting activation can be activated.');
            }
            $entity = \MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity::query()
                ->where('tenant_id', $tenantId)->whereKey($data['legal_entity_id'])
                ->where('status', 'active')->lockForUpdate()->first();
            if (!$entity) {
                throw new NotFoundHttpException('An active legal entity in this tenant is required.');
            }
            $parent = $unit->parent()->where('tenant_id', $tenantId)->first();
            if (!$parent || !in_array($parent->unit_type, ['company', 'division', 'branch'], true)) {
                throw new ConflictHttpException('The department must have an approved company, division or branch parent.');
            }
            if ((int) $unit->legal_entity_id !== (int) $entity->id) {
                throw new ConflictHttpException('The activation legal entity must match the legal entity bound at department creation.');
            }
            if ($parent->legal_entity_id !== null && (int) $parent->legal_entity_id !== (int) $entity->id) {
                throw new ConflictHttpException('The department legal entity must match its parent unit.');
            }
            $before = $unit->toArray();
            $unit->legal_entity_evidence_reference = trim($data['evidence_reference']);
            $unit->status = 'active';
            $unit->lifecycle_reason = $data['reason'];
            $unit->updated_by = $actor->getAuthIdentifier();
            $unit->save();
            $this->audit($tenantId, $actor, 'department_activated', $unit->id, $data['reason'], $before, array_merge($unit->fresh()->toArray(), [
                'legal_entity_name' => $entity->name_en,
                'evidence_reference' => $data['evidence_reference'],
            ]), $request->header('X-Request-ID'));
            return $unit->fresh();
        });

        return response()->json(['success' => true, 'data' => $department]);
    }

    public function assignDepartmentRole(Request $request, int $id): JsonResponse
    {
        $tenantId = $this->tenantId();
        $unit = OrganizationUnit::query()->where('tenant_id', $tenantId)->where('unit_type', 'department')->findOrFail($id);
        $data = $request->validate([
            'person_id' => ['required', 'integer'],
            'assignment_type' => ['required', Rule::in(['department_head', 'department_coordinator'])],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'title_am' => ['nullable', 'string', 'max:160'],
            'title_en' => ['nullable', 'string', 'max:160'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $requiredPermission = $data['assignment_type'] === 'department_coordinator'
            ? 'organization.department.coordinator.assign'
            : 'organization.department.leadership.manage';
        $this->authorizeDepartment($request->user(), $id, $requiredPermission);

        $assignment = DB::transaction(function () use ($request, $data, $unit, $tenantId): OrganizationAssignment {
            $lockedUnit = OrganizationUnit::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($unit->id);
            $this->requirePersonInTenant((int) $data['person_id'], $tenantId);
            $overlap = OrganizationAssignment::query()->where('tenant_id', $tenantId)
                ->where('organization_unit_id', $lockedUnit->id)
                ->where('assignment_type', $data['assignment_type'])
                ->whereIn('status', ['active', 'scheduled'])
                ->where(function ($q) use ($data): void {
                    $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $data['starts_on']);
                })
                ->whereDate('starts_on', '<=', $data['ends_on'] ?? '9999-12-31')
                ->exists();
            if ($overlap) {
                throw new ConflictHttpException('An overlapping appointment of this leadership type already exists. End the prior appointment first.');
            }
            $start = $data['starts_on'];
            $status = $start > now()->toDateString() || $lockedUnit->status !== 'active' ? 'scheduled' : 'active';
            $item = OrganizationAssignment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $lockedUnit->id,
                'person_id' => $data['person_id'], 'assignment_type' => $data['assignment_type'],
                'permission_slugs' => self::DEPARTMENT_ROLE_PERMISSIONS[$data['assignment_type']],
                'title_am' => $data['title_am'] ?? null, 'title_en' => $data['title_en'] ?? null,
                'starts_on' => $start, 'ends_on' => $data['ends_on'] ?? null, 'status' => $status,
                'lifecycle_reason' => $data['reason'], 'created_by' => $request->user()->getAuthIdentifier(),
                'updated_by' => $request->user()->getAuthIdentifier(),
            ]);
            $this->audit($tenantId, $request->user(), 'department_role_assigned', $item->id, $data['reason'], null, $item->toArray(), $request->header('X-Request-ID'));
            return $item;
        });
        return response()->json(['success' => true, 'data' => $assignment], 201);
    }


    public function employeeAssignments(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $user = $request->user();
        $globalView = $this->authorization->hasPermission('organization.assignment.view', $user, $tenantId)
            || $this->authorization->hasPermission('organization.employee.view', $user, $tenantId)
            || $this->authorization->hasPermission('organization.employee.transfer', $user, $tenantId);

        $query = OrganizationAssignment::query()->with('unit')
            ->where('tenant_id', $tenantId)
            ->whereIn('assignment_type', ['employee', 'member'])
            ->whereIn('status', ['active', 'scheduled'])
            ->whereDate('starts_on', '<=', now()->toDateString())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()));

        if (!$globalView) {
            $visibleDepartmentIds = OrganizationUnit::query()->where('tenant_id', $tenantId)
                ->where('unit_type', 'department')->where('status', 'active')->get()
                ->filter(fn (OrganizationUnit $department): bool =>
                    $this->hasScopedPermission($user, (int) $department->id, 'organization.assignment.view')
                    || $this->hasScopedPermission($user, (int) $department->id, 'organization.department.member.view')
                    || $this->hasScopedPermission($user, (int) $department->id, 'organization.employee.transfer')
                )->pluck('id')->all();
            if ($visibleDepartmentIds === [] && !$this->authorization->hasPermission('organization.management.access', $user, $tenantId)) {
                abort(403, 'Employee assignment access is not authorized.');
            }
            $query->whereIn('organization_unit_id', $visibleDepartmentIds);
        }

        return response()->json(['success' => true, 'data' => $query
            ->orderBy('organization_unit_id')->orderBy('person_id')
            ->paginate(min(max($request->integer('per_page', 100), 1), 200))]);
    }

    public function transferEmployee(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $data = $request->validate([
            'source_assignment_id' => ['required', 'integer'],
            'destination_department_id' => ['required', 'integer'],
            'effective_on' => ['required', 'date', 'after_or_equal:today'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $source = OrganizationAssignment::query()->where('tenant_id', $tenantId)->findOrFail($data['source_assignment_id']);
        $sourceDepartment = OrganizationUnit::query()->where('tenant_id', $tenantId)
            ->whereKey($source->organization_unit_id)->where('unit_type', 'department')->where('status', 'active')->firstOrFail();
        $destination = OrganizationUnit::query()->where('tenant_id', $tenantId)->whereKey($data['destination_department_id'])
            ->where('unit_type', 'department')->where('status', 'active')->firstOrFail();
        if ((int) $sourceDepartment->legal_entity_id !== (int) $destination->legal_entity_id) {
            throw new ConflictHttpException('A cross-legal-entity employment transfer requires the separate legal transfer workflow.');
        }
        $this->authorizeDepartment($request->user(), (int) $source->organization_unit_id, 'organization.employee.transfer');
        $this->authorizeDepartment($request->user(), (int) $destination->id, 'organization.employee.transfer');

        $newAssignment = DB::transaction(function () use ($source, $destination, $data, $request, $tenantId): OrganizationAssignment {
            $old = OrganizationAssignment::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($source->id);
            $newDepartment = OrganizationUnit::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($destination->id);
            if ((int) $old->organization_unit_id === (int) $newDepartment->id) {
                throw new ConflictHttpException('The source and destination departments must be different.');
            }
            if ($old->person_id === null || !in_array($old->assignment_type, ['member', 'employee'], true) || $old->status !== 'active'
                || $old->starts_on->toDateString() > now()->toDateString()
                || ($old->ends_on !== null && $old->ends_on->toDateString() < now()->toDateString())) {
                throw new ConflictHttpException('Only an active employee/member department assignment can be transferred.');
            }
            if ($newDepartment->status !== 'active') {
                throw new ConflictHttpException('The destination department must be operationally active before transfers.');
            }
            if ($data['effective_on'] <= $old->starts_on->toDateString()) {
                throw new ConflictHttpException('Transfer date must be after the source assignment start date.');
            }
            $this->requirePersonInTenant((int) $old->person_id, $tenantId);
            $before = $old->toArray();
            $old->ends_on = date('Y-m-d', strtotime($data['effective_on'].' -1 day'));
            $old->status = $data['effective_on'] > now()->toDateString() ? 'active' : 'ended';
            $old->lifecycle_reason = $data['reason'];
            $old->updated_by = $request->user()->getAuthIdentifier();
            $old->save();
            $new = OrganizationAssignment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $newDepartment->id,
                'person_id' => $old->person_id, 'assignment_type' => 'employee',
                'permission_slugs' => null, 'starts_on' => $data['effective_on'], 'ends_on' => null,
                'status' => $data['effective_on'] > now()->toDateString() ? 'scheduled' : 'active', 'lifecycle_reason' => $data['reason'],
                'created_by' => $request->user()->getAuthIdentifier(), 'updated_by' => $request->user()->getAuthIdentifier(),
            ]);
            $this->audit($tenantId, $request->user(), 'employee_transferred_out', $old->id, $data['reason'], $before, $old->fresh()->toArray(), $request->header('X-Request-ID'));
            $this->audit($tenantId, $request->user(), 'employee_transferred_in', $new->id, $data['reason'], null, $new->toArray(), $request->header('X-Request-ID'));
            return $new;
        });
        return response()->json(['success' => true, 'data' => $newAssignment], 201);
    }

    public function projects(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $items = OrganizationProject::query()->where('tenant_id', $tenantId)
            ->where(function ($q) use ($request, $tenantId): void {
                if ($this->authorization->hasPermission('organization.project.manage', $request->user(), $tenantId)) {
                    return;
                }
                $personId = Person::query()->where('user_id', $request->user()->getAuthIdentifier())->value('id');
                if (!$personId) {
                    $q->whereRaw('1 = 0');
                    return;
                }
                $scopedDepartmentIds = OrganizationUnit::query()->where('tenant_id', $tenantId)
                    ->where('unit_type', 'department')->where('status', 'active')->get()
                    ->filter(fn (OrganizationUnit $department): bool =>
                        $this->hasScopedPermission($request->user(), (int) $department->id, 'organization.project.view')
                        || $this->hasScopedPermission($request->user(), (int) $department->id, 'organization.project.manage')
                    )->pluck('id')->all();
                $q->whereHas('members', fn ($m) => $m->where('person_id', $personId)
                        ->whereIn('status', ['active', 'scheduled'])
                        ->whereDate('starts_on', '<=', now()->toDateString())
                        ->where(fn ($x) => $x->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()))
                        ->whereJsonContains('permission_slugs', 'project.view'))
                    ->orWhereIn('owning_department_id', $scopedDepartmentIds);
            })
            ->orderByDesc('created_at')->paginate(min(max($request->integer('per_page', 25), 1), 100));
        $items->getCollection()->each(function (OrganizationProject $project) use ($request): void {
            if (!$this->projectAuthorization->allows($request->user(), $project, 'project.budget.view')) {
                $project->makeHidden(['budget_amount', 'currency_code']);
            }
        });
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function createProject(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $data = $request->validate([
            'owning_department_id' => ['required', 'integer'],
            'code' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/'],
            'title' => ['required', 'string', 'max:180'],
            'purpose' => ['nullable', 'string', 'max:5000'],
            'sponsor_person_id' => ['nullable', 'integer'],
            'manager_person_id' => ['required', 'integer'],
            'coordinator_person_id' => ['nullable', 'integer'],
            'starts_on' => ['required', 'date', 'after_or_equal:today'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'budget_amount' => ['nullable', 'numeric', 'min:0'],
            'currency_code' => ['nullable', 'string', 'size:3'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $department = OrganizationUnit::query()->where('tenant_id', $tenantId)->whereKey($data['owning_department_id'])
            ->where('unit_type', 'department')->where('status', 'active')->firstOrFail();
        $this->authorizeDepartment($request->user(), (int) $department->id, 'organization.project.create');
        foreach (['sponsor_person_id', 'manager_person_id', 'coordinator_person_id'] as $field) {
            if (!empty($data[$field])) {
                $this->requirePersonInTenant((int) $data[$field], $tenantId);
            }
        }
        $managerHasUnit = OrganizationAssignment::query()->where('tenant_id', $tenantId)
            ->where('organization_unit_id', $department->id)->where('person_id', $data['manager_person_id'])
            ->whereIn('status', ['active', 'scheduled'])->whereDate('starts_on', '<=', now()->toDateString())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()))->exists();
        if (!$managerHasUnit) {
            throw new ConflictHttpException('The project manager must have an active or scheduled assignment in the owning department.');
        }
        if (!empty($data['coordinator_person_id'])) {
            $coordinatorHasUnit = OrganizationAssignment::query()->where('tenant_id', $tenantId)
                ->where('organization_unit_id', $department->id)->where('person_id', $data['coordinator_person_id'])
                ->whereIn('status', ['active', 'scheduled'])->whereDate('starts_on', '<=', now()->toDateString())
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()))
                ->exists();
            if (!$coordinatorHasUnit) {
                throw new ConflictHttpException('The project coordinator must have an active or scheduled assignment in the owning department.');
            }
        }
        if (($data['budget_amount'] ?? null) !== null && blank($data['currency_code'] ?? null)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'currency_code' => ['A currency code is required when project budget metadata is supplied.'],
            ]);
        }

        $project = DB::transaction(function () use ($request, $data, $department, $tenantId): OrganizationProject {
            $item = OrganizationProject::query()->create([
                'tenant_id' => $tenantId, 'owning_department_id' => $department->id,
                'code' => strtoupper($data['code']), 'title' => $data['title'], 'purpose' => $data['purpose'] ?? null,
                'sponsor_person_id' => $data['sponsor_person_id'] ?? null,
                'manager_person_id' => $data['manager_person_id'], 'coordinator_person_id' => $data['coordinator_person_id'] ?? null,
                'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'] ?? null,
                'status' => 'draft', 'budget_amount' => $data['budget_amount'] ?? null,
                'currency_code' => isset($data['currency_code']) ? strtoupper($data['currency_code']) : null,
                'lifecycle_reason' => $data['reason'], 'created_by' => $request->user()->getAuthIdentifier(),
                'updated_by' => $request->user()->getAuthIdentifier(),
            ]);
            $managerPermissions = [
                'project.view', 'project.team.view', 'project.member.assign',
                'project.task.view', 'project.task.create', 'project.task.update', 'project.task.assign',
                'project.milestone.view', 'project.milestone.manage',
                'project.document.view', 'project.document.upload',
                'project.risk.view', 'project.risk.manage',
            ];
            $leadershipStartsOn = now()->toDateString();
            $memberStatus = 'active';
            $managerMember = OrganizationProjectMember::query()->create([
                'tenant_id' => $tenantId, 'project_id' => $item->id, 'person_id' => $data['manager_person_id'],
                'member_role' => 'manager', 'permission_slugs' => $managerPermissions,
                'starts_on' => $leadershipStartsOn, 'ends_on' => $data['ends_on'] ?? null,
                'status' => $memberStatus, 'lifecycle_reason' => $data['reason'],
                'created_by' => $request->user()->getAuthIdentifier(),
            ]);
            $this->projectAudit($tenantId, $request, $item, 'manager_assigned', $data['reason'], null, $managerMember->toArray());
            if (!empty($data['coordinator_person_id'])) {
                if ((int) $data['coordinator_person_id'] === (int) $data['manager_person_id']) {
                    throw new ConflictHttpException('Project manager and coordinator must be different people.');
                }
                $coordinatorPermissions = [
                    'project.view', 'project.team.view', 'project.member.assign',
                    'project.task.view', 'project.task.create', 'project.task.update', 'project.task.assign',
                    'project.milestone.view', 'project.document.view', 'project.document.upload', 'project.risk.view',
                ];
                $coordinatorMember = OrganizationProjectMember::query()->create([
                    'tenant_id' => $tenantId, 'project_id' => $item->id, 'person_id' => $data['coordinator_person_id'],
                    'member_role' => 'coordinator', 'permission_slugs' => $coordinatorPermissions,
                    'starts_on' => $leadershipStartsOn, 'ends_on' => $data['ends_on'] ?? null,
                    'status' => $memberStatus, 'lifecycle_reason' => $data['reason'],
                    'created_by' => $request->user()->getAuthIdentifier(),
                ]);
                $this->projectAudit($tenantId, $request, $item, 'coordinator_assigned', $data['reason'], null, $coordinatorMember->toArray());
            }
            $this->projectAudit($tenantId, $request, $item, 'created', $data['reason'], null, $item->toArray());
            return $item;
        });
        return response()->json(['success' => true, 'data' => $project], 201);
    }

    public function showProject(Request $request, int $id): JsonResponse
    {
        $project = OrganizationProject::query()->where('tenant_id', $this->tenantId())->findOrFail($id);
        $this->projectAuthorization->assertAllowed($request->user(), $project, 'project.view');
        $project->load('department');
        if ($this->projectAuthorization->allows($request->user(), $project, 'project.team.view')) {
            $project->load('members.person');
        }
        if (!$this->projectAuthorization->allows($request->user(), $project, 'project.budget.view')) {
            $project->makeHidden(['budget_amount', 'currency_code']);
        }
        return response()->json(['success' => true, 'data' => $project]);
    }

    public function addProjectMember(Request $request, int $id): JsonResponse
    {
        $project = OrganizationProject::query()->where('tenant_id', $this->tenantId())->findOrFail($id);
        $this->projectAuthorization->assertAllowed($request->user(), $project, 'project.view');
        $actor = $request->user();
        abort_unless($this->projectAuthorization->allows($actor, $project, 'project.member.assign'), 403, 'Project team assignment is not authorized.');
        $data = $request->validate([
            'person_id' => ['required', 'integer'],
            'member_role' => ['required', Rule::in(['coordinator', 'member', 'observer'])],
            'permission_slugs' => ['required', 'array', 'min:1'],
            'permission_slugs.*' => ['string', Rule::in(OrganizationProjectAuthorizationService::assignablePermissions())],
            'starts_on' => ['required', 'date', 'after_or_equal:today'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $grantablePermissions = $this->projectAuthorization->assignablePermissionsFor($actor, $project);
        abort_unless(array_diff(array_unique($data['permission_slugs']), $grantablePermissions) === [], 403,
            'A project member cannot delegate permissions beyond their own project authority.');
        $this->requirePersonInTenant((int) $data['person_id'], (int) $project->tenant_id);
        $member = DB::transaction(function () use ($request, $data, $project): OrganizationProjectMember {
            $locked = OrganizationProject::query()->where('tenant_id', $project->tenant_id)->lockForUpdate()->findOrFail($project->id);
            $overlap = OrganizationProjectMember::query()->where('tenant_id', $locked->tenant_id)
                ->where('project_id', $locked->id)->where('person_id', $data['person_id'])
                ->whereIn('status', ['active', 'scheduled'])->where(function ($q) use ($data): void {
                    $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $data['starts_on']);
                })->whereDate('starts_on', '<=', $data['ends_on'] ?? '9999-12-31')->exists();
            if ($overlap) {
                throw new ConflictHttpException('This person already has an overlapping active project assignment.');
            }
            $member = OrganizationProjectMember::query()->create([
                'tenant_id' => $locked->tenant_id, 'project_id' => $locked->id, 'person_id' => $data['person_id'],
                'member_role' => $data['member_role'], 'permission_slugs' => array_values(array_unique($data['permission_slugs'])),
                'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'] ?? null,
                'status' => $data['starts_on'] > now()->toDateString() ? 'scheduled' : 'active',
                'lifecycle_reason' => $data['reason'], 'created_by' => $request->user()->getAuthIdentifier(),
            ]);
            $this->projectAudit((int) $locked->tenant_id, $request, $locked, 'member_assigned', $data['reason'], null, $member->toArray());
            return $member;
        });
        return response()->json(['success' => true, 'data' => $member], 201);
    }


    public function endProjectMember(Request $request, int $id, int $memberId): JsonResponse
    {
        $project = OrganizationProject::query()->where('tenant_id', $this->tenantId())->findOrFail($id);
        $member = OrganizationProjectMember::query()->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)->findOrFail($memberId);
        $this->projectAuthorization->assertAllowed($request->user(), $project, 'project.member.assign');
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']]);
        DB::transaction(function () use ($request, $project, $member, $data): void {
            $locked = OrganizationProjectMember::query()->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)->lockForUpdate()->findOrFail($member->id);
            if (in_array($locked->member_role, ['manager', 'coordinator'], true)) {
                throw new ConflictHttpException('Project leadership assignments require a dedicated project leadership replacement workflow.');
            }
            if (!in_array($locked->status, ['active', 'scheduled'], true)) {
                throw new ConflictHttpException('Only active or scheduled project memberships can be ended.');
            }
            $before = $locked->toArray();
            $locked->status = 'ended';
            $locked->ends_on = $locked->starts_on->toDateString() > now()->toDateString()
                ? date('Y-m-d', strtotime($locked->starts_on->toDateString().' -1 day'))
                : now()->toDateString();
            $locked->lifecycle_reason = $data['reason'];
            $locked->save();
            $this->projectAudit((int) $project->tenant_id, $request, $project, 'member_ended', $data['reason'], $before, $locked->fresh()->toArray());
        });
        return response()->json(['success' => true, 'data' => ['id' => $memberId, 'status' => 'ended']]);
    }


    private function scopeUnitIds(int $unitId, int $tenantId): array
    {
        $ids = [];
        $currentId = $unitId;
        $visited = [];
        while ($currentId > 0 && !in_array($currentId, $visited, true)) {
            $visited[] = $currentId;
            $unit = OrganizationUnit::query()->where('tenant_id', $tenantId)->find($currentId);
            if (!$unit) {
                break;
            }
            $ids[] = (int) $unit->id;
            $currentId = (int) ($unit->parent_id ?? 0);
        }
        return $ids;
    }

    private function hasScopedPermission(User $user, int $unitId, string $permission): bool
    {
        $tenantId = $this->tenantId();
        $personId = Person::query()->where('user_id', $user->getAuthIdentifier())->value('id');
        if (!$personId) {
            return false;
        }
        $scopeIds = $this->scopeUnitIds($unitId, $tenantId);
        if ($scopeIds === []) {
            return false;
        }
        return OrganizationAssignment::query()->where('tenant_id', $tenantId)
            ->whereIn('organization_unit_id', $scopeIds)->where('person_id', $personId)
            ->whereIn('status', ['active', 'scheduled'])
            ->whereDate('starts_on', '<=', now()->toDateString())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()))
            ->whereHas('unit', fn ($q) => $q->where('status', 'active'))
            ->get()->contains(fn (OrganizationAssignment $assignment): bool => in_array($permission, $assignment->permission_slugs ?? [], true));
    }

    public function assignExecutiveScope(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $actor = $request->user();
        abort_unless($this->authorization->hasPermission('organization.assignment.manage', $actor, $tenantId), 403, 'Only a tenant organization administrator may appoint executive scope.');
        $data = $request->validate([
            'person_id' => ['required', 'integer'],
            'executive_role' => ['required', Rule::in(['ceo', 'coo'])],
            'organization_unit_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $person = $this->requirePersonInTenant((int) $data['person_id'], $tenantId);
        abort_unless($person->user_id, 422, 'An executive scope requires a linked user account.');
        $hasRole = DB::table('user_role_assignments as ura')
            ->join('roles', 'roles.id', '=', 'ura.role_id')
            ->where('ura.user_id', $person->user_id)
            ->where('roles.slug', $data['executive_role'])
            ->where('ura.scope_type', 'tenant')->where('ura.tenant_id', $tenantId)
            ->where('ura.status', 'active')->whereNull('ura.revoked_at')
            ->where(fn ($q) => $q->whereNull('ura.starts_at')->orWhere('ura.starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ura.expires_at')->orWhere('ura.expires_at', '>', now()))
            ->exists();
        abort_unless($hasRole, 422, 'The person must already hold the matching CEO or COO role profile.');
        $scopeUnit = OrganizationUnit::query()->where('tenant_id', $tenantId)
            ->whereKey($data['organization_unit_id'])->whereIn('unit_type', ['company', 'division', 'branch'])
            ->where('status', 'active')->firstOrFail();

        $assignment = DB::transaction(function () use ($request, $data, $tenantId, $person, $scopeUnit): OrganizationAssignment {
            $overlap = OrganizationAssignment::query()->where('tenant_id', $tenantId)
                ->where('organization_unit_id', $scopeUnit->id)->where('person_id', $person->id)
                ->where('assignment_type', 'executive_scope')->whereIn('status', ['active', 'scheduled'])
                ->where(function ($q) use ($data): void {
                    $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $data['starts_on']);
                })->whereDate('starts_on', '<=', $data['ends_on'] ?? '9999-12-31')->exists();
            if ($overlap) {
                throw new ConflictHttpException('An overlapping executive scope appointment already exists.');
            }
            $item = OrganizationAssignment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $scopeUnit->id,
                'person_id' => $person->id, 'assignment_type' => 'executive_scope',
                'permission_slugs' => self::EXECUTIVE_SCOPE_PERMISSIONS[$data['executive_role']],
                'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'] ?? null,
                'status' => $data['starts_on'] > now()->toDateString() ? 'scheduled' : 'active',
                'lifecycle_reason' => $data['reason'], 'created_by' => $request->user()->getAuthIdentifier(),
                'updated_by' => $request->user()->getAuthIdentifier(),
            ]);
            $this->audit($tenantId, $request->user(), 'executive_scope_assigned', $item->id, $data['reason'], null, $item->toArray(), $request->header('X-Request-ID'));
            return $item;
        });
        return response()->json(['success' => true, 'data' => $assignment], 201);
    }

    private function tenantId(): int
    {
        return (int) $this->tenantContext->requireTenant()->id;
    }

    private function authorizeAny(User $user, array $permissions): void
    {
        foreach ($permissions as $permission) {
            if ($this->authorization->hasPermission($permission, $user, $this->tenantId())) {
                return;
            }
        }
        abort(403, 'Organization access is not authorized.');
    }

    private function authorizeDepartment(User $user, int $unitId, string $permission): void
    {
        $tenantId = $this->tenantId();
        if ($this->authorization->hasPermission($permission, $user, $tenantId)) {
            return;
        }
        $personId = Person::query()->where('user_id', $user->getAuthIdentifier())->value('id');
        if (!$personId) {
            abort(403, 'A linked Person identity is required for department-scoped authorization.');
        }
        abort_unless($this->hasScopedPermission($user, $unitId, $permission), 403, 'The requested department-scoped permission is not assigned.');
    }

    private function requirePersonInTenant(int $personId, int $tenantId): Person
    {
        $hasAccess = PersonTenantAccess::query()->where('person_id', $personId)->where('tenant_id', $tenantId)
            ->where('status', 'active')->exists();
        if (!$hasAccess) {
            throw new NotFoundHttpException('Person is not available in the resolved tenant.');
        }
        return Person::query()->whereKey($personId)->firstOrFail();
    }

    private function audit(int $tenantId, User $actor, string $action, int $subjectId, string $reason, ?array $before, ?array $after, ?string $requestId): void
    {
        OrganizationAuditEvent::query()->create([
            'tenant_id' => $tenantId, 'actor_user_id' => $actor->getAuthIdentifier(),
            'subject_type' => 'assignment', 'subject_id' => $subjectId, 'action' => $action,
            'reason' => $reason, 'before_state' => $before, 'after_state' => $after,
            'request_id' => $requestId, 'created_at' => now(),
        ]);
    }

    private function projectAudit(int $tenantId, Request $request, OrganizationProject $project, string $action, string $reason, ?array $before, ?array $after): void
    {
        DB::table('organization_project_audit_events')->insert([
            'tenant_id' => $tenantId, 'actor_user_id' => $request->user()->getAuthIdentifier(),
            'project_id' => $project->id, 'action' => $action, 'reason' => $reason,
            'before_state' => $before ? json_encode($before, JSON_THROW_ON_ERROR) : null,
            'after_state' => $after ? json_encode($after, JSON_THROW_ON_ERROR) : null,
            'request_id' => $request->header('X-Request-ID'), 'created_at' => now(),
        ]);
    }
}
