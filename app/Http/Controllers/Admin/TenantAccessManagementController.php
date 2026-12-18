<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TenantAccessManagementRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\ScopedPermissionAssignment;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroup;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroupRoleAssignment;
use MaaleArna\Arna\Core\Tenancy\Services\TenantGroupLifecycleService;

final class TenantAccessManagementController extends Controller
{
    public function __construct(private readonly TenantGroupLifecycleService $lifecycle) {}

    public function overview(): JsonResponse
    {
        $tenantId = $this->tenantId();
        return $this->ok([
            'users' => DB::table('tenant_memberships')->where('tenant_id', $tenantId)->where('status', 'active')->count(),
            'groups' => TenantGroup::query()->where('tenant_id', $tenantId)->where('is_active', true)->count(),
            'active_user_role_assignments' => DB::table('tenant_user_role_assignments')->where('tenant_id', $tenantId)->where('status', 'active')->count(),
            'active_group_role_assignments' => DB::table('tenant_group_role_assignments')->where('tenant_id', $tenantId)->where('status', 'active')->count(),
            'active_permission_overrides' => ScopedPermissionAssignment::query()->where('tenant_id', $tenantId)->whereNull('revoked_at')->count(),
        ]);
    }

    public function users(Request $request): JsonResponse
    {
        $filters = $request->validate(['search' => ['sometimes', 'string', 'max:160'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $tenantId = $this->tenantId();
        $query = User::query()->where('is_active', true)->whereHas('memberships', fn ($q) => $q->where('tenant_id', $tenantId)->where('status', 'active'));
        if (!empty($filters['search'])) {
            $term = '%'.addcslashes($filters['search'], '%_\\').'%';
            $query->where(fn ($q) => $q->where('email', 'like', $term)->orWhere('name', 'like', $term));
        }
        return $this->ok($query->orderBy('id')->paginate($filters['per_page'] ?? 25)->through(fn (User $u) => $this->userResource($u)));
    }

    public function showUser(int $userId): JsonResponse
    {
        $user = $this->tenantUser($userId);
        return $this->ok(['user' => $this->userResource($user), 'roles' => DB::table('tenant_user_role_assignments as a')->join('roles as r', 'r.id', '=', 'a.role_id')->where('a.tenant_id', $this->tenantId())->where('a.user_id', $userId)->where('a.status', 'active')->where('r.scope', 'tenant')->where('r.tenant_id', $this->tenantId())->whereNull('r.deleted_at')->select('a.id as assignment_id', 'r.id', 'r.name_en', 'r.name_am', 'r.slug', 'a.reason', 'a.starts_at', 'a.ends_at')->get(), 'permissions' => ScopedPermissionAssignment::query()->where('tenant_id', $this->tenantId())->where('subject_type', 'user')->where('subject_id', $userId)->whereNull('revoked_at')->get(['id','permission_id','scope_type','scope_id','reason','starts_at','ends_at'])]);
    }

    public function groups(Request $request): JsonResponse
    {
        $filters = $request->validate(['search' => ['sometimes', 'string', 'max:160'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $query = TenantGroup::query()->where('tenant_id', $this->tenantId())->withCount(['activeMemberships', 'activeRoleAssignments']);
        if (!empty($filters['search'])) $query->where(fn ($q) => $q->where('name', 'like', '%'.addcslashes($filters['search'], '%_\\').'%')->orWhere('slug', 'like', '%'.addcslashes($filters['search'], '%_\\').'%'));
        return $this->ok($query->orderBy('name')->paginate($filters['per_page'] ?? 25));
    }

    public function createGroup(TenantAccessManagementRequest $request): JsonResponse
    {
        $tenant = $this->tenant();
        $data = $request->validated();
        $group = $this->lifecycle->createGroup($tenant, $request->user(), $data);
        return $this->ok($group->only(['id','tenant_id','name','slug','description','is_active','created_at']), 201);
    }

    public function showGroup(int $groupId): JsonResponse
    {
        $group = $this->tenantGroup($groupId);
        return $this->ok(['group' => $group, 'members' => DB::table('tenant_group_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.tenant_id', $this->tenantId())->where('m.group_id', $groupId)->where('m.status', 'active')->orderBy('u.id')->get(['u.id','u.name','u.email','m.joined_at']), 'roles' => DB::table('tenant_group_role_assignments as a')->join('roles as r', 'r.id', '=', 'a.role_id')->where('a.tenant_id', $this->tenantId())->where('a.group_id', $groupId)->where('a.status', 'active')->where('r.scope', 'tenant')->where('r.tenant_id', $this->tenantId())->whereNull('r.deleted_at')->get(['a.id as assignment_id','r.id','r.name_en','r.name_am','r.slug','a.reason','a.starts_at','a.ends_at']), 'permissions' => ScopedPermissionAssignment::query()->where('tenant_id', $this->tenantId())->where('subject_type', 'group')->where('subject_id', $groupId)->whereNull('revoked_at')->get(['id','permission_id','scope_type','scope_id','reason'])]);
    }

    public function deactivateGroup(TenantAccessManagementRequest $request, int $groupId): JsonResponse
    {
        $this->lifecycle->deactivateGroup($this->tenantGroup($groupId), $request->user(), $request->validated()['reason']);
        return $this->ok(['id' => $groupId, 'is_active' => false]);
    }

    public function addMember(TenantAccessManagementRequest $request, int $groupId): JsonResponse
    {
        $group = $this->tenantGroup($groupId);
        $user = $this->tenantUser((int) $request->validated()['user_id']);
        $membership = $this->lifecycle->addMember($group, $user, $request->user());
        return $this->ok($membership->only(['id','tenant_id','group_id','user_id','status','joined_at']), 201);
    }

    public function revokeMember(TenantAccessManagementRequest $request, int $groupId, int $userId): JsonResponse
    {
        $this->lifecycle->revokeMember($this->tenantGroup($groupId), $this->tenantUser($userId), $request->user(), $request->validated()['reason']);
        return $this->ok(['group_id' => $groupId, 'user_id' => $userId, 'status' => 'revoked']);
    }

    public function assignRoleToGroup(TenantAccessManagementRequest $request, int $groupId): JsonResponse
    {
        $data = $request->validated(); $group = $this->tenantGroup($groupId); $role = $this->tenantRole((int) $data['role_id']);
        $assignment = $this->lifecycle->assignRoleToGroup($group, $role, $request->user(), $data['reason'], $data['starts_at'] ?? null, $data['ends_at'] ?? null);
        return $this->ok($assignment->only(['id','tenant_id','group_id','role_id','status','reason','starts_at','ends_at']), 201);
    }

    public function revokeGroupRole(TenantAccessManagementRequest $request, int $assignmentId): JsonResponse
    {
        $assignment = TenantGroupRoleAssignment::query()->where('tenant_id', $this->tenantId())->whereKey($assignmentId)->firstOrFail();
        $this->lifecycle->revokeGroupRoleAssignment($assignment, $request->user(), $request->validated()['reason']);
        return $this->ok(['id' => $assignmentId, 'status' => 'revoked']);
    }

    public function assignRoleToUser(TenantAccessManagementRequest $request, int $userId): JsonResponse
    {
        $data = $request->validated();
        $assignment = $this->lifecycle->assignRoleToUser($this->tenant(), $this->tenantUser($userId), $this->tenantRole((int) $data['role_id']), $request->user(), $data['reason']);
        return $this->ok($assignment->only(['id','tenant_id','user_id','role_id','status','reason']), 201);
    }

    public function userAssignments(int $userId): JsonResponse
    {
        $this->tenantUser($userId);
        $tenantId = $this->tenantId();
        return $this->ok([
            'roles' => DB::table('tenant_user_role_assignments as a')->join('roles as r', 'r.id', '=', 'a.role_id')
                ->where('a.tenant_id', $tenantId)->where('a.user_id', $userId)->where('a.status', 'active')->where('r.scope', 'tenant')->where('r.tenant_id', $tenantId)->whereNull('r.deleted_at')
                ->get(['a.id as assignment_id','r.id as role_id','r.name_en','r.name_am','r.slug','a.reason','a.starts_at','a.ends_at']),
            'permissions' => ScopedPermissionAssignment::query()->where('tenant_id', $tenantId)->where('subject_type', 'user')
                ->where('subject_id', $userId)->whereNull('revoked_at')
                ->get(['id','permission_id','scope_type','scope_id','reason','starts_at','ends_at']),
            'groups' => DB::table('tenant_group_memberships as m')->join('tenant_groups as g', 'g.id', '=', 'm.group_id')
                ->where('m.tenant_id', $tenantId)->where('m.user_id', $userId)->where('m.status', 'active')
                ->where('g.is_active', true)->whereNull('g.deleted_at')->get(['g.id','g.name','g.slug','m.joined_at']),
        ]);
    }

    public function grantPermissionToUser(TenantAccessManagementRequest $request, int $userId): JsonResponse
    {
        $data = $request->validated();
        $assignment = $this->lifecycle->grantScopedPermissionToUser($this->tenant(), $this->tenantUser($userId), $this->tenantPermission((int) $data['permission_id']), $request->user(), $data['scope_type'], isset($data['scope_id']) ? (int) $data['scope_id'] : (int) $this->tenantId(), $data['reason']);
        return $this->ok($assignment->only(['id','tenant_id','subject_type','subject_id','permission_id','scope_type','scope_id','reason']), 201);
    }

    public function grantPermissionToGroup(TenantAccessManagementRequest $request, int $groupId): JsonResponse
    {
        $data = $request->validated();
        $assignment = $this->lifecycle->grantScopedPermissionToGroup($this->tenantGroup($groupId), $this->tenantPermission((int) $data['permission_id']), $request->user(), $data['scope_type'], isset($data['scope_id']) ? (int) $data['scope_id'] : (int) $this->tenantId(), $data['reason']);
        return $this->ok($assignment->only(['id','tenant_id','subject_type','subject_id','permission_id','scope_type','scope_id','reason']), 201);
    }

    public function roles(Request $request): JsonResponse
    {
        $filters = $request->validate(['search' => ['sometimes','string','max:160'], 'per_page' => ['sometimes','integer','min:1','max:100']]);
        $query = Role::query()->where('scope','tenant')->where('tenant_id',$this->tenantId())->where('is_active',true)->withCount(['permissions' => fn ($q) => $q->where('permissions.scope', 'tenant')->where('permissions.is_active', true)->where(fn ($scope) => $scope->whereNull('permissions.tenant_id')->orWhere('permissions.tenant_id', $this->tenantId()))]);
        if (!empty($filters['search'])) {
            $term = '%'.addcslashes($filters['search'], '%_\\').'%';
            $query->where(fn ($q) => $q->where('name_en', 'like', $term)->orWhere('name_am', 'like', $term)->orWhere('slug', 'like', $term));
        }
        return $this->ok($query->orderBy('name_en')->paginate($filters['per_page'] ?? 25));
    }

    public function showRole(int $roleId): JsonResponse
    {
        $role = $this->tenantRole($roleId); $role->load(['permissions' => fn($q)=>$q->where('permissions.scope','tenant')->where('permissions.is_active',true)->where(fn($scope)=>$scope->whereNull('permissions.tenant_id')->orWhere('permissions.tenant_id',$this->tenantId()))]);
        return $this->ok($role);
    }

    public function permissions(Request $request): JsonResponse
    {
        $filters = $request->validate(['search' => ['sometimes','string','max:160'], 'per_page' => ['sometimes','integer','min:1','max:100']]);
        $query = Permission::query()->where('scope','tenant')->where(function($q){$q->whereNull('tenant_id')->orWhere('tenant_id',$this->tenantId());})->where('is_active',true);
        if (!empty($filters['search'])) {
            $term = '%'.addcslashes($filters['search'], '%_\\').'%';
            $query->where(fn ($q) => $q->where('name_en', 'like', $term)->orWhere('name_am', 'like', $term)->orWhere('slug', 'like', $term));
        }
        return $this->ok($query->orderBy('slug')->paginate($filters['per_page'] ?? 25));
    }

    public function showPermission(int $permissionId): JsonResponse { return $this->ok($this->tenantPermission($permissionId)); }

    public function assignTenantRolePolicy(TenantAccessManagementRequest $request): JsonResponse
    {
        $data=$request->validated(); $policy=$this->lifecycle->assignTenantRolePolicy($this->tenant(),$this->tenantRole((int)$data['role_id']),$request->user(),$data['reason']);
        return $this->ok($policy->only(['id','tenant_id','assignment_type','role_id','status','reason']),201);
    }

    public function grantTenantPermissionPolicy(TenantAccessManagementRequest $request): JsonResponse
    {
        $data=$request->validated(); $policy=$this->lifecycle->grantTenantPermissionPolicy($this->tenant(),$this->tenantPermission((int)$data['permission_id']),$request->user(),$data['reason']);
        return $this->ok($policy->only(['id','tenant_id','assignment_type','permission_id','status','reason']),201);
    }

    public function auditEvents(Request $request): JsonResponse
    {
        $filters=$request->validate(['per_page'=>['sometimes','integer','min:1','max:100']]);
        return $this->ok(DB::table('access_assignment_events')->where('tenant_id',$this->tenantId())->orderByDesc('created_at')->orderByDesc('id')->paginate($filters['per_page']??25)->through(fn ($row) => (array) $row));
    }

    private function tenant(): Tenant { $tenant=arna_tenant(); abort_if($tenant===null,400,'A tenant context is required.'); return $tenant; }
    private function tenantId(): int { return (int) $this->tenant()->id; }
    private function tenantGroup(int $id): TenantGroup { return TenantGroup::query()->where('tenant_id',$this->tenantId())->whereKey($id)->whereNull('deleted_at')->firstOrFail(); }
    private function tenantUser(int $id): User { return User::query()->whereKey($id)->where('is_active',true)->whereHas('memberships',fn($q)=>$q->where('tenant_id',$this->tenantId())->where('status','active'))->firstOrFail(); }
    private function tenantRole(int $id): Role { return Role::query()->whereKey($id)->where('scope','tenant')->where('tenant_id',$this->tenantId())->where('is_active',true)->firstOrFail(); }
    private function tenantPermission(int $id): Permission { return Permission::query()->whereKey($id)->where('scope','tenant')->where('is_active',true)->where(fn($q)=>$q->whereNull('tenant_id')->orWhere('tenant_id',$this->tenantId()))->firstOrFail(); }
    private function userResource(User $user): array { return ['id'=>(int)$user->id,'name'=>$user->name,'email'=>$user->email,'is_active'=>(bool)$user->is_active]; }
    private function ok(mixed $data, int $status=200): JsonResponse { return response()->json(['success'=>true,'data'=>$data],$status)->header('Cache-Control','private, no-store'); }
}
