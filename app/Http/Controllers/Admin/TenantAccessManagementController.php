<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroup;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class TenantAccessManagementController extends Controller
{
    private function tenantId(): int
    {
        $id = app(TenantContextService::class)->getTenantId();
        if ($id === null) {
            abort(400, 'A resolved tenant context is required.');
        }
        return (int) $id;
    }

    private function authorize(bool $write = false): void
    {
        $user = auth()->user();
        if (!$user instanceof User || !$user->is_active) {
            throw new AccessDeniedHttpException();
        }
        $authz = app(AuthorizationService::class);
        $tenantId = $this->tenantId();
        foreach (['app.admin.access', $write ? 'platform.access.assignments.manage' : 'platform.access.assignments.read'] as $permission) {
            if (!$authz->hasPermission($permission, $user, $tenantId)) {
                throw new AccessDeniedHttpException();
            }
        }
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status)
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    private function tenantUser(int $id): User
    {
        $tenantId = $this->tenantId();
        $user = User::query()
            ->where('users.id', $id)
            ->where('users.is_active', true)
            ->whereHas('tenants', fn ($q) => $q->where('tenants.id', $tenantId)->where('tenant_memberships.status', '=', 'active'))
            ->first();
        if (!$user) {
            throw new NotFoundHttpException();
        }
        return $user;
    }

    private function group(int $id): TenantGroup
    {
        $group = TenantGroup::query()->where('tenant_id', $this->tenantId())->whereKey($id)->first();
        if (!$group) {
            throw new NotFoundHttpException();
        }
        return $group;
    }

    private function tenantRole(int $id): Role
    {
        $role = Role::query()->where('tenant_id', $this->tenantId())->where('scope', 'tenant')->whereKey($id)->first();
        if (!$role) {
            throw new NotFoundHttpException();
        }
        return $role;
    }

    private function tenantPermission(int $id): Permission
    {
        $permission = Permission::query()->where('tenant_id', $this->tenantId())->where('scope', 'tenant')->whereKey($id)->first();
        if (!$permission) {
            throw new NotFoundHttpException();
        }
        return $permission;
    }

    private function roleHasOnlyActivePermissions(Role $role): bool
    {
        return !$role->permissions()->where(function ($q) {
            $q->where('permissions.is_active', false)
                ->orWhereNotNull('permissions.deleted_at')
                ->orWhere('permissions.scope', '!=', 'tenant')
                ->orWhereNull('permissions.tenant_id')
                ->orWhere('permissions.tenant_id', '!=', $this->tenantId());
        })->exists();
    }

    public function groups(Request $request): JsonResponse
    {
        $this->authorize();
        $tenantId = $this->tenantId();
        $groups = TenantGroup::query()->where('tenant_id', $tenantId)
            ->withCount(['memberships as active_memberships_count' => function ($q) use ($tenantId) {
                $q->where('tenant_group_memberships.status', 'active')
                    ->whereHas('user', fn ($u) => $u->where('is_active', true)
                        ->whereHas('tenants', fn ($t) => $t->where('tenants.id', $tenantId)->where('tenant_memberships.status', '=', 'active')));
            }])->orderBy('name')->paginate(min(max((int) $request->integer('per_page', 25), 1), 100));
        return $this->ok($groups);
    }

    public function storeGroup(Request $request): JsonResponse
    {
        $this->authorize(true);
        $data = $request->validate(['name' => ['required','string','max:150'], 'slug' => ['required','string','max:150','regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/']]);
        $group = TenantGroup::query()->create([
            'tenant_id' => $this->tenantId(), 'name' => $data['name'], 'slug' => $data['slug'],
            'is_active' => true, 'created_by' => auth()->id(),
        ]);
        return $this->ok($group, 201);
    }

    public function showGroup(int $group): JsonResponse
    {
        $this->authorize();
        $model = $this->group($group);
        $tenantId = $this->tenantId();
        $members = $model->memberships()->where('tenant_group_memberships.status', 'active')
            ->whereHas('user', fn ($q) => $q->where('is_active', true)
                ->whereHas('tenants', fn ($t) => $t->where('tenants.id', $tenantId)->where('tenant_memberships.status', '=', 'active')))
            ->with('user:id,first_name_am,first_name_en,father_name_am,father_name_en,grandfather_name_am,grandfather_name_en,email')
            ->get()->map(fn ($m) => $m->user)->filter()->values();
        return $this->ok(['id' => $model->id, 'tenant_id' => $model->tenant_id, 'name' => $model->name,
            'slug' => $model->slug, 'is_active' => $model->is_active, 'members' => $members,
            'active_memberships_count' => $members->count()]);
    }

    public function addMember(Request $request, int $group): JsonResponse
    {
        $this->authorize(true);
        $model = $this->group($group);
        $data = $request->validate(['user_id' => ['required','integer']]);
        $user = $this->tenantUser((int) $data['user_id']);
        $row = DB::table('tenant_group_memberships')->where('group_id', $model->id)->where('user_id', $user->id)->first();
        if ($row) {
            DB::table('tenant_group_memberships')->where('id', $row->id)->update([
                'tenant_id' => $this->tenantId(), 'status' => 'active', 'assigned_by' => auth()->id(),
                'reason' => null, 'joined_at' => now(), 'revoked_at' => null, 'updated_at' => now(),
            ]);
            $id = $row->id;
        } else {
            $id = DB::table('tenant_group_memberships')->insertGetId([
                'tenant_id' => $this->tenantId(), 'group_id' => $model->id, 'user_id' => $user->id,
                'status' => 'active', 'assigned_by' => auth()->id(), 'joined_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        return $this->ok(DB::table('tenant_group_memberships')->where('id', $id)->first(), 201);
    }

    public function removeMember(Request $request, int $group, int $user): JsonResponse
    {
        $this->authorize(true);
        $model = $this->group($group);
        $this->tenantUser($user);
        $reason = $request->validate(['reason' => ['nullable','string','max:2000']])['reason'] ?? null;
        $updated = DB::table('tenant_group_memberships')->where('tenant_id', $this->tenantId())
            ->where('group_id', $model->id)->where('user_id', $user)->where('status', 'active')
            ->update(['status' => 'revoked', 'revoked_at' => now(), 'reason' => $reason, 'updated_at' => now()]);
        if (!$updated) throw new NotFoundHttpException();
        return $this->ok(['revoked' => true]);
    }

    public function roles(Request $request): JsonResponse
    {
        $this->authorize();
        $search = trim((string) $request->query('search', ''));
        $query = Role::query()->where('tenant_id', $this->tenantId())->where('scope', 'tenant')->where('is_active', true)
            ->withCount(['permissions as permissions_count' => fn ($q) => $q->where('permissions.is_active', true)
                ->whereNull('permissions.deleted_at')->where('permissions.scope', 'tenant')
                ->where('permissions.tenant_id', $this->tenantId())]);
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name_en', 'like', '%'.addcslashes($search, '%_\\').'%')
                    ->orWhere('name_am', 'like', '%'.addcslashes($search, '%_\\').'%')
                    ->orWhere('slug', 'like', '%'.addcslashes($search, '%_\\').'%');
            });
        }
        return $this->ok($query->orderBy('name_en')->paginate(25));
    }

    public function showRole(int $role): JsonResponse
    {
        $this->authorize();
        $model = $this->tenantRole($role);
        $permissions = $model->permissions()->where('permissions.tenant_id', $this->tenantId())
            ->where('permissions.scope', 'tenant')->where('permissions.is_active', true)
            ->whereNull('permissions.deleted_at')->get(['permissions.id','permissions.slug','permissions.name_am','permissions.name_en']);
        return $this->ok(['id' => $model->id, 'name_am' => $model->name_am, 'name_en' => $model->name_en,
            'slug' => $model->slug, 'scope' => $model->scope, 'tenant_id' => $model->tenant_id,
            'permissions' => $permissions]);
    }

    public function permissions(Request $request): JsonResponse
    {
        $this->authorize();
        $search = trim((string) $request->query('search', ''));
        $query = Permission::query()->where('tenant_id', $this->tenantId())->where('scope', 'tenant')->where('is_active', true);
        if ($search !== '') {
            $term = addcslashes($search, '%_\\');
            $query->where(fn ($q) => $q->where('name_en','like',"%{$term}%")->orWhere('name_am','like',"%{$term}%")->orWhere('slug','like',"%{$term}%"));
        }
        return $this->ok($query->orderBy('name_en')->paginate(25));
    }

    public function users(Request $request): JsonResponse
    {
        $this->authorize();
        $tenantId = $this->tenantId();
        $query = User::query()->where('users.is_active', true)
            ->whereHas('tenants', fn ($q) => $q->where('tenants.id', $tenantId)->where('tenant_memberships.status', '=', 'active'));
        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $term = addcslashes($search, '%_\\');
            $fields = ['first_name_am','father_name_am','grandfather_name_am','first_name_en','father_name_en','grandfather_name_en','email'];
            $query->where(fn ($q) => collect($fields)->each(fn ($field) => $q->orWhere($field, 'like', "%{$term}%")));
        }
        return $this->ok($query->orderBy('id')->paginate(25, ['users.id','first_name_am','father_name_am','grandfather_name_am','first_name_en','father_name_en','grandfather_name_en','email']));
    }

    public function showUser(int $user): JsonResponse
    {
        $this->authorize();
        $model = $this->tenantUser($user);
        return $this->ok($model->only(['id','first_name_am','father_name_am','grandfather_name_am','first_name_en','father_name_en','grandfather_name_en','email','is_active']));
    }

    private function assignmentDateTime(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        // Parse the submitted offset/Z value as an instant before removing its
        // timezone marker for storage in a timezone-naive SQL timestamp field.
        $instant = \Illuminate\Support\Carbon::parse($value)->utc();

        if (DB::connection()->getDriverName() === 'mysql') {
            // MySQL TIMESTAMP interprets input in the connection session timezone.
            // Convert UTC into that timezone rather than assuming the DB server
            // shares the application's Africa/Addis_Ababa timezone.
            $mysqlValue = $instant->format('Y-m-d H:i:s.u');
            $row = DB::selectOne(
                "SELECT DATE_FORMAT(CONVERT_TZ(?, '+00:00', @@session.time_zone), '%Y-%m-%d %H:%i:%s') AS value",
                [$mysqlValue]
            );

            if ($row?->value === null) {
                throw new \\RuntimeException('Unable to normalize assignment timestamp to the MySQL session timezone.');
            }

            return $row->value;
        }

        return $instant->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    private function assignment(Request $request, string $table, array $values): JsonResponse
    {
        $reason = $request->input('reason');
        $id = DB::table($table)->insertGetId($values + [
            'tenant_id' => $this->tenantId(), 'status' => 'active', 'assigned_by' => auth()->id(),
            'reason' => $reason, 'starts_at' => $this->assignmentDateTime($request->input('starts_at')),
            'ends_at' => $this->assignmentDateTime($request->input('ends_at')),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return $this->ok(DB::table($table)->where('id', $id)->first(), 201);
    }

    public function assignUserRole(Request $request, int $user): JsonResponse
    {
        $this->authorize(true); $this->tenantUser($user);
        $data = $request->validate(['role_id'=>['required','integer'],'reason'=>['nullable','string','max:2000'],'starts_at'=>['nullable','date'],'ends_at'=>['nullable','date','after_or_equal:starts_at']]);
        $role = $this->tenantRole((int) $data['role_id']);
        if (!$role->is_active || !$this->roleHasOnlyActivePermissions($role)) throw ValidationException::withMessages(['role_id'=>'The role or one of its permissions is inactive.']);
        return $this->assignment($request, 'tenant_user_role_assignments', ['user_id'=>$user,'role_id'=>$role->id]);
    }

    public function assignGroupRole(Request $request, int $group): JsonResponse
    {
        $this->authorize(true); $model = $this->group($group);
        $data = $request->validate(['role_id'=>['required','integer'],'reason'=>['nullable','string','max:2000'],'starts_at'=>['nullable','date'],'ends_at'=>['nullable','date','after_or_equal:starts_at']]);
        $role = $this->tenantRole((int) $data['role_id']);
        if (!$role->is_active || !$this->roleHasOnlyActivePermissions($role)) throw ValidationException::withMessages(['role_id'=>'The role or one of its permissions is inactive.']);
        return $this->assignment($request, 'tenant_group_role_assignments', ['group_id'=>$model->id,'role_id'=>$role->id]);
    }

    public function assignUserPermission(Request $request, int $user): JsonResponse
    {
        $this->authorize(true); $this->tenantUser($user);
        $data = $request->validate(['permission_id'=>['required','integer'],'scope_type'=>['required','in:tenant'],'reason'=>['nullable','string','max:2000']]);
        $permission = $this->tenantPermission((int) $data['permission_id']);
        if (!$permission->is_active) throw ValidationException::withMessages(['permission_id'=>'The permission is inactive.']);
        return $this->assignment($request, 'scoped_permission_assignments', ['subject_type'=>'user','subject_id'=>$user,'permission_id'=>$permission->id,'scope_type'=>'tenant']);
    }

    public function assignGroupPermission(Request $request, int $group): JsonResponse
    {
        $this->authorize(true); $model = $this->group($group);
        $data = $request->validate(['permission_id'=>['required','integer'],'scope_type'=>['required','in:tenant'],'reason'=>['nullable','string','max:2000']]);
        $permission = $this->tenantPermission((int) $data['permission_id']);
        if (!$permission->is_active) throw ValidationException::withMessages(['permission_id'=>'The permission is inactive.']);
        return $this->assignment($request, 'scoped_permission_assignments', ['subject_type'=>'group','subject_id'=>$model->id,'permission_id'=>$permission->id,'scope_type'=>'tenant']);
    }

    public function assignPolicyRole(Request $request): JsonResponse
    {
        $this->authorize(true);
        $data = $request->validate(['role_id'=>['required','integer'],'reason'=>['nullable','string','max:2000']]);
        $role = $this->tenantRole((int) $data['role_id']);
        if (!$role->is_active || !$this->roleHasOnlyActivePermissions($role)) throw ValidationException::withMessages(['role_id'=>'The role or one of its permissions is inactive.']);
        return $this->assignment($request, 'tenant_policy_assignments', ['assignment_type'=>'role','role_id'=>$role->id]);
    }

    public function assignPolicyPermission(Request $request): JsonResponse
    {
        $this->authorize(true);
        $data = $request->validate(['permission_id'=>['required','integer'],'reason'=>['nullable','string','max:2000']]);
        $permission = $this->tenantPermission((int) $data['permission_id']);
        if (!$permission->is_active) throw ValidationException::withMessages(['permission_id'=>'The permission is inactive.']);
        return $this->assignment($request, 'tenant_policy_assignments', ['assignment_type'=>'permission','permission_id'=>$permission->id]);
    }

    public function revokeGroupRole(Request $request, int $assignment): JsonResponse
    {
        $this->authorize(true);
        $reason = $request->validate(['reason'=>['nullable','string','max:2000']])['reason'] ?? null;
        $count = DB::table('tenant_group_role_assignments')->where('tenant_id',$this->tenantId())->where('id',$assignment)->where('status','active')
            ->update(['status'=>'revoked','revoked_at'=>now(),'reason'=>$reason,'updated_at'=>now()]);
        if (!$count) throw new NotFoundHttpException();
        return $this->ok(['revoked'=>true]);
    }


    public function revokeUserRole(Request $request, int $assignment): JsonResponse
    {
        $this->authorize(true);
        $reason = $request->validate(['reason' => ['nullable','string','max:2000']])['reason'] ?? null;
        $count = DB::table('tenant_user_role_assignments')->where('tenant_id',$this->tenantId())
            ->where('id',$assignment)->where('status','active')
            ->update(['status'=>'revoked','revoked_at'=>now(),'reason'=>$reason,'updated_at'=>now()]);
        if (!$count) throw new NotFoundHttpException();
        return $this->ok(['revoked'=>true]);
    }

    public function revokeScopedPermission(Request $request, int $assignment): JsonResponse
    {
        $this->authorize(true);
        $reason = $request->validate(['reason' => ['nullable','string','max:2000']])['reason'] ?? null;
        $count = DB::table('scoped_permission_assignments')->where('tenant_id',$this->tenantId())
            ->where('id',$assignment)->where('status','active')
            ->update(['status'=>'revoked','revoked_at'=>now(),'reason'=>$reason,'updated_at'=>now()]);
        if (!$count) throw new NotFoundHttpException();
        return $this->ok(['revoked'=>true]);
    }

    public function revokePolicy(Request $request, int $assignment): JsonResponse
    {
        $this->authorize(true);
        $reason = $request->validate(['reason' => ['nullable','string','max:2000']])['reason'] ?? null;
        $count = DB::table('tenant_policy_assignments')->where('tenant_id',$this->tenantId())
            ->where('id',$assignment)->where('status','active')
            ->update(['status'=>'revoked','revoked_at'=>now(),'reason'=>$reason,'updated_at'=>now()]);
        if (!$count) throw new NotFoundHttpException();
        return $this->ok(['revoked'=>true]);
    }

    public function assignments(int $user): JsonResponse
    {
        $this->authorize(); $this->tenantUser($user); $tenantId = $this->tenantId(); $now = now();
        $active = fn ($q) => $q->where('status','active')->where(fn ($d) => $d->whereNull('starts_at')->orWhere('starts_at','<=',$now))->where(fn ($d) => $d->whereNull('ends_at')->orWhere('ends_at','>',$now));
        $roles = collect();
        foreach (DB::table('tenant_user_role_assignments')->where('tenant_id',$tenantId)->where('user_id',$user)->where('status','active')->get() as $row) {
            $valid = ($row->starts_at === null || $row->starts_at <= $now) && ($row->ends_at === null || $row->ends_at > $now);
            if ($valid && Role::query()->where('tenant_id',$tenantId)->where('scope','tenant')->where('is_active',true)->whereKey($row->role_id)->exists()) {
                $roles->push(['source_type'=>'user','role_id'=>$row->role_id]);
            }
        }
        $groupRows = DB::table('tenant_group_memberships')
            ->join('tenant_groups', 'tenant_groups.id', '=', 'tenant_group_memberships.group_id')
            ->where('tenant_group_memberships.tenant_id', $tenantId)
            ->where('tenant_group_memberships.user_id', $user)
            ->where('tenant_group_memberships.status', 'active')
            ->where('tenant_groups.tenant_id', $tenantId)
            ->where('tenant_groups.is_active', true)
            ->select('tenant_group_memberships.*')->get();
        foreach ($groupRows as $membership) {
            foreach (DB::table('tenant_group_role_assignments')->where('tenant_id',$tenantId)->where('group_id',$membership->group_id)->where('status','active')->get() as $row) {
                if (($row->starts_at === null || $row->starts_at <= $now) && ($row->ends_at === null || $row->ends_at > $now)
                    && Role::query()->where('tenant_id',$tenantId)->where('scope','tenant')->where('is_active',true)->whereKey($row->role_id)->exists()) {
                    $roles->push(['source_type'=>'group','role_id'=>$row->role_id,'group_id'=>$membership->group_id]);
                }
            }
        }
        foreach (DB::table('tenant_policy_assignments')->where('tenant_id',$tenantId)->where('assignment_type','role')->where('status','active')->get() as $row) {
            if (($row->starts_at === null || $row->starts_at <= $now) && ($row->ends_at === null || $row->ends_at > $now)
                && Role::query()->where('tenant_id',$tenantId)->where('scope','tenant')->where('is_active',true)->whereKey($row->role_id)->exists()) {
                $roles->push(['source_type'=>'tenant_policy','role_id'=>$row->role_id]);
            }
        }
        $items = $roles->map(fn ($r) => $r + ['permission_id'=>null]);
        foreach ($roles as $source) {
            $role = Role::query()->where('tenant_id',$tenantId)->where('is_active',true)->whereKey($source['role_id'])->first();
            if ($role) foreach ($role->permissions()->where('permissions.tenant_id',$tenantId)->where('permissions.is_active',true)->get(['permissions.id']) as $p) {
                $items->push(['source_type'=>'role','role_id'=>$role->id,'permission_id'=>$p->id]);
            }
        }
        foreach (DB::table('scoped_permission_assignments')->where('tenant_id',$tenantId)->where('subject_type','user')->where('subject_id',$user)->where('status','active')->get() as $row) {
            if (($row->starts_at === null || $row->starts_at <= $now) && ($row->ends_at === null || $row->ends_at > $now)) $items->push(['source_type'=>'user','permission_id'=>$row->permission_id]);
        }
        foreach ($groupRows as $membership) foreach (DB::table('scoped_permission_assignments')->where('tenant_id',$tenantId)->where('subject_type','group')->where('subject_id',$membership->group_id)->where('status','active')->get() as $row) {
            if (($row->starts_at === null || $row->starts_at <= $now) && ($row->ends_at === null || $row->ends_at > $now)) $items->push(['source_type'=>'group','permission_id'=>$row->permission_id,'group_id'=>$membership->group_id]);
        }
        foreach (DB::table('tenant_policy_assignments')->where('tenant_id',$tenantId)->where('assignment_type','permission')->where('status','active')->get() as $row) {
            if (($row->starts_at === null || $row->starts_at <= $now) && ($row->ends_at === null || $row->ends_at > $now)) $items->push(['source_type'=>'tenant_policy','permission_id'=>$row->permission_id]);
        }
        foreach (DB::table('user_has_permissions')->where('user_id',$user)->get() as $row) {
            $permission = Permission::query()->where('tenant_id',$tenantId)->where('is_active',true)->whereKey($row->permission_id)->first();
            if ($permission) $items->push(['source_type'=>'legacy_user','permission_id'=>$permission->id]);
        }
        $groupDetails = collect();
        foreach ($groupRows as $membership) {
            $g = TenantGroup::query()->where('tenant_id',$tenantId)->whereKey($membership->group_id)->first();
            if ($g) $groupDetails->push(['id'=>$g->id,'slug'=>$g->slug,'name'=>$g->name]);
        }
        return $this->ok(['user_id'=>$user,'groups'=>$groupDetails,'assignments'=>$items->values()]);
    }
}
