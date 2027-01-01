<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Audit\Models\AuditLog;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PlatformAuthorizationMatrixController extends Controller
{
    private const PROTECTED_ROLE_SLUGS = ['super_admin'];

    public function roles(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:150'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $page = Role::query()
            ->whereNull('tenant_id')
            ->whereNull('deleted_at')
            ->withCount(['permissions', 'users'])
            ->when($data['search'] ?? null, fn ($q, string $term) => $q->where(fn ($nested) =>
                $nested->where('name_en', 'like', '%'.$term.'%')
                    ->orWhere('name_am', 'like', '%'.$term.'%')
                    ->orWhere('slug', 'like', '%'.$term.'%')))
            ->orderBy('scope')->orderBy('name_en')
            ->paginate($data['per_page'] ?? 50);

        return $this->ok($page);
    }

    public function permissions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'category' => ['nullable', 'string', 'max:100'],
            'scope' => ['nullable', 'in:global,tenant,application'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = Permission::query()->whereNull('deleted_at')->where('is_active', true)
            ->when($data['search'] ?? null, fn ($q, string $term) => $q->where(fn ($nested) =>
                $nested->where('name_en', 'like', '%'.$term.'%')
                    ->orWhere('name_am', 'like', '%'.$term.'%')
                    ->orWhere('slug', 'like', '%'.$term.'%')))
            ->when($data['category'] ?? null, fn ($q, string $value) => $q->where('category', $value))
            ->when($data['scope'] ?? null, fn ($q, string $value) => $q->where('scope', $value))
            ->orderBy('category')->orderBy('slug')->paginate($data['per_page'] ?? 100);

        return $this->ok($page);
    }

    public function storeRole(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $data = $request->validate([
            'slug' => ['required', 'string', 'max:100', 'regex:/^custom_[a-z0-9_]{2,90}$/', 'unique:roles,slug'],
            'name_en' => ['required', 'string', 'max:150'],
            'name_am' => ['nullable', 'string', 'max:150'],
            'description_en' => ['nullable', 'string', 'max:255'],
            'description_am' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ]);

        return DB::transaction(function () use ($actor, $data): JsonResponse {
            $role = Role::query()->create([
                'slug' => $data['slug'],
                'name_en' => $data['name_en'],
                'name_am' => $data['name_am'] ?? null,
                'description_en' => $data['description_en'] ?? null,
                'description_am' => $data['description_am'] ?? null,
                'scope' => 'platform',
                'tenant_id' => null,
                'application_id' => null,
                'is_active' => true,
            ]);
            $this->audit($actor, 'authorization.matrix.role_created', $role, [
                'reason' => $data['reason'],
                'role' => $role->only(['slug', 'name_en', 'name_am', 'scope']),
            ]);

            return $this->ok($role, 201);
        });
    }

    public function updateRole(Request $request, int $role): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $data = $request->validate([
            'name_en' => ['sometimes', 'required', 'string', 'max:150'],
            'name_am' => ['sometimes', 'nullable', 'string', 'max:150'],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description_am' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ]);

        return DB::transaction(function () use ($actor, $role, $data): JsonResponse {
            $model = $this->platformRole($role, true);
            abort_unless(str_starts_with($model->slug, 'custom_'), 403, 'Canonical roles are protected from metadata edits in this console.');
            $before = $model->only(['name_en', 'name_am', 'description_en', 'description_am', 'is_active']);
            $model->fill(array_intersect_key($data, array_flip([
                'name_en', 'name_am', 'description_en', 'description_am', 'is_active',
            ])));
            $model->save();
            $this->audit($actor, 'authorization.matrix.role_updated', $model, [
                'reason' => $data['reason'],
                'before' => $before,
                'after' => $model->only(['name_en', 'name_am', 'description_en', 'description_am', 'is_active']),
            ]);

            return $this->ok($model->refresh());
        });
    }

    public function showRole(int $role): JsonResponse
    {
        $model = $this->platformRole($role);
        $permissions = $model->permissions()->where('permissions.is_active', true)
            ->orderBy('permissions.category')->orderBy('permissions.slug')->get()
            ->map(fn (Permission $permission): array => $this->permissionPayload($permission));

        return $this->ok([
            'role' => $model,
            'permissions' => $permissions,
            'protected' => in_array($model->slug, self::PROTECTED_ROLE_SLUGS, true),
        ]);
    }

    public function users(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'in:all,active,inactive'],
        ]);
        $page = User::query()
            ->with(['roles:id,slug,name_en'])
            ->withCount(['roles as role_count', 'memberships as membership_count'])
            ->withCount(['memberships as active_memberships_count' => fn ($q) => $q->where('status', 'active')])
            ->when(($data['status'] ?? 'all') === 'active', fn ($q) => $q->where('is_active', true))
            ->when(($data['status'] ?? 'all') === 'inactive', fn ($q) => $q->where('is_active', false))
            ->when($data['search'] ?? null, fn ($q, string $term) => $q->where(fn ($nested) =>
                $nested->where('email', 'like', '%'.$term.'%')
                    ->orWhere('username', 'like', '%'.$term.'%')
                    ->orWhere('first_name_en', 'like', '%'.$term.'%')
                    ->orWhere('first_name_am', 'like', '%'.$term.'%')))
            ->orderBy('email')->paginate(50);

        return $this->ok($page);
    }

    public function tenants(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'in:all,active,inactive'],
        ]);
        $query = DB::table('tenants')
            ->leftJoin('tenant_memberships as memberships', 'memberships.tenant_id', '=', 'tenants.id')
            ->select([
                'tenants.id', 'tenants.name_am', 'tenants.name_en', 'tenants.slug',
                'tenants.domain', 'tenants.is_active',
            ])
            ->selectRaw('COUNT(memberships.id) as membership_count')
            ->selectRaw("SUM(CASE WHEN memberships.status = 'active' THEN 1 ELSE 0 END) as active_memberships_count")
            ->when(($data['status'] ?? 'all') === 'active', fn ($q) => $q->where('tenants.is_active', true))
            ->when(($data['status'] ?? 'all') === 'inactive', fn ($q) => $q->where('tenants.is_active', false))
            ->when($data['search'] ?? null, fn ($q, string $term) => $q->where(fn ($nested) =>
                $nested->where('tenants.name_en', 'like', '%'.$term.'%')
                    ->orWhere('tenants.name_am', 'like', '%'.$term.'%')
                    ->orWhere('tenants.slug', 'like', '%'.$term.'%')))
            ->groupBy('tenants.id', 'tenants.name_am', 'tenants.name_en', 'tenants.slug', 'tenants.domain', 'tenants.is_active')
            ->orderBy('tenants.name_en');

        return $this->ok($query->paginate(50));
    }

    public function assignUserRole(Request $request, int $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $data = $request->validate([
            'role_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ]);
        abort_unless((int) $actor->id !== $user, 403, 'Administrators cannot assign roles to themselves.');

        return DB::transaction(function () use ($actor, $user, $data): JsonResponse {
            $target = User::query()->where('is_active', true)->findOrFail($user);
            $role = $this->assignablePlatformRole((int) $data['role_id']);
            abort_unless(!in_array($role->slug, self::PROTECTED_ROLE_SLUGS, true), 403, 'The super administrator role cannot be assigned through this console.');

            $rolePermissionIds = $role->permissions()->where('permissions.is_active', true)->pluck('permissions.id')->map(fn ($id) => (int) $id);
            $delegable = $this->effectivePermissionIds($actor);
            foreach ($rolePermissionIds as $permissionId) {
                abort_unless(in_array($permissionId, $delegable, true), 403, 'You cannot assign a role containing permissions you do not hold.');
            }

            $target->roles()->syncWithoutDetaching([
                $role->id => ['assigned_at' => now(), 'assigned_by' => $actor->id],
            ]);
            $this->audit($actor, 'authorization.matrix.user_role_assigned', $role, [
                'target_user_id' => $target->id,
                'reason' => $data['reason'],
            ]);

            return $this->ok(['user_id' => $target->id, 'role_id' => $role->id, 'assigned' => true], 201);
        });
    }

    public function revokeUserRole(Request $request, int $user, int $role): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $data = $request->validate(['reason' => ['required', 'string', 'min:8', 'max:1000']]);
        abort_unless((int) $actor->id !== $user, 403, 'Administrators cannot change their own role assignments.');

        return DB::transaction(function () use ($actor, $user, $role, $data): JsonResponse {
            $target = User::query()->findOrFail($user);
            $roleModel = $this->platformRole($role, true);
            abort_unless(!in_array($roleModel->slug, self::PROTECTED_ROLE_SLUGS, true), 403, 'The super administrator role cannot be changed through this console.');
            $target->roles()->detach($roleModel->id);
            $this->audit($actor, 'authorization.matrix.user_role_revoked', $roleModel, [
                'target_user_id' => $target->id,
                'reason' => $data['reason'],
            ]);

            return $this->ok(['user_id' => $target->id, 'role_id' => $roleModel->id, 'revoked' => true]);
        });
    }

    public function propose(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $data = $request->validate([
            'role_id' => ['required', 'integer', 'min:1'],
            'permission_ids' => ['present', 'array', 'max:1000'],
            'permission_ids.*' => ['integer', 'distinct', 'min:1'],
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ]);

        return DB::transaction(function () use ($actor, $data): JsonResponse {
            $role = $this->platformRole((int) $data['role_id'], true);
            abort_unless(!in_array($role->slug, self::PROTECTED_ROLE_SLUGS, true), 403, 'The super administrator role is immutable.');

            $requested = collect($data['permission_ids'])->map(fn ($id) => (int) $id)->unique()->sort()->values();
            $permissions = Permission::query()->whereIn('id', $requested)->where('is_active', true)->get()->keyBy('id');
            abort_unless($permissions->count() === $requested->count(), 422, 'Every selected permission must exist and be active.');

            $before = $role->permissions()->pluck('permissions.id')->map(fn ($id) => (int) $id)->sort()->values();
            $beforeProtected = $permissions->filter(fn (Permission $p) => $p->is_system)->keys()->map(fn ($id) => (int) $id);
            $currentProtected = $role->permissions()->where('permissions.is_system', true)->pluck('permissions.id')->map(fn ($id) => (int) $id);
            abort_unless($beforeProtected->sort()->values()->all() === $currentProtected->sort()->values()->all(), 422, 'Protected system permissions cannot be added or removed in this editor.');

            $added = $requested->diff($before)->values();
            $delegable = $this->effectivePermissionIds($actor);
            foreach ($added as $permissionId) {
                abort_unless(in_array((int) $permissionId, $delegable, true), 403, 'You cannot delegate a permission you do not currently hold.');
            }

            $version = ((int) DB::table('authorization_matrix_change_sets')->where('role_id', $role->id)->max('version')) + 1;
            $scopeSnapshot = $permissions->map(fn (Permission $p): array => [
                'permission_id' => (int) $p->id,
                'slug' => $p->slug,
                'catalogue_scope' => $p->scope,
                'data_scope' => $this->dataScope($p),
                'is_system' => (bool) $p->is_system,
            ])->values()->all();

            $id = DB::table('authorization_matrix_change_sets')->insertGetId([
                'version' => $version,
                'role_id' => $role->id,
                'proposed_by' => $actor->id,
                'status' => 'pending_approval',
                'reason' => $data['reason'],
                'before_permission_ids' => json_encode($before->all(), JSON_THROW_ON_ERROR),
                'proposed_permission_ids' => json_encode($requested->all(), JSON_THROW_ON_ERROR),
                'scope_snapshot' => json_encode($scopeSnapshot, JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit($actor, 'authorization.matrix.proposed', $role, [
                'version' => $version,
                'reason' => $data['reason'],
                'before_permission_ids' => $before->all(),
                'proposed_permission_ids' => $requested->all(),
                'scope_snapshot' => $scopeSnapshot,
            ]);

            return $this->ok(['change_set_id' => $id, 'version' => $version, 'status' => 'pending_approval'], 201);
        });
    }

    public function approve(Request $request, int $changeSet): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $data = $request->validate(['reason' => ['required', 'string', 'min:8', 'max:1000']]);

        return DB::transaction(function () use ($actor, $changeSet, $data): JsonResponse {
            $proposal = DB::table('authorization_matrix_change_sets')->where('id', $changeSet)->lockForUpdate()->first();
            abort_unless($proposal !== null && $proposal->status === 'pending_approval', 404, 'Pending change set not found.');
            abort_unless((int) $proposal->proposed_by !== (int) $actor->id, 403, 'The proposer cannot approve their own change.');
            $role = $this->platformRole((int) $proposal->role_id, true);
            abort_unless(!in_array($role->slug, self::PROTECTED_ROLE_SLUGS, true), 403, 'Protected role changes are not publishable.');
            $this->assertUnchanged($role, json_decode($proposal->before_permission_ids, true, 512, JSON_THROW_ON_ERROR));

            DB::table('authorization_matrix_change_sets')->where('id', $changeSet)->update([
                'status' => 'approved',
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit($actor, 'authorization.matrix.approved', $role, [
                'change_set_id' => $changeSet,
                'version' => $proposal->version,
                'reason' => $data['reason'],
            ]);

            return $this->ok(['change_set_id' => $changeSet, 'status' => 'approved']);
        });
    }

    public function publish(Request $request, int $changeSet): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        return DB::transaction(function () use ($actor, $changeSet): JsonResponse {
            $proposal = DB::table('authorization_matrix_change_sets')->where('id', $changeSet)->lockForUpdate()->first();
            abort_unless($proposal !== null && $proposal->status === 'approved', 404, 'Approved change set not found.');
            abort_unless((int) $proposal->proposed_by !== (int) $actor->id, 403, 'The proposer cannot publish their own change.');
            $role = $this->platformRole((int) $proposal->role_id, true);
            abort_unless(!in_array($role->slug, self::PROTECTED_ROLE_SLUGS, true), 403, 'Protected role changes are not publishable.');
            $this->assertUnchanged($role, json_decode($proposal->before_permission_ids, true, 512, JSON_THROW_ON_ERROR));

            $permissionIds = json_decode($proposal->proposed_permission_ids, true, 512, JSON_THROW_ON_ERROR);
            $permissions = Permission::query()->whereIn('id', $permissionIds)->where('is_active', true)->get();
            abort_unless($permissions->count() === count($permissionIds), 409, 'A permission changed after this proposal; create a new version.');
            $currentProtected = $role->permissions()->where('permissions.is_system', true)->pluck('permissions.id')->map(fn ($id) => (int) $id)->sort()->values();
            $nextProtected = $permissions->where('is_system', true)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values();
            abort_unless($currentProtected->all() === $nextProtected->all(), 422, 'Protected system permissions cannot be changed.');

            $role->syncPermissions($permissionIds);
            DB::table('authorization_matrix_change_sets')->where('id', $changeSet)->update([
                'status' => 'published',
                'published_by' => $actor->id,
                'published_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit($actor, 'authorization.matrix.published', $role, [
                'change_set_id' => $changeSet,
                'version' => $proposal->version,
                'before_permission_ids' => json_decode($proposal->before_permission_ids, true, 512, JSON_THROW_ON_ERROR),
                'published_permission_ids' => $permissionIds,
            ]);

            return $this->ok(['change_set_id' => $changeSet, 'version' => $proposal->version, 'status' => 'published']);
        });
    }

    public function changeSets(): JsonResponse
    {
        $rows = DB::table('authorization_matrix_change_sets as changes')
            ->join('roles', 'roles.id', '=', 'changes.role_id')
            ->join('users as proposer', 'proposer.id', '=', 'changes.proposed_by')
            ->leftJoin('users as approver', 'approver.id', '=', 'changes.approved_by')
            ->leftJoin('users as publisher', 'publisher.id', '=', 'changes.published_by')
            ->orderByDesc('changes.id')->limit(100)
            ->get([
                'changes.id', 'changes.version', 'changes.status', 'changes.reason',
                'changes.before_permission_ids', 'changes.proposed_permission_ids',
                'changes.scope_snapshot', 'changes.proposed_by', 'changes.approved_by',
                'changes.published_by', 'changes.approved_at', 'changes.published_at',
                'changes.created_at', 'roles.slug as role_slug', 'roles.name_en as role_name',
                'proposer.email as proposer_email', 'approver.email as approver_email',
                'publisher.email as publisher_email',
            ]);

        return $this->ok($rows);
    }

    public function auditTrail(): JsonResponse
    {
        $rows = AuditLog::query()->whereNull('tenant_id')
            ->where('action', 'like', 'authorization.matrix.%')
            ->latest('id')->limit(100)->get();

        return $this->ok($rows);
    }

    private function platformRole(int $id, bool $lock = false): Role
    {
        $query = Role::query()->where('scope', 'platform')->whereNull('tenant_id')->whereNull('application_id')->whereNull('deleted_at')->where('id', $id);
        if ($lock) $query->lockForUpdate();
        return $query->firstOrFail();
    }

    private function assignablePlatformRole(int $id): Role
    {
        return Role::query()
            ->where('id', $id)
            ->where('scope', 'platform')
            ->whereNull('tenant_id')
            ->whereNull('application_id')
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->firstOrFail();
    }

    /** @return list<int> */
    private function effectivePermissionIds(User $actor): array
    {
        $direct = $actor->permissions()
            ->where('permissions.is_active', true)
            ->pluck('permissions.id')
            ->map(fn ($id) => (int) $id);
        $inherited = $actor->roles()
            ->where('roles.scope', 'platform')
            ->whereNull('roles.tenant_id')
            ->whereNull('roles.application_id')
            ->where('roles.is_active', true)
            ->with(['permissions' => fn ($query) => $query->where('permissions.is_active', true)])
            ->get()
            ->flatMap(fn (Role $role) => $role->permissions->pluck('id')->map(fn ($id) => (int) $id));
        return $direct->merge($inherited)->unique()->values()->all();
    }

    private function assertUnchanged(Role $role, array $expected): void
    {
        $actual = $role->permissions()->pluck('permissions.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $expected = collect($expected)->map(fn ($id) => (int) $id)->sort()->values()->all();
        abort_unless($actual === $expected, 409, 'The role matrix changed after this proposal; create a new version.');
    }

    private function dataScope(Permission $permission): string
    {
        if (str_starts_with($permission->slug, 'finance.personal.')) return 'own_record';
        if (str_starts_with($permission->slug, 'governance.')) return 'mandate';
        if (str_contains($permission->slug, 'department')) return 'department';
        return $permission->scope;
    }

    private function permissionPayload(Permission $permission): array
    {
        return [
            'id' => (int) $permission->id,
            'slug' => $permission->slug,
            'name_am' => $permission->name_am,
            'name_en' => $permission->name_en,
            'category' => $permission->category,
            'scope' => $permission->scope,
            'data_scope' => $this->dataScope($permission),
            'is_system' => (bool) $permission->is_system,
        ];
    }

    private function audit(User $actor, string $action, Role $role, array $values): void
    {
        AuditLog::query()->create([
            'user_id' => $actor->id,
            'tenant_id' => null,
            'action' => $action,
            'resource_type' => 'role',
            'resource_id' => (string) $role->id,
            'old_values' => $values['before_permission_ids'] ?? null,
            'new_values' => $values,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'request_id' => request()->header('X-Request-ID') ?? request()->header('X-Correlation-ID'),
        ]);
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status)
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Pragma', 'no-cache');
    }
}
