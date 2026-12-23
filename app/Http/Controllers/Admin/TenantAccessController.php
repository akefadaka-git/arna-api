<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroup;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroupMembership;
use MaaleArna\Arna\Core\Tenancy\Services\TenantAccessAssignmentService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantEffectiveAccessResolver;

final class TenantAccessController extends Controller
{
    public function __construct(
        private readonly TenantContextService $tenantContext,
        private readonly TenantAccessAssignmentService $assignments,
        private readonly TenantEffectiveAccessResolver $resolver,
    ) {
    }

    public function groups(Request $request): JsonResponse
    {
        $tenant = $this->tenant();
        $page = DB::table('tenant_groups as g')
            ->where('g.tenant_id', $tenant->id)->whereNull('g.deleted_at')
            ->select('g.id', 'g.tenant_id', 'g.name', 'g.slug', 'g.is_active', 'g.created_at', 'g.updated_at')
            ->selectSub(function ($query) use ($tenant): void {
                $query->from('tenant_group_memberships as gm')
                    ->join('tenant_memberships as tm', function ($join): void {
                        $join->on('tm.tenant_id', '=', 'gm.tenant_id')->on('tm.user_id', '=', 'gm.user_id');
                    })
                    ->join('users as u', 'u.id', '=', 'gm.user_id')
                    ->whereColumn('gm.group_id', 'g.id')->where('gm.tenant_id', $tenant->id)
                    ->where('gm.status', 'active')->where('tm.status', 'active')
                    ->where('u.is_active', true)->whereNull('u.deleted_at');
                $this->applyValidity($query, 'gm');
                $query->selectRaw('COUNT(*)');
            }, 'active_memberships_count')
            ->orderBy('g.name')->paginate($this->perPage($request));

        return $this->ok($page);
    }

    public function showGroup(int $groupId): JsonResponse
    {
        $tenant = $this->tenant();
        $group = TenantGroup::query()->where('tenant_id', $tenant->id)->whereNull('deleted_at')->findOrFail($groupId);
        $members = DB::table('tenant_group_memberships as gm')
            ->join('tenant_memberships as tm', function ($join): void {
                $join->on('tm.tenant_id', '=', 'gm.tenant_id')->on('tm.user_id', '=', 'gm.user_id');
            })
            ->join('users as u', 'u.id', '=', 'gm.user_id')
            ->where('gm.tenant_id', $tenant->id)->where('gm.group_id', $group->id)
            ->where('gm.status', 'active')->where('tm.status', 'active')
            ->where('u.is_active', true)->whereNull('u.deleted_at');
        $this->applyValidity($members, 'gm');
        $members = $members->select('u.id', 'u.first_name_am', 'u.first_name_en', 'u.father_name_am',
            'u.father_name_en', 'u.grandfather_name_am', 'u.grandfather_name_en', 'u.email')->orderBy('u.id')->get();

        return $this->ok(['id' => (int) $group->id, 'tenant_id' => (int) $group->tenant_id,
            'name' => $group->name, 'slug' => $group->slug, 'is_active' => (bool) $group->is_active,
            'members' => $members]);
    }

    public function storeGroup(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'slug' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9][a-z0-9-]*$/']]);
        $group = $this->assignments->createGroup($request->user(), $data['name'], $data['slug']);

        return $this->created(['id' => (int) $group->id, 'tenant_id' => (int) $group->tenant_id,
            'name' => $group->name, 'slug' => $group->slug, 'is_active' => (bool) $group->is_active]);
    }

    public function storeGroupMember(Request $request, int $groupId): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer'], 'reason' => ['sometimes', 'string', 'min:5', 'max:1000'],
            'starts_at' => ['sometimes', 'date'], 'ends_at' => ['sometimes', 'nullable', 'date']]);
        $record = $this->assignments->addGroupMember($request->user(), $groupId, (int) $data['user_id'],
            $data['reason'] ?? 'Added through tenant access administration',
            $this->dateValue($data['starts_at'] ?? null), $this->dateValue($data['ends_at'] ?? null));

        return $this->created(['id' => (int) $record->id, 'tenant_id' => (int) $record->tenant_id,
            'group_id' => (int) $record->group_id, 'user_id' => (int) $record->user_id, 'status' => $record->status]);
    }

    public function revokeGroupMember(Request $request, int $groupId, int $userId): JsonResponse
    {
        $membership = TenantGroupMembership::query()->where('tenant_id', $this->tenant()->id)
            ->where('group_id', $groupId)->where('user_id', $userId)->where('status', 'active')->firstOrFail();
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $record = $this->assignments->revoke($request->user(), 'group_member', (int) $membership->id, $data['reason']);

        return $this->ok(['id' => (int) $record->id, 'status' => $record->status]);
    }

    public function storeGroupRole(Request $request, int $groupId): JsonResponse
    {
        $data = $request->validate(['role_id' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'starts_at' => ['sometimes', 'date'], 'ends_at' => ['sometimes', 'nullable', 'date']]);
        $record = $this->assignments->assignGroupRole($request->user(), $groupId, (int) $data['role_id'],
            $data['reason'], $this->dateValue($data['starts_at'] ?? null), $this->dateValue($data['ends_at'] ?? null));

        return $this->created(['id' => (int) $record->id, 'tenant_id' => (int) $record->tenant_id,
            'group_id' => (int) $record->group_id, 'role_id' => (int) $record->role_id, 'status' => $record->status]);
    }

    public function revokeGroupRole(Request $request, int $assignmentId): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $record = $this->assignments->revoke($request->user(), 'group_role', $assignmentId, $data['reason']);
        return $this->ok(['id' => (int) $record->id, 'status' => $record->status]);
    }

    public function revokeUserRole(Request $request, int $assignmentId): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $record = $this->assignments->revoke($request->user(), 'user_role', $assignmentId, $data['reason']);

        return $this->ok(['id' => (int) $record->id, 'status' => $record->status]);
    }

    public function revokeScopedPermission(Request $request, int $assignmentId): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $record = $this->assignments->revoke($request->user(), 'scoped_permission', $assignmentId, $data['reason']);

        return $this->ok(['id' => (int) $record->id, 'status' => $record->status]);
    }

    public function revokeTenantPolicy(Request $request, int $assignmentId): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $record = $this->assignments->revoke($request->user(), 'tenant_policy', $assignmentId, $data['reason']);

        return $this->ok(['id' => (int) $record->id, 'status' => $record->status]);
    }

    public function storeGroupPermission(Request $request, int $groupId): JsonResponse
    {
        $data = $request->validate(['permission_id' => ['required', 'integer'], 'scope_type' => ['sometimes', 'in:tenant'],
            'reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $record = $this->assignments->assignScopedPermission($request->user(), 'group', $groupId,
            (int) $data['permission_id'], $data['reason']);

        return $this->created(['id' => (int) $record->id, 'tenant_id' => (int) $record->tenant_id,
            'subject_type' => $record->subject_type, 'subject_id' => (int) $record->subject_id,
            'permission_id' => (int) $record->permission_id, 'scope_type' => $record->scope_type, 'status' => $record->status]);
    }

    public function roles(Request $request): JsonResponse
    {
        $tenantId = $this->tenant()->id;
        $query = DB::table('roles as r')->where('r.tenant_id', $tenantId)->where('r.scope', 'tenant')
            ->where('r.is_active', true)->whereNull('r.deleted_at')
            ->select('r.id', 'r.slug', 'r.name_am', 'r.name_en', 'r.description_am', 'r.description_en')
            ->selectSub(function ($sub) use ($tenantId): void {
                $sub->from('role_has_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                    ->whereColumn('rp.role_id', 'r.id')->where('p.scope', 'tenant')->where('p.tenant_id', $tenantId)
                    ->where('p.is_active', true)->whereNull('p.deleted_at')->selectRaw('COUNT(*)');
            }, 'permissions_count');
        $this->applySearch($query, $request->query('search'), ['r.slug', 'r.name_am', 'r.name_en']);
        return $this->ok($query->orderBy('r.slug')->paginate($this->perPage($request)));
    }

    public function showRole(int $roleId): JsonResponse
    {
        $tenantId = $this->tenant()->id;
        $role = DB::table('roles')->where('id', $roleId)->where('tenant_id', $tenantId)
            ->where('scope', 'tenant')->where('is_active', true)->whereNull('deleted_at')->first();
        abort_if($role === null, 404);
        $permissions = DB::table('role_has_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role_id', $roleId)->where('p.scope', 'tenant')->where('p.tenant_id', $tenantId)
            ->where('p.is_active', true)->whereNull('p.deleted_at')
            ->select('p.id', 'p.slug', 'p.name_am', 'p.name_en')->orderBy('p.slug')->get();

        return $this->ok(['id' => (int) $role->id, 'slug' => $role->slug, 'name_am' => $role->name_am,
            'name_en' => $role->name_en, 'permissions' => $permissions, 'permissions_count' => $permissions->count()]);
    }

    public function permissions(Request $request): JsonResponse
    {
        $tenantId = $this->tenant()->id;
        $query = DB::table('permissions')->where('tenant_id', $tenantId)->where('scope', 'tenant')
            ->where('is_active', true)->whereNull('deleted_at')
            ->select('id', 'slug', 'name_am', 'name_en', 'description_am', 'description_en');
        $this->applySearch($query, $request->query('search'), ['slug', 'name_am', 'name_en']);
        return $this->ok($query->orderBy('slug')->paginate($this->perPage($request)));
    }

    public function storeUserRole(Request $request, int $userId): JsonResponse
    {
        $data = $request->validate(['role_id' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'starts_at' => ['sometimes', 'date'], 'ends_at' => ['sometimes', 'nullable', 'date']]);
        $record = $this->assignments->assignUserRole($request->user(), $userId, (int) $data['role_id'],
            $data['reason'], $this->dateValue($data['starts_at'] ?? null), $this->dateValue($data['ends_at'] ?? null));
        return $this->created(['id' => (int) $record->id, 'user_id' => (int) $record->user_id,
            'role_id' => (int) $record->role_id, 'status' => $record->status]);
    }

    public function storeUserPermission(Request $request, int $userId): JsonResponse
    {
        $data = $request->validate(['permission_id' => ['required', 'integer'], 'scope_type' => ['sometimes', 'in:tenant'],
            'reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $record = $this->assignments->assignScopedPermission($request->user(), 'user', $userId,
            (int) $data['permission_id'], $data['reason']);
        return $this->created(['id' => (int) $record->id, 'subject_type' => $record->subject_type,
            'subject_id' => (int) $record->subject_id, 'permission_id' => (int) $record->permission_id, 'status' => $record->status]);
    }

    public function storePolicyRole(Request $request): JsonResponse
    {
        $data = $request->validate(['role_id' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $record = $this->assignments->assignTenantPolicy($request->user(), 'role', (int) $data['role_id'], $data['reason']);
        return $this->created(['id' => (int) $record->id, 'assignment_type' => $record->assignment_type,
            'role_id' => (int) $record->role_id, 'status' => $record->status]);
    }

    public function storePolicyPermission(Request $request): JsonResponse
    {
        $data = $request->validate(['permission_id' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $record = $this->assignments->assignTenantPolicy($request->user(), 'permission', (int) $data['permission_id'], $data['reason']);
        return $this->created(['id' => (int) $record->id, 'assignment_type' => $record->assignment_type,
            'permission_id' => (int) $record->permission_id, 'status' => $record->status]);
    }

    public function users(Request $request): JsonResponse
    {
        $tenantId = $this->tenant()->id;
        $query = DB::table('tenant_memberships as tm')->join('users as u', 'u.id', '=', 'tm.user_id')
            ->where('tm.tenant_id', $tenantId)->where('tm.status', 'active')
            ->where('u.is_active', true)->whereNull('u.deleted_at')
            ->select('u.id', 'u.first_name_am', 'u.father_name_am', 'u.grandfather_name_am',
                'u.first_name_en', 'u.father_name_en', 'u.grandfather_name_en', 'u.email');
        $this->applySearch($query, $request->query('search'), [
            'u.first_name_am', 'u.father_name_am', 'u.grandfather_name_am',
            'u.first_name_en', 'u.father_name_en', 'u.grandfather_name_en', 'u.email',
        ]);
        return $this->ok($query->orderBy('u.id')->paginate($this->perPage($request)));
    }

    public function showUser(int $userId): JsonResponse
    {
        $user = DB::table('tenant_memberships as tm')->join('users as u', 'u.id', '=', 'tm.user_id')
            ->where('tm.tenant_id', $this->tenant()->id)->where('tm.user_id', $userId)->where('tm.status', 'active')
            ->where('u.is_active', true)->whereNull('u.deleted_at')
            ->select('u.id', 'u.first_name_am', 'u.father_name_am', 'u.grandfather_name_am',
                'u.first_name_en', 'u.father_name_en', 'u.grandfather_name_en', 'u.email')->first();
        abort_if($user === null, 404);
        return $this->ok($user);
    }

    public function userAssignments(int $userId): JsonResponse
    {
        $tenantId = $this->tenant()->id;
        $user = User::query()->whereKey($userId)->where('is_active', true)->whereNull('deleted_at')->first();
        abort_if($user === null || ! DB::table('tenant_memberships')->where('tenant_id', $tenantId)
            ->where('user_id', $userId)->where('status', 'active')->exists(), 404);

        $resolved = $this->resolver->resolveForCurrentTenant($user);
        $roles = array_map(static fn (array $role): array => [
            'source_type' => $role['source_type'], 'role_id' => $role['id'],
            'assignment_id' => $role['source_id'], 'group_id' => $role['group_id'] ?? null,
        ], $resolved['roles']);
        $permissions = [];
        foreach ($resolved['permissions'] as $permission) {
            foreach ($permission['sources'] as $source) {
                $permissions[] = ['source_type' => $source['type'], 'permission_id' => $permission['id'],
                    'role_id' => $source['role_id'], 'assignment_id' => $source['id'], 'slug' => $permission['slug']];
            }
        }
        $groupQuery = DB::table('tenant_group_memberships as gm')->join('tenant_groups as g', 'g.id', '=', 'gm.group_id')
            ->where('gm.tenant_id', $tenantId)->where('gm.user_id', $userId)->where('gm.status', 'active')
            ->where('g.is_active', true)->whereNull('g.deleted_at');
        $this->applyValidity($groupQuery, 'gm');
        $groups = $groupQuery->select('g.id', 'g.slug')->get();

        return $this->ok(['roles' => $roles, 'permissions' => $permissions, 'groups' => $groups]);
    }

    public function auditHistory(Request $request): JsonResponse
    {
        $tenantId = (int) $this->tenant()->id;

        $history = DB::table('tenant_user_role_assignments')->where('tenant_id', $tenantId)
            ->selectRaw("'user_role' AS assignment_type, 'user' AS subject_type, user_id AS subject_id, NULL AS group_id, role_id, NULL AS permission_id, id, status, assigned_at, assigned_by, reason, valid_from, valid_until, revoked_at, revoked_by, revocation_reason, expired_at, created_at, updated_at")
            ->unionAll(DB::table('tenant_group_memberships')->where('tenant_id', $tenantId)
                ->selectRaw("'group_membership' AS assignment_type, 'user' AS subject_type, user_id AS subject_id, group_id, NULL AS role_id, NULL AS permission_id, id, status, assigned_at, assigned_by, reason, valid_from, valid_until, revoked_at, revoked_by, revocation_reason, expired_at, created_at, updated_at"))
            ->unionAll(DB::table('tenant_group_role_assignments')->where('tenant_id', $tenantId)
                ->selectRaw("'group_role' AS assignment_type, 'group' AS subject_type, group_id AS subject_id, group_id, role_id, NULL AS permission_id, id, status, assigned_at, assigned_by, reason, valid_from, valid_until, revoked_at, revoked_by, revocation_reason, expired_at, created_at, updated_at"))
            ->unionAll(DB::table('scoped_permission_assignments')->where('tenant_id', $tenantId)
                ->selectRaw("'scoped_permission' AS assignment_type, subject_type, subject_id, CASE WHEN subject_type = 'group' THEN subject_id ELSE NULL END AS group_id, NULL AS role_id, permission_id, id, status, assigned_at, assigned_by, reason, valid_from, valid_until, revoked_at, revoked_by, revocation_reason, expired_at, created_at, updated_at"))
            ->unionAll(DB::table('tenant_policy_assignments')->where('tenant_id', $tenantId)->where('assignment_type', 'role')
                ->selectRaw("'tenant_policy_role' AS assignment_type, 'tenant' AS subject_type, tenant_id AS subject_id, NULL AS group_id, role_id, NULL AS permission_id, id, status, assigned_at, assigned_by, reason, valid_from, valid_until, revoked_at, revoked_by, revocation_reason, expired_at, created_at, updated_at"))
            ->unionAll(DB::table('tenant_policy_assignments')->where('tenant_id', $tenantId)->where('assignment_type', 'permission')
                ->selectRaw("'tenant_policy_permission' AS assignment_type, 'tenant' AS subject_type, tenant_id AS subject_id, NULL AS group_id, NULL AS role_id, permission_id, id, status, assigned_at, assigned_by, reason, valid_from, valid_until, revoked_at, revoked_by, revocation_reason, expired_at, created_at, updated_at"));

        $query = DB::query()->fromSub($history, 'tenant_access_history');
        $query->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('assignment_type'), fn ($q, $type) => $q->where('assignment_type', $type))
            ->when($request->query('subject_type'), fn ($q, $type) => $q->where('subject_type', $type))
            ->when($request->query('subject_id'), fn ($q, $id) => $q->where('subject_id', (int) $id));

        $data = $request->validate([
            'status' => ['sometimes', 'in:active,revoked,expired'],
            'assignment_type' => ['sometimes', 'in:user_role,group_membership,group_role,scoped_permission,tenant_policy_role,tenant_policy_permission'],
            'subject_type' => ['sometimes', 'in:user,group,tenant'],
            'subject_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        // Rebuild the query only from validated filters; all rows remain tenant-scoped.
        $query = DB::query()->fromSub($history, 'tenant_access_history');
        foreach (['status', 'assignment_type', 'subject_type', 'subject_id'] as $filter) {
            if (array_key_exists($filter, $data)) {
                $query->where($filter, $data[$filter]);
            }
        }

        return $this->ok($query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 25)));
    }

    private function tenant(): Tenant
    {
        return $this->tenantContext->requireTenant();
    }

    private function applyValidity($query, string $alias): void
    {
        $query->where($alias.'.valid_from', '<=', now())
            ->where(fn ($q) => $q->whereNull($alias.'.valid_until')->orWhere($alias.'.valid_until', '>', now()));
    }

    private function applySearch($query, ?string $term, array $columns): void
    {
        if ($term === null || trim($term) === '') {
            return;
        }
        $like = '%'.addcslashes(trim($term), '%_\\').'%';
        $query->where(function ($nested) use ($columns, $like): void {
            foreach ($columns as $index => $column) {
                $clause = $column.' LIKE ? ESCAPE ?';
                $bindings = [$like, '\\'];
                $index === 0
                    ? $nested->whereRaw($clause, $bindings)
                    : $nested->orWhereRaw($clause, $bindings);
            }
        });
    }

    private function perPage(Request $request): int
    {
        return max(1, min(100, (int) $request->query('per_page', 25)));
    }

    private function dateValue(?string $value): ?\DateTimeInterface
    {
        return $value === null ? null : \Illuminate\Support\Carbon::parse($value);
    }

    private function ok(mixed $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'private, no-store');
    }

    private function created(mixed $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], 201)->header('Cache-Control', 'private, no-store');
    }
}
