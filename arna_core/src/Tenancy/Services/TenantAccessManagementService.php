<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use MaaleArna\Arna\Core\Security\Services\SecurityEventService;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroup;

final class TenantAccessManagementService
{
    public function __construct(private readonly TenantContextService $context) {}

    public function tenantId(): int { return (int) $this->context->requireTenant()->id; }

    private function group(int $id): TenantGroup
    {
        return TenantGroup::query()->where('tenant_id', $this->tenantId())->findOrFail($id);
    }

    private function tenantUser(int $id): User
    {
        $tenantId = $this->tenantId();
        return User::query()->where('users.is_active', true)
            ->whereHas('activeTenants', fn ($q) => $q->where('tenants.id', $tenantId))->findOrFail($id);
    }

    private function role(int $id): Role
    {
        return Role::query()->where('scope', 'tenant')->where('tenant_id', $this->tenantId())
            ->where('is_active', true)->findOrFail($id);
    }

    private function permission(int $id): Permission
    {
        return Permission::query()->where('scope', 'tenant')
            ->where(fn ($query) => $query->where('tenant_id', $this->tenantId())->orWhereNull('tenant_id'))
            ->where('is_active', true)->findOrFail($id);
    }

    private function validRole(Role $role): bool
    {
        return ! $role->permissions()->where(function ($q): void {
            $tenantId = $this->tenantId();
            $q->where('permissions.is_active', false)
                ->orWhereNotIn('permissions.scope', ['tenant', 'application'])
                ->orWhere(function ($scope) use ($tenantId): void {
                    $scope->where('permissions.scope', 'tenant')
                        ->whereNotNull('permissions.tenant_id')
                        ->where('permissions.tenant_id', '<>', $tenantId);
                })
                ->orWhere(function ($scope) use ($tenantId): void {
                    $scope->where('permissions.scope', 'application')
                        ->whereNotNull('permissions.tenant_id')
                        ->where('permissions.tenant_id', '<>', $tenantId);
                })
                ->orWhere(function ($scope): void {
                    $scope->where('permissions.scope', 'application')
                        ->whereNull('permissions.application_id');
                });
        })->exists();
    }

    private function databaseDate(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toDateTimeString();
    }

    private function effectiveQuery($query)
    {
        // Persisted assignment timestamps are stored at second precision.
        // Use the same precision for the comparison and treat ends_at as an
        // exclusive boundary so an assignment expiring in the current second
        // cannot remain effective because of fractional-second truncation.
        $now = Carbon::now()->toDateTimeString();

        return $query->where('status', 'active')
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }

    public function groups(): array
    {
        $tenantId = $this->tenantId();
        $groups = TenantGroup::query()->where('tenant_id', $tenantId)->orderBy('name')->paginate(50);
        $groups->getCollection()->transform(function (TenantGroup $group) use ($tenantId): array {
            $count = DB::table('tenant_group_memberships as gm')
                ->join('tenant_memberships as tm', fn ($join) => $join->on('tm.tenant_id', '=', 'gm.tenant_id')->on('tm.user_id', '=', 'gm.user_id'))
                ->join('users as u', 'u.id', '=', 'gm.user_id')
                ->where('gm.tenant_id', $tenantId)->where('gm.group_id', $group->id)
                ->where('gm.status', 'active')->where('tm.status', 'active')->where('u.is_active', true)->whereNull('u.deleted_at')->count();
            return [...$group->toArray(), 'active_memberships_count' => $count];
        });
        return $groups->toArray();
    }

    public function showGroup(int $id): array
    {
        $group = $this->group($id);
        $tenantId = $this->tenantId();
        $members = User::query()->select('users.*')
            ->join('tenant_group_memberships as gm', 'gm.user_id', '=', 'users.id')
            ->join('tenant_memberships as tm', fn ($join) => $join->on('tm.user_id', '=', 'users.id')->on('tm.tenant_id', '=', 'gm.tenant_id'))
            ->where('gm.tenant_id', $tenantId)->where('gm.group_id', $group->id)
            ->where('gm.status', 'active')->where('tm.status', 'active')->where('users.is_active', true)
            ->orderBy('users.id')->get();
        return [...$group->toArray(), 'members' => $members];
    }

    public function createGroup(array $data, int $actorId): TenantGroup
    {
        return TenantGroup::query()->create([
            'tenant_id' => $this->tenantId(), 'name' => $data['name'], 'slug' => $data['slug'],
            'description' => $data['description'] ?? null, 'is_active' => true, 'created_by' => $actorId,
        ]);
    }

    public function updateGroup(int $id, array $data): TenantGroup
    {
        $group = $this->group($id);
        $group->fill(array_intersect_key($data, array_flip(['name', 'slug', 'description', 'is_active'])));
        $group->save();
        $this->clearGroupMemberCaches((int) $group->id);
        return $group->refresh();
    }

    public function addMember(int $groupId, int $userId, int $actorId): array
    {
        $group = $this->group($groupId);
        $user = $this->tenantUser($userId);
        $tenantId = $this->tenantId();
        $now = now();
        $key = ['tenant_id' => $tenantId, 'group_id' => $group->id, 'user_id' => $user->id];
        $existing = DB::table('tenant_group_memberships')->where($key)->first();
        $values = ['status' => 'active', 'joined_at' => $now, 'revoked_at' => null, 'assigned_by' => $actorId, 'revoked_by' => null, 'reason' => null, 'updated_at' => $now];
        if ($existing) {
            DB::table('tenant_group_memberships')->where('id', $existing->id)->update($values);
        } else {
            DB::table('tenant_group_memberships')->insert($key + $values + ['created_at' => $now]);
        }
        $this->clearUserCaches([$userId]);
        return $key + ['status' => 'active'];
    }

    public function revokeMember(int $groupId, int $userId, int $actorId, ?string $reason): void
    {
        $group = $this->group($groupId);
        DB::table('tenant_group_memberships')->where('tenant_id', $this->tenantId())
            ->where('group_id', $group->id)->where('user_id', $userId)->where('status', 'active')
            ->update(['status' => 'revoked', 'revoked_at' => now(), 'revoked_by' => $actorId, 'reason' => $reason, 'updated_at' => now()]);
        $this->clearUserCaches([$userId]);
    }

    public function assignGroupRole(int $groupId, int $roleId, int $actorId, array $data): array
    {
        $group = $this->group($groupId);
        $role = $this->role($roleId);
        abort_unless($this->validRole($role), 422, 'Roles containing inactive or foreign permissions cannot be assigned.');
        $key = ['tenant_id' => $this->tenantId(), 'group_id' => $group->id, 'role_id' => $role->id];
        $record = $this->upsert('tenant_group_role_assignments', $key, $actorId, $data);
        $this->clearGroupMemberCaches((int) $group->id);
        return $record;
    }

    public function revokeUserRoleAssignment(int $userId, int $assignmentId, int $actorId, string $reason): void
    {
        $user = $this->tenantUser($userId);
        $tenantId = $this->tenantId();
        $assignment = DB::table('tenant_user_role_assignments')
            ->where('tenant_id', $tenantId)->where('user_id', $user->id)
            ->where('id', $assignmentId)->where('status', 'active')->first();
        abort_if($assignment === null, 404);
        $roleId = (int) $assignment->role_id;

        DB::transaction(function () use ($assignmentId, $actorId, $tenantId, $userId, $reason, $roleId): void {
            DB::table('tenant_user_role_assignments')->where('tenant_id', $tenantId)
                ->where('id', $assignmentId)->where('status', 'active')
                ->update(['status' => 'revoked', 'revoked_by' => $actorId, 'revoked_at' => now(), 'reason' => $reason, 'updated_at' => now()]);
            $event = app(SecurityEventService::class)->log(
                'tenant.user_role_assignment.revoked',
                ['tenant_id' => $tenantId, 'user_id' => $userId, 'actor_user_id' => $actorId, 'assignment_id' => $assignmentId, 'role_id' => $roleId, 'reason' => $reason],
                'warning',
                'A direct tenant user-role assignment was revoked.',
            );
            if ($event === null) {
                throw new RuntimeException('The role assignment was not revoked because the security event could not be persisted.');
            }
        });

        $this->clearUserCaches([$userId]);
    }

    public function revokeUserPermissionAssignment(int $userId, int $assignmentId, int $actorId, string $reason): void
    {
        $user = $this->tenantUser($userId);
        $tenantId = $this->tenantId();
        $assignment = DB::table('scoped_permission_assignments')
            ->where('tenant_id', $tenantId)->where('subject_type', 'user')
            ->where('subject_id', $user->id)->where('id', $assignmentId)
            ->where('status', 'active')->first();
        abort_if($assignment === null, 404);
        $permissionId = (int) $assignment->permission_id;

        DB::transaction(function () use ($assignmentId, $actorId, $tenantId, $userId, $reason, $permissionId): void {
            DB::table('scoped_permission_assignments')->where('tenant_id', $tenantId)
                ->where('subject_type', 'user')->where('subject_id', $userId)
                ->where('id', $assignmentId)->where('status', 'active')
                ->update(['status' => 'revoked', 'revoked_by' => $actorId, 'revoked_at' => now(), 'reason' => $reason, 'updated_at' => now()]);
            $event = app(SecurityEventService::class)->log(
                'tenant.user_permission_assignment.revoked',
                ['tenant_id' => $tenantId, 'user_id' => $userId, 'actor_user_id' => $actorId, 'assignment_id' => $assignmentId, 'permission_id' => $permissionId, 'reason' => $reason],
                'warning',
                'A direct tenant user-permission assignment was revoked.',
            );
            if ($event === null) {
                throw new RuntimeException('The permission assignment was not revoked because the security event could not be persisted.');
            }
        });

        $this->clearUserCaches([$userId]);
    }

    public function assignUserRole(int $userId, int $roleId, int $actorId, array $data): array
    {
        $user = $this->tenantUser($userId);
        $role = $this->role($roleId);
        abort_unless($this->validRole($role), 422, 'Roles containing inactive or foreign permissions cannot be assigned.');
        $key = ['tenant_id' => $this->tenantId(), 'user_id' => $user->id, 'role_id' => $role->id];
        $record = $this->upsert('tenant_user_role_assignments', $key, $actorId, $data);
        $this->clearUserCaches([(int) $user->id]);
        return $record;
    }

    private function upsert(string $table, array $key, int $actorId, array $data): array
    {
        $existing = DB::table($table)->where($key)->first();
        $values = ['status' => 'active', 'starts_at' => $this->databaseDate($data['starts_at'] ?? null), 'ends_at' => $this->databaseDate($data['ends_at'] ?? null),
            'assigned_by' => $actorId, 'revoked_by' => null, 'revoked_at' => null, 'reason' => $data['reason'] ?? null, 'updated_at' => now()];
        if ($existing) {
            DB::table($table)->where('id', $existing->id)->update($values);
        } else {
            $id = DB::table($table)->insertGetId($key + $values + ['created_at' => now()]);
            $existing = DB::table($table)->where('id', $id)->first();
        }
        return (array) DB::table($table)->where($key)->first();
    }

    public function revokeGroupRole(int $assignmentId, int $actorId, ?string $reason): void
    {
        $assignment = DB::table('tenant_group_role_assignments')->where('tenant_id', $this->tenantId())->where('id', $assignmentId)->first();
        if ($assignment === null) {
            return;
        }

        DB::table('tenant_group_role_assignments')->where('tenant_id', $this->tenantId())->where('id', $assignmentId)
            ->where('status', 'active')->update(['status' => 'revoked', 'revoked_by' => $actorId, 'revoked_at' => now(), 'reason' => $reason, 'updated_at' => now()]);
        $this->clearGroupMemberCaches((int) $assignment->group_id);
    }

    public function assignPermission(string $subjectType, int $subjectId, int $permissionId, int $actorId, array $data): array
    {
        if ($subjectType === 'group') {
            $this->group($subjectId);
        } else {
            $this->tenantUser($subjectId);
        }
        $permission = $this->permission($permissionId);
        $key = ['tenant_id' => $this->tenantId(), 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'permission_id' => $permission->id];
        $existing = DB::table('scoped_permission_assignments')->where($key)->first();
        $values = ['scope_type' => $data['scope_type'] ?? 'tenant', 'status' => 'active', 'starts_at' => $this->databaseDate($data['starts_at'] ?? null),
            'ends_at' => $this->databaseDate($data['ends_at'] ?? null), 'assigned_by' => $actorId, 'revoked_by' => null, 'revoked_at' => null,
            'reason' => $data['reason'] ?? null, 'updated_at' => now()];
        if ($existing) {
            DB::table('scoped_permission_assignments')->where('id', $existing->id)->update($values);
        } else {
            DB::table('scoped_permission_assignments')->insert($key + $values + ['created_at' => now()]);
        }
        if ($subjectType === 'user') {
            $this->clearUserCaches([$subjectId]);
        } else {
            $this->clearGroupMemberCaches($subjectId);
        }
        return (array) DB::table('scoped_permission_assignments')->where($key)->first();
    }

    public function assignPolicy(string $type, int $targetId, int $actorId, array $data): array
    {
        $target = $type === 'role' ? $this->role($targetId) : $this->permission($targetId);
        if ($type === 'role') {
            abort_unless($this->validRole($target), 422, 'Roles containing inactive or foreign permissions cannot be assigned.');
        }
        $tenantId = $this->tenantId();
        $key = ['tenant_id' => $tenantId, 'assignment_type' => $type, 'target_id' => $targetId,
            'role_id' => $type === 'role' ? $targetId : null, 'permission_id' => $type === 'permission' ? $targetId : null];
        $existing = DB::table('tenant_policy_assignments')->where('tenant_id', $tenantId)
            ->where('assignment_type', $type)->where('target_id', $targetId)->first();
        $values = ['status' => 'active', 'starts_at' => $this->databaseDate($data['starts_at'] ?? null), 'ends_at' => $this->databaseDate($data['ends_at'] ?? null),
            'assigned_by' => $actorId, 'revoked_by' => null, 'revoked_at' => null,
            'reason' => $data['reason'] ?? null, 'updated_at' => now()];
        if ($existing) {
            DB::table('tenant_policy_assignments')->where('id', $existing->id)->update($values);
        } else {
            DB::table('tenant_policy_assignments')->insert($key + $values + ['created_at' => now()]);
        }
        $this->clearTenantMemberCaches();
        return (array) DB::table('tenant_policy_assignments')->where('tenant_id', $tenantId)
            ->where('assignment_type', $type)->where('target_id', $targetId)->first();
    }

    private function clearUserCaches(array $userIds): void
    {
        $authorization = app(\MaaleArna\Arna\Core\Authorization\Services\AuthorizationService::class);
        foreach (array_unique(array_map('intval', $userIds)) as $userId) {
            $user = User::query()->find($userId);
            if ($user !== null) {
                $authorization->clearUserCache($user);
            }
        }
    }

    private function clearGroupMemberCaches(int $groupId): void
    {
        $tenantId = $this->tenantId();
        $userIds = DB::table('tenant_group_memberships as gm')
            ->join('tenant_memberships as tm', function ($join): void {
                $join->on('tm.tenant_id', '=', 'gm.tenant_id')->on('tm.user_id', '=', 'gm.user_id');
            })
            ->where('gm.tenant_id', $tenantId)->where('gm.group_id', $groupId)
            ->where('gm.status', 'active')->where('tm.status', 'active')
            ->pluck('gm.user_id')->all();
        $this->clearUserCaches($userIds);
    }

    private function clearTenantMemberCaches(): void
    {
        $userIds = DB::table('tenant_memberships')->where('tenant_id', $this->tenantId())
            ->where('status', 'active')->pluck('user_id')->all();
        $this->clearUserCaches($userIds);
    }

    private function like(string $column, string $term, $query): void
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term));
        $query->orWhereRaw("LOWER($column) LIKE ? ESCAPE '!'", ['%'.$escaped.'%']);
    }

    public function memberships(?string $search, ?string $status): array
    {
        $tenantId = $this->tenantId();
        $query = User::query()
            ->select([
                'users.id',
                'users.first_name_am',
                'users.first_name_en',
                'users.father_name_am',
                'users.father_name_en',
                'users.grandfather_name_am',
                'users.grandfather_name_en',
                'users.username',
                'users.email',
                'users.is_active',
                'tm.status as membership_status',
                'tm.joined_at',
            ])
            ->join('tenant_memberships as tm', 'tm.user_id', '=', 'users.id')
            ->where('tm.tenant_id', $tenantId)
            ->where('users.is_active', true)
            ->whereNull('users.deleted_at');

        if ($status !== null && $status !== 'all') {
            $query->where('tm.status', $status);
        }
        if ($search !== null && $search !== '') {
            $query->where(function ($q) use ($search): void {
                foreach (['users.first_name_am', 'users.father_name_am', 'users.grandfather_name_am', 'users.first_name_en', 'users.father_name_en', 'users.grandfather_name_en', 'users.email', 'users.username'] as $column) {
                    $this->like($column, $search, $q);
                }
            });
        }

        return $query->orderBy('users.id')->paginate(50)->toArray();
    }

    public function users(?string $search): array
    {
        $tenantId = $this->tenantId();
        // Membership is an existence condition, not a row source: a join can
        // duplicate users if legacy data contains more than one active row.
        $query = User::query()
            ->where('users.is_active', true)
            ->whereHas('activeTenants', fn ($tenantQuery) => $tenantQuery->where('tenants.id', $tenantId));
        if ($search !== null && $search !== '') {
            $query->where(function ($q) use ($search): void {
                foreach (['users.first_name_am', 'users.father_name_am', 'users.grandfather_name_am', 'users.first_name_en', 'users.father_name_en', 'users.grandfather_name_en', 'users.email'] as $column) {
                    $this->like($column, $search, $q);
                }
            });
        }
        return $query->orderBy('users.id')->paginate(50)->toArray();
    }

    public function user(int $id): User { return $this->tenantUser($id); }

    public function roles(?string $search): array
    {
        $tenantId = $this->tenantId();
        $query = Role::query()->where('scope', 'tenant')->where('tenant_id', $tenantId)->where('is_active', true)
            ->withCount(['permissions as permissions_count' => fn ($q) => $q->where('permissions.tenant_id', $tenantId)->where('permissions.is_active', true)]);
        if ($search !== null && $search !== '') {
            $query->where(function ($q) use ($search): void {
                foreach (['roles.name_en', 'roles.name_am', 'roles.slug'] as $column) {
                    $this->like($column, $search, $q);
                }
            });
        }
        return $query->orderBy('name_en')->paginate(50)->toArray();
    }

    public function createRole(array $data, int $actorId): array
    {
        $tenantId = $this->tenantId();
        $role = DB::transaction(function () use ($data, $actorId, $tenantId): Role {
            $role = Role::query()->create([
                'name_en' => $data['name_en'],
                'name_am' => $data['name_am'] ?? null,
                'slug' => $data['slug'],
                'description_en' => $data['description_en'] ?? null,
                'description_am' => $data['description_am'] ?? null,
                'scope' => 'tenant',
                'tenant_id' => $tenantId,
                'application_id' => null,
                'is_active' => true,
            ]);
            $event = app(SecurityEventService::class)->log(
                'tenant.role.created',
                ['tenant_id' => $tenantId, 'user_id' => $actorId, 'actor_user_id' => $actorId, 'role_id' => (int) $role->id, 'role_slug' => $role->slug, 'reason' => $data['reason']],
                'warning',
                'A tenant-scoped role was created.',
            );
            if ($event === null) {
                throw new RuntimeException('The role was not created because the security event could not be persisted.');
            }
            return $role;
        });

        return $this->roleDetail((int) $role->id);
    }

    public function updateRole(int $roleId, array $data, int $actorId): array
    {
        $role = $this->role($roleId);
        $tenantId = $this->tenantId();
        DB::transaction(function () use ($role, $data, $actorId, $tenantId, $roleId): void {
            $role->fill(array_intersect_key($data, array_flip(['name_en', 'name_am', 'description_en', 'description_am'])));
            $role->save();
            $event = app(SecurityEventService::class)->log(
                'tenant.role.metadata_updated',
                ['tenant_id' => $tenantId, 'user_id' => $actorId, 'actor_user_id' => $actorId, 'role_id' => $roleId, 'reason' => $data['reason']],
                'warning',
                'Tenant role metadata was updated.',
            );
            if ($event === null) {
                throw new RuntimeException('The role metadata was not updated because the security event could not be persisted.');
            }
        });

        return $this->roleDetail($roleId);
    }

    public function syncRolePermissions(int $roleId, array $permissionIds, int $actorId, string $reason): array
    {
        $role = $this->role($roleId);
        $tenantId = $this->tenantId();
        $ids = collect($permissionIds)->map(fn ($id) => (int) $id)->unique()->values();

        $permissions = Permission::query()
            ->whereIn('id', $ids)
            ->where('scope', 'tenant')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get();

        abort_unless($permissions->count() === $ids->count(), 404, 'One or more permissions are outside this tenant or inactive.');

        // The editor owns tenant-scope grants only. Preserve valid application
        // entry grants already attached to the role; replacing the tenant set
        // must never silently remove cross-application navigation authority.
        $applicationPermissionIds = $role->permissions()
            ->where('permissions.scope', 'application')
            ->where('permissions.is_active', true)
            ->whereNull('permissions.tenant_id')
            ->whereNotNull('permissions.application_id')
            ->pluck('permissions.id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $syncPermissionIds = $permissions->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->merge($applicationPermissionIds)
            ->unique()
            ->values()
            ->all();

        DB::transaction(function () use ($role, $syncPermissionIds, $actorId, $tenantId, $reason): void {
            $role->syncPermissions($syncPermissionIds);
            $event = app(SecurityEventService::class)->log(
                'tenant.role.permissions_changed',
                [
                    'tenant_id' => $tenantId,
                    'user_id' => $actorId,
                    'actor_user_id' => $actorId,
                    'role_id' => (int) $role->id,
                    'permission_ids' => $syncPermissionIds,
                    'reason' => $reason,
                ],
                'warning',
                'Tenant role permissions were changed.',
            );

            if ($event === null) {
                throw new RuntimeException('Role permission changes were rolled back because the security event could not be persisted.');
            }
        });

        return $this->roleDetail($roleId);
    }

    public function roleDetail(int $id): array
    {
        $role = $this->role($id);
        $permissions = $role->permissions()->where('permissions.tenant_id', $this->tenantId())->where('permissions.is_active', true)->orderBy('permissions.slug')->get();
        return [...$role->toArray(), 'permissions' => $permissions];
    }

    public function permissions(?string $search): array
    {
        $query = Permission::query()->where('scope', 'tenant')->where('tenant_id', $this->tenantId())->where('is_active', true);
        if ($search !== null && $search !== '') {
            $query->where(function ($q) use ($search): void {
                foreach (['permissions.name_en', 'permissions.name_am', 'permissions.slug'] as $column) {
                    $this->like($column, $search, $q);
                }
            });
        }
        return $query->orderBy('name_en')->paginate(50)->toArray();
    }

    public function assignments(int $userId): array
    {
        $user = $this->tenantUser($userId);
        $tenantId = $this->tenantId();
        $roles = [];
        $permissions = [];
        $groups = DB::table('tenant_group_memberships as gm')->join('tenant_groups as g', 'g.id', '=', 'gm.group_id')
            ->join('tenant_memberships as tm', fn ($join) => $join->on('tm.tenant_id', '=', 'gm.tenant_id')->on('tm.user_id', '=', 'gm.user_id'))
            ->join('users as group_user', 'group_user.id', '=', 'gm.user_id')
            ->whereColumn('g.tenant_id', 'gm.tenant_id')->where('gm.tenant_id', $tenantId)->where('gm.user_id', $user->id)->where('gm.status', 'active')
            ->where('tm.status', 'active')->where('group_user.is_active', true)->whereNull('group_user.deleted_at')->where('g.is_active', true)->whereNull('g.deleted_at')->get(['g.id', 'g.slug']);
        $direct = $this->effectiveQuery(DB::table('tenant_user_role_assignments')->where('tenant_id', $tenantId)->where('user_id', $user->id))->get();
        foreach ($direct as $row) {
            $roles[] = ['source_type' => 'user', 'assignment_id' => (int) $row->id, 'role_id' => (int) $row->role_id];
        }
        $groupIds = $groups->pluck('id')->all();
        if ($groupIds) {
            foreach ($this->effectiveQuery(DB::table('tenant_group_role_assignments')->where('tenant_id', $tenantId)->whereIn('group_id', $groupIds))->get() as $row) {
                $roles[] = ['source_type' => 'group', 'assignment_id' => (int) $row->id, 'role_id' => (int) $row->role_id];
            }
        }
        $policies = $this->effectiveQuery(DB::table('tenant_policy_assignments')->where('tenant_id', $tenantId))->get();
        foreach ($policies as $row) {
            if ($row->assignment_type === 'role') {
                $roles[] = ['source_type' => 'tenant_policy', 'role_id' => $row->role_id];
            } else {
                $permissions[] = ['source_type' => 'tenant_policy', 'permission_id' => $row->permission_id];
            }
        }
        foreach ($this->effectiveQuery(DB::table('scoped_permission_assignments')->where('tenant_id', $tenantId)->where('subject_type', 'user')->where('subject_id', $user->id))->get() as $row) {
            $permissions[] = ['source_type' => 'user', 'assignment_id' => (int) $row->id, 'permission_id' => (int) $row->permission_id];
        }
        if ($groupIds) {
            foreach ($this->effectiveQuery(DB::table('scoped_permission_assignments')->where('tenant_id', $tenantId)->where('subject_type', 'group')->whereIn('subject_id', $groupIds))->get() as $row) {
                $permissions[] = ['source_type' => 'group', 'assignment_id' => (int) $row->id, 'permission_id' => (int) $row->permission_id];
            }
        }
        $roles = array_values(array_filter($roles, fn ($r) => Role::query()
            ->where('id', $r['role_id'])
            ->where('scope', 'tenant')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->exists()));
        $roleIds = collect($roles)->pluck('role_id')->unique()->all();
        if ($roleIds) {
            foreach (DB::table('role_has_permissions as rp')
                ->join('roles as r', 'r.id', '=', 'rp.role_id')
                ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->whereIn('rp.role_id', $roleIds)
                ->where('r.scope', 'tenant')
                ->where('r.tenant_id', $tenantId)
                ->where('r.is_active', true)
                ->where('p.scope', 'tenant')
                ->where('p.tenant_id', $tenantId)
                ->where('p.is_active', true)
                ->get(['rp.role_id', 'rp.permission_id']) as $row) {
                $permissions[] = ['source_type' => 'role', 'role_id' => $row->role_id, 'permission_id' => $row->permission_id];
            }
        }
        foreach (DB::table('user_has_permissions as up')->join('permissions as p', 'p.id', '=', 'up.permission_id')->where('up.user_id', $user->id)->where('p.tenant_id', $tenantId)->where('p.is_active', true)->get(['up.permission_id']) as $row) {
            $permissions[] = ['source_type' => 'legacy_user', 'permission_id' => $row->permission_id];
        }
        $valid = Permission::query()->where('scope', 'tenant')->where('tenant_id', $tenantId)->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $permissions = array_values(array_filter($permissions, fn ($p) => in_array((int) $p['permission_id'], $valid, true)));
        return ['user' => $user, 'groups' => $groups, 'roles' => $roles, 'permissions' => $permissions];
    }

    /**
     * Explain the tenant-scoped access currently contributed by active,
     * effective assignments. This is an inspection projection, not a new
     * authorization decision; protected actions still use AuthorizationService.
     */
    public function effectiveAccess(int $userId): array
    {
        $tenantId = $this->tenantId();
        $membership = DB::table('tenant_memberships as tm')
            ->join('users as u', 'u.id', '=', 'tm.user_id')
            ->where('tm.tenant_id', $tenantId)
            ->where('tm.user_id', $userId)
            ->where('u.is_active', true)
            ->whereNull('u.deleted_at')
            ->first(['tm.status as membership_status']);

        abort_if($membership === null, 404);

        if ($membership->membership_status !== 'active') {
            $inactiveUser = User::query()->findOrFail($userId);
            return [
                'user' => ['id' => (int) $inactiveUser->id, 'name' => $inactiveUser->name, 'email' => $inactiveUser->email],
                'membership_status' => $membership->membership_status,
                'groups' => [],
                'role_assignments' => [],
                'effective_permissions' => [],
                'evaluated_at' => Carbon::now()->toIso8601String(),
                'scope' => ['type' => 'tenant', 'tenant_id' => $tenantId],
            ];
        }

        $snapshot = $this->assignments($userId);

        $roleIds = collect($snapshot['roles'])->pluck('role_id')->map(fn ($id) => (int) $id)->unique()->values();
        $permissionIds = collect($snapshot['permissions'])->pluck('permission_id')->map(fn ($id) => (int) $id)->unique()->values();

        $roleMap = Role::query()
            ->where('scope', 'tenant')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereIn('id', $roleIds)
            ->get(['id', 'slug', 'name_am', 'name_en', 'scope', 'tenant_id'])
            ->keyBy('id');

        $permissionMap = Permission::query()
            ->where('scope', 'tenant')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereIn('id', $permissionIds)
            ->get(['id', 'slug', 'name_am', 'name_en', 'category', 'scope', 'tenant_id', 'is_system'])
            ->keyBy('id');

        $roleAssignments = collect($snapshot['roles'])->map(function (array $assignment) use ($roleMap): ?array {
            $role = $roleMap->get((int) $assignment['role_id']);
            if ($role === null) {
                return null;
            }

            return [
                ...$assignment,
                'role' => [
                    'id' => (int) $role->id,
                    'slug' => $role->slug,
                    'name_am' => $role->name_am,
                    'name_en' => $role->name_en,
                ],
            ];
        })->filter()->values()->all();

        $effectivePermissions = collect($snapshot['permissions'])
            ->groupBy(fn (array $source) => (int) $source['permission_id'])
            ->map(function ($sources, int|string $permissionId) use ($permissionMap): ?array {
                $permission = $permissionMap->get((int) $permissionId);
                if ($permission === null) {
                    return null;
                }

                return [
                    'id' => (int) $permission->id,
                    'slug' => $permission->slug,
                    'name_am' => $permission->name_am,
                    'name_en' => $permission->name_en,
                    'category' => $permission->category,
                    'scope' => $permission->scope,
                    'sources' => $sources->values()->all(),
                ];
            })->filter()->values()->all();

        return [
            'user' => [
                'id' => (int) $snapshot['user']->id,
                'name' => $snapshot['user']->name,
                'email' => $snapshot['user']->email,
            ],
            'membership_status' => 'active',
            'groups' => $snapshot['groups']->values()->all(),
            'role_assignments' => $roleAssignments,
            'effective_permissions' => $effectivePermissions,
            'evaluated_at' => Carbon::now()->toIso8601String(),
            'scope' => ['type' => 'tenant', 'tenant_id' => $tenantId],
        ];
    }
}
