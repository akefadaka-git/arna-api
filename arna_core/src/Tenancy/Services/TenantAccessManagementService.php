<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroup;
use MaaleArna\Arna\Core\Security\Services\SecurityEventService;
use MaaleArna\Arna\Core\Security\Models\SecurityEvent;
use RuntimeException;

final class TenantAccessManagementService
{
    public function __construct(
        private readonly TenantContextService $context,
        private readonly SecurityEventService $securityEvents,
        private readonly AuthorizationService $authorization,
    ) {}

    public function tenantId(): int
    {
        return (int) $this->context->requireTenant()->id;
    }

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
        return Permission::query()->where('scope', 'tenant')->where(function ($query): void {
                $query->whereNull('tenant_id')->orWhere('tenant_id', $this->tenantId());
            })->where('is_active', true)->findOrFail($id);
    }

    private function validRole(Role $role): bool
    {
        return !$role->permissions()->where(function ($q): void {
            $q->where('permissions.is_active', false)
                ->orWhere('permissions.scope', '<>', 'tenant')
                ->orWhere(function ($tenantQuery): void {
                    $tenantQuery->whereNotNull('permissions.tenant_id')
                        ->where('permissions.tenant_id', '<>', $this->tenantId());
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
                ->where('gm.status', 'active')->where('tm.status', 'active')->where('u.is_active', true)->count();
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
        return DB::transaction(function () use ($data, $actorId): TenantGroup {
            $tenantId = $this->tenantId();
            abort_if(TenantGroup::query()->where('tenant_id', $tenantId)->where('slug', $data['slug'])->exists(), 422, 'The group slug is already in use in this tenant.');
            $group = TenantGroup::query()->create([
                'tenant_id' => $tenantId, 'name' => $data['name'], 'slug' => $data['slug'],
                'description' => $data['description'] ?? null, 'is_active' => true, 'created_by' => $actorId,
            ]);
            $this->recordAudit($actorId, 'tenant.access.group.created', ['group_id' => $group->id, 'slug' => $group->slug]);
            return $group;
        });
    }

    public function updateGroup(int $id, array $data): TenantGroup
    {
        return DB::transaction(function () use ($id, $data): TenantGroup {
            $group = $this->group($id);
            if (isset($data['slug'])) {
                abort_if(TenantGroup::query()->where('tenant_id', $this->tenantId())->where('slug', $data['slug'])->where('id', '<>', $id)->exists(), 422, 'The group slug is already in use in this tenant.');
            }
            $group->fill(array_intersect_key($data, array_flip(['name', 'slug', 'description', 'is_active'])));
            $group->save();
            $this->recordAudit((int) auth()->id(), 'tenant.access.group.updated', ['group_id' => $group->id, 'changed_fields' => array_keys($data)]);
            $this->clearGroupAuthorizationCaches($group->id);
            return $group->refresh();
        });
    }

    public function addMember(int $groupId, int $userId, int $actorId): array
    {
        return DB::transaction(function () use ($groupId, $userId, $actorId): array {
            $group = $this->group($groupId);
            abort_unless($group->is_active, 409, 'Inactive groups cannot receive members.');
            $user = $this->tenantUser($userId);
            $tenantId = $this->tenantId();
            $now = now();
            $key = ['tenant_id' => $tenantId, 'group_id' => $group->id, 'user_id' => $user->id];
            $values = ['status' => 'active', 'joined_at' => $now, 'revoked_at' => null, 'assigned_by' => $actorId, 'revoked_by' => null, 'reason' => null, 'updated_at' => $now];
            DB::table('tenant_group_memberships')->upsert(
                [$key + $values + ['created_at' => $now]],
                ['tenant_id', 'group_id', 'user_id'],
                array_keys($values),
            );
            $this->recordAudit($actorId, 'tenant.access.group.member_added', ['group_id' => $group->id, 'member_user_id' => $user->id]);
            $this->clearUserAuthorizationCache($user->id);
            return $key + ['status' => 'active'];
        });
    }

    public function revokeMember(int $groupId, int $userId, int $actorId, ?string $reason): void
    {
        DB::transaction(function () use ($groupId, $userId, $actorId, $reason): void {
            $group = $this->group($groupId);
            $membership = DB::table('tenant_group_memberships')->where('tenant_id', $this->tenantId())
                ->where('group_id', $group->id)->where('user_id', $userId)->where('status', 'active')
                ->lockForUpdate()->first();
            if ($membership !== null) {
                DB::table('tenant_group_memberships')->where('id', $membership->id)
                    ->update(['status' => 'revoked', 'revoked_at' => now(), 'revoked_by' => $actorId, 'reason' => $reason, 'updated_at' => now()]);
                $this->recordAudit($actorId, 'tenant.access.group.member_revoked', ['group_id' => $group->id, 'member_user_id' => $userId, 'reason' => $reason]);
                $this->clearUserAuthorizationCache($userId);
            }
        });
    }

    public function assignGroupRole(int $groupId, int $roleId, int $actorId, array $data): array
    {
        return DB::transaction(function () use ($groupId, $roleId, $actorId, $data): array {
            $group = $this->group($groupId);
            abort_unless($group->is_active, 409, 'Inactive groups cannot receive roles.');
            $role = $this->role($roleId);
            abort_unless($this->validRole($role), 422, 'Roles containing inactive or foreign permissions cannot be assigned.');
            $key = ['tenant_id' => $this->tenantId(), 'group_id' => $group->id, 'role_id' => $role->id];
            $assignment = $this->upsert('tenant_group_role_assignments', $key, $actorId, $data);
            $this->recordAudit($actorId, 'tenant.access.group.role_assigned', ['group_id' => $group->id, 'role_id' => $role->id, 'reason' => $data['reason'] ?? null]);
            $this->clearGroupAuthorizationCaches($group->id);
            return $assignment;
        });
    }

    public function assignUserRole(int $userId, int $roleId, int $actorId, array $data): array
    {
        return DB::transaction(function () use ($userId, $roleId, $actorId, $data): array {
            $user = $this->tenantUser($userId);
            $role = $this->role($roleId);
            abort_unless($this->validRole($role), 422, 'Roles containing inactive or foreign permissions cannot be assigned.');
            $key = ['tenant_id' => $this->tenantId(), 'user_id' => $user->id, 'role_id' => $role->id];
            $assignment = $this->upsert('tenant_user_role_assignments', $key, $actorId, $data);
            $this->recordAudit($actorId, 'tenant.access.user.role_assigned', ['target_user_id' => $user->id, 'role_id' => $role->id, 'reason' => $data['reason'] ?? null]);
            $this->clearUserAuthorizationCache($user->id);
            return $assignment;
        });
    }

    private function upsert(string $table, array $key, int $actorId, array $data): array
    {
        $now = now();
        $values = ['status' => 'active', 'starts_at' => $this->databaseDate($data['starts_at'] ?? null), 'ends_at' => $this->databaseDate($data['ends_at'] ?? null),
            'assigned_by' => $actorId, 'revoked_by' => null, 'revoked_at' => null, 'reason' => $data['reason'] ?? null, 'updated_at' => $now];
        DB::table($table)->upsert(
            [$key + $values + ['created_at' => $now]],
            array_keys($key),
            array_keys($values),
        );
        return (array) DB::table($table)->where($key)->first();
    }

    public function revokeGroupRole(int $assignmentId, int $actorId, ?string $reason): void
    {
        DB::transaction(function () use ($assignmentId, $actorId, $reason): void {
            $assignment = DB::table('tenant_group_role_assignments')->where('tenant_id', $this->tenantId())->where('id', $assignmentId)->where('status', 'active')->lockForUpdate()->first();
            if ($assignment === null) {
                return;
            }
            DB::table('tenant_group_role_assignments')->where('id', $assignmentId)->update(['status' => 'revoked', 'revoked_by' => $actorId, 'revoked_at' => now(), 'reason' => $reason, 'updated_at' => now()]);
            $this->recordAudit($actorId, 'tenant.access.group.role_revoked', ['assignment_id' => $assignmentId, 'group_id' => $assignment->group_id, 'role_id' => $assignment->role_id, 'reason' => $reason]);
            $this->clearGroupAuthorizationCaches((int) $assignment->group_id);
        });
    }

    public function assignPermission(string $subjectType, int $subjectId, int $permissionId, int $actorId, array $data): array
    {
        return DB::transaction(function () use ($subjectType, $subjectId, $permissionId, $actorId, $data): array {
            if ($subjectType === 'group') {
                $this->group($subjectId);
            } else {
                $this->tenantUser($subjectId);
            }
            $permission = $this->permission($permissionId);
            $key = ['tenant_id' => $this->tenantId(), 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'permission_id' => $permission->id];
            $now = now();
            $values = ['scope_type' => $data['scope_type'] ?? 'tenant', 'status' => 'active', 'starts_at' => $this->databaseDate($data['starts_at'] ?? null),
                'ends_at' => $this->databaseDate($data['ends_at'] ?? null), 'assigned_by' => $actorId, 'revoked_by' => null, 'revoked_at' => null,
                'reason' => $data['reason'] ?? null, 'updated_at' => $now];
            DB::table('scoped_permission_assignments')->upsert(
                [$key + $values + ['created_at' => $now]],
                array_keys($key),
                array_keys($values),
            );
            $assignment = (array) DB::table('scoped_permission_assignments')->where($key)->first();
            $this->recordAudit($actorId, 'tenant.access.permission.assigned', ['subject_type' => $subjectType, 'subject_id' => $subjectId, 'permission_id' => $permission->id, 'reason' => $data['reason'] ?? null]);
            $subjectType === 'group' ? $this->clearGroupAuthorizationCaches($subjectId) : $this->clearUserAuthorizationCache($subjectId);
            return $assignment;
        });
    }

    public function assignPolicy(string $type, int $targetId, int $actorId, array $data): array
    {
        return DB::transaction(function () use ($type, $targetId, $actorId, $data): array {
            $target = $type === 'role' ? $this->role($targetId) : $this->permission($targetId);
            if ($type === 'role') {
                abort_unless($this->validRole($target), 422, 'Roles containing inactive or foreign permissions cannot be assigned.');
            }
            $tenantId = $this->tenantId();
            $key = ['tenant_id' => $tenantId, 'assignment_type' => $type, 'target_id' => $targetId,
                'role_id' => $type === 'role' ? $targetId : null, 'permission_id' => $type === 'permission' ? $targetId : null];
            $now = now();
            $values = ['status' => 'active', 'starts_at' => $this->databaseDate($data['starts_at'] ?? null), 'ends_at' => $this->databaseDate($data['ends_at'] ?? null),
                'assigned_by' => $actorId, 'revoked_by' => null, 'revoked_at' => null,
                'reason' => $data['reason'] ?? null, 'updated_at' => $now];
            DB::table('tenant_policy_assignments')->upsert(
                [$key + $values + ['created_at' => $now]],
                ['tenant_id', 'assignment_type', 'target_id'],
                array_keys($values),
            );
            $assignment = (array) DB::table('tenant_policy_assignments')->where('tenant_id', $tenantId)
                ->where('assignment_type', $type)->where('target_id', $targetId)->first();
            $this->recordAudit($actorId, 'tenant.access.policy.assigned', ['assignment_type' => $type, 'target_id' => $targetId, 'reason' => $data['reason'] ?? null]);
            $this->clearTenantAuthorizationCaches();
            return $assignment;
        });
    }

    public function archiveGroup(int $groupId, int $actorId, ?string $reason): void
    {
        DB::transaction(function () use ($groupId, $actorId, $reason): void {
            $group = $this->group($groupId);
            $group->forceFill(['is_active' => false])->save();
            $group->delete();
            $this->recordAudit($actorId, 'tenant.access.group.archived', ['group_id' => $group->id, 'reason' => $reason]);
            $this->clearGroupAuthorizationCaches($group->id);
        });
    }

    public function revokeUserRole(int $userId, int $roleId, int $actorId, ?string $reason): void
    {
        DB::transaction(function () use ($userId, $roleId, $actorId, $reason): void {
            $user = $this->tenantUserForRevocation($userId);
            $role = Role::query()->where('id', $roleId)->where('scope', 'tenant')
                ->where('tenant_id', $this->tenantId())->firstOrFail();
            $row = DB::table('tenant_user_role_assignments')->where('tenant_id', $this->tenantId())
                ->where('user_id', $user->id)->where('role_id', $roleId)->where('status', 'active')->lockForUpdate()->first();
            if ($row === null) {
                return;
            }

            $membershipStatus = DB::table('tenant_memberships')->where('tenant_id', $this->tenantId())
                ->where('user_id', $userId)->value('status');
            if ($role->slug === 'tenant_admin' && $membershipStatus === 'active' && $user->is_active) {
                $effectiveRoles = $this->assignments($userId)['roles'];
                $hasEffectiveDirectRole = collect($effectiveRoles)->contains(
                    fn (array $assignment): bool => (int) $assignment['role_id'] === $roleId
                        && $assignment['source_type'] === 'user',
                );
                $hasAnotherSource = collect($effectiveRoles)->contains(
                    fn (array $assignment): bool => (int) $assignment['role_id'] === $roleId
                        && $assignment['source_type'] !== 'user',
                );

                if ($hasEffectiveDirectRole && !$hasAnotherSource) {
                    $otherAdminIds = DB::table('tenant_memberships as tm')
                        ->join('users as u', 'u.id', '=', 'tm.user_id')
                        ->where('tm.tenant_id', $this->tenantId())
                        ->where('tm.status', 'active')
                        ->where('u.is_active', true)
                        ->where('tm.user_id', '<>', $userId)
                        ->pluck('tm.user_id');

                    $hasOtherActiveAdmin = false;
                    foreach ($otherAdminIds as $otherAdminId) {
                        $otherAdmin = User::query()->find((int) $otherAdminId);
                        if ($otherAdmin !== null && $this->authorization->hasRole('tenant_admin', $otherAdmin, $this->tenantId())) {
                            $hasOtherActiveAdmin = true;
                            break;
                        }
                    }

                    abort_unless($hasOtherActiveAdmin, 409, 'The last active tenant administrator role cannot be revoked.');
                }
            }

            DB::table('tenant_user_role_assignments')->where('id', $row->id)->update([
                'status' => 'revoked', 'revoked_by' => $actorId, 'revoked_at' => now(),
                'reason' => $reason, 'updated_at' => now(),
            ]);
            $this->recordAudit($actorId, 'tenant.access.user.role_revoked', ['target_user_id' => $user->id, 'role_id' => $roleId, 'reason' => $reason]);
            $this->clearUserAuthorizationCache($user->id);
        });
    }

    public function revokePermission(string $subjectType, int $subjectId, int $permissionId, int $actorId, ?string $reason): void
    {
        DB::transaction(function () use ($subjectType, $subjectId, $permissionId, $actorId, $reason): void {
            if ($subjectType === 'group') {
                $this->assertGroupExistsForRevocation($subjectId);
            } else {
                $this->tenantUserForRevocation($subjectId);
            }
            abort_unless(DB::table('permissions')->where('id', $permissionId)->where('scope', 'tenant')
                ->where(function ($query): void {
                    $query->whereNull('tenant_id')->orWhere('tenant_id', $this->tenantId());
                })->exists(), 404);
            $row = DB::table('scoped_permission_assignments')->where('tenant_id', $this->tenantId())
                ->where('subject_type', $subjectType)->where('subject_id', $subjectId)
                ->where('permission_id', $permissionId)->where('status', 'active')->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            DB::table('scoped_permission_assignments')->where('id', $row->id)->update([
                'status' => 'revoked', 'revoked_by' => $actorId, 'revoked_at' => now(),
                'reason' => $reason, 'updated_at' => now(),
            ]);
            $this->recordAudit($actorId, 'tenant.access.permission.revoked', [
                'subject_type' => $subjectType, 'subject_id' => $subjectId,
                'permission_id' => $permissionId, 'reason' => $reason,
            ]);
            $subjectType === 'group' ? $this->clearGroupAuthorizationCaches($subjectId) : $this->clearUserAuthorizationCache($subjectId);
        });
    }

    public function revokePolicy(string $type, int $targetId, int $actorId, ?string $reason): void
    {
        DB::transaction(function () use ($type, $targetId, $actorId, $reason): void {
            if ($type === 'role') {
                abort_unless(DB::table('roles')->where('id', $targetId)->where('scope', 'tenant')
                    ->where('tenant_id', $this->tenantId())->exists(), 404);
            } else {
                abort_unless(DB::table('permissions')->where('id', $targetId)->where('scope', 'tenant')
                    ->where(function ($query): void {
                        $query->whereNull('tenant_id')->orWhere('tenant_id', $this->tenantId());
                    })->exists(), 404);
            }
            $row = DB::table('tenant_policy_assignments')->where('tenant_id', $this->tenantId())
                ->where('assignment_type', $type)->where('target_id', $targetId)
                ->where('status', 'active')->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            DB::table('tenant_policy_assignments')->where('id', $row->id)->update([
                'status' => 'revoked', 'revoked_by' => $actorId, 'revoked_at' => now(),
                'reason' => $reason, 'updated_at' => now(),
            ]);
            $this->recordAudit($actorId, 'tenant.access.policy.revoked', [
                'assignment_type' => $type, 'target_id' => $targetId, 'reason' => $reason,
            ]);
            $this->clearTenantAuthorizationCaches();
        });
    }

    private function tenantUserForRevocation(int $userId): User
    {
        $user = User::query()->findOrFail($userId);
        abort_unless(DB::table('tenant_memberships')->where('tenant_id', $this->tenantId())
            ->where('user_id', $userId)->exists(), 404);

        return $user;
    }

    private function assertGroupExistsForRevocation(int $groupId): void
    {
        abort_unless(DB::table('tenant_groups')->where('tenant_id', $this->tenantId())
            ->where('id', $groupId)->exists(), 404);
    }

    private function clearUserAuthorizationCache(int $userId): void
    {
        $user = User::query()->find($userId);
        if ($user !== null) {
            $this->authorization->clearUserCache($user);
        }
    }

    private function clearGroupAuthorizationCaches(int $groupId): void
    {
        $userIds = DB::table('tenant_group_memberships as gm')
            ->join('tenant_memberships as tm', function ($join): void {
                $join->on('tm.tenant_id', '=', 'gm.tenant_id')->on('tm.user_id', '=', 'gm.user_id');
            })
            ->where('gm.tenant_id', $this->tenantId())
            ->where('gm.group_id', $groupId)
            ->where('gm.status', 'active')
            ->where('tm.status', 'active')
            ->pluck('gm.user_id')->unique();
        foreach ($userIds as $userId) {
            $this->clearUserAuthorizationCache((int) $userId);
        }
    }

    private function clearTenantAuthorizationCaches(): void
    {
        $userIds = DB::table('tenant_memberships')->where('tenant_id', $this->tenantId())
            ->where('status', 'active')->pluck('user_id')->unique();
        foreach ($userIds as $userId) {
            $this->clearUserAuthorizationCache((int) $userId);
        }
    }

    private function recordAudit(int $actorId, string $eventType, array $details): void
    {
        $event = $this->securityEvents->log(
            $eventType,
            ['tenant_id' => $this->tenantId(), 'user_id' => $actorId, ...$details],
            'info',
            'Tenant access administration event: '.$eventType,
        );

        if ($event === null) {
            throw new RuntimeException('Tenant access mutation was rolled back because its security event could not be persisted.');
        }
    }

    public function auditTrail(?int $targetUserId = null): array
    {
        $query = SecurityEvent::query()
            ->where('tenant_id', $this->tenantId())
            ->where(function ($query): void {
                $query->where('event_type', 'like', 'tenant.access.%')
                    ->orWhere('event_type', 'like', 'tenant.membership.%');
            });

        if ($targetUserId !== null) {
            // Include both actions performed by the selected user and events
            // whose structured audit payload identifies them as the target.
            $this->tenantUserForAudit($targetUserId);
            $query->where(function ($events) use ($targetUserId): void {
                $events->where('user_id', $targetUserId)
                    ->orWhere('event_data->target_user_id', $targetUserId)
                    ->orWhere('event_data->member_user_id', $targetUserId)
                    ->orWhere(function ($subject) use ($targetUserId): void {
                        $subject->where('event_data->subject_type', 'user')
                            ->where('event_data->subject_id', $targetUserId);
                    });
            });
        }

        return $query->orderByDesc('created_at')->paginate(50)->toArray();
    }

    private function tenantUserForAudit(int $userId): void
    {
        abort_unless(DB::table('tenant_memberships')->where('tenant_id', $this->tenantId())
            ->where('user_id', $userId)->exists(), 404, 'Tenant membership was not found.');
    }

    private function like(string $column, string $term, $query): void
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term));
        $query->orWhereRaw("LOWER($column) LIKE ? ESCAPE '!'", ['%'.$escaped.'%']);
    }

    public function users(?string $search): array
    {
        $tenantId = $this->tenantId();
        $query = User::query()->select('users.*')->join('tenant_memberships as tm', fn ($join) => $join->on('tm.user_id', '=', 'users.id')->where('tm.tenant_id', '=', $tenantId)->where('tm.status', '=', 'active'))->where('users.is_active', true);
        if ($search !== null && $search !== '') {
            $query->where(function ($q) use ($search): void {
                foreach (['users.first_name_am', 'users.father_name_am', 'users.grandfather_name_am', 'users.first_name_en', 'users.father_name_en', 'users.grandfather_name_en', 'users.email'] as $column) {
                    $this->like($column, $search, $q);
                }
            });
        }
        return $query->orderBy('users.id')->paginate(50)->toArray();
    }

    public function user(int $id): User
    {
        return $this->tenantUser($id);
    }

    public function roles(?string $search): array
    {
        $tenantId = $this->tenantId();
        $query = Role::query()->where('scope', 'tenant')->where('tenant_id', $tenantId)->where('is_active', true)
            ->withCount(['permissions as permissions_count' => fn ($q) => $q->where(function ($q) use ($tenantId): void { $q->whereNull('permissions.tenant_id')->orWhere('permissions.tenant_id', $tenantId); })
                ->where('permissions.scope', 'tenant')->where('permissions.is_active', true)]);
        if ($search !== null && $search !== '') {
            $query->where(function ($q) use ($search): void {
                foreach (['roles.name_en', 'roles.name_am', 'roles.slug'] as $column) {
                    $this->like($column, $search, $q);
                }
            });
        }
        return $query->orderBy('name_en')->paginate(50)->toArray();
    }

    public function roleDetail(int $id): array
    {
        $role = $this->role($id);
        $permissions = $role->permissions()->where(function ($q): void { $q->whereNull('permissions.tenant_id')->orWhere('permissions.tenant_id', $this->tenantId()); })->where('permissions.scope', 'tenant')->where('permissions.is_active', true)->orderBy('permissions.slug')->get();
        return [...$role->toArray(), 'permissions' => $permissions];
    }

    public function permissions(?string $search): array
    {
        $query = Permission::query()->where('scope', 'tenant')->where(function ($q): void { $q->whereNull('tenant_id')->orWhere('tenant_id', $this->tenantId()); })->where('is_active', true);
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
            ->where('tm.status', 'active')->where('group_user.is_active', true)->where('g.is_active', true)->whereNull('g.deleted_at')->get(['g.id', 'g.slug']);
        $direct = $this->effectiveQuery(DB::table('tenant_user_role_assignments')->where('tenant_id', $tenantId)->where('user_id', $user->id))->get();
        foreach ($direct as $row) {
            $roles[] = ['source_type' => 'user', 'role_id' => $row->role_id];
        }
        foreach (DB::table('user_has_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->where('ur.user_id', $user->id)->where('r.scope', 'tenant')->where('r.tenant_id', $tenantId)
            ->where('r.is_active', true)->get(['r.id as role_id']) as $row) {
            $roles[] = ['source_type' => 'legacy_user', 'role_id' => $row->role_id];
        }
        $groupIds = $groups->pluck('id')->all();
        if ($groupIds) {
            foreach ($this->effectiveQuery(DB::table('tenant_group_role_assignments')->where('tenant_id', $tenantId)->whereIn('group_id', $groupIds))->get() as $row) {
                $roles[] = ['source_type' => 'group', 'role_id' => $row->role_id];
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
            $permissions[] = ['source_type' => 'user', 'permission_id' => $row->permission_id];
        }
        if ($groupIds) {
            foreach ($this->effectiveQuery(DB::table('scoped_permission_assignments')->where('tenant_id', $tenantId)->where('subject_type', 'group')->whereIn('subject_id', $groupIds))->get() as $row) {
                $permissions[] = ['source_type' => 'group', 'permission_id' => $row->permission_id];
            }
        }
        $roleIds = collect($roles)->pluck('role_id')->unique()->all();
        if ($roleIds) {
            foreach (DB::table('role_has_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')->whereIn('rp.role_id', $roleIds)->where(function ($q) use ($tenantId): void { $q->whereNull('p.tenant_id')->orWhere('p.tenant_id', $tenantId); })
                ->where('p.scope', 'tenant')->where('p.is_active', true)->get(['rp.role_id', 'rp.permission_id']) as $row) {
                $permissions[] = ['source_type' => 'role', 'role_id' => $row->role_id, 'permission_id' => $row->permission_id];
            }
        }
        foreach (DB::table('user_has_permissions as up')->join('permissions as p', 'p.id', '=', 'up.permission_id')->where('up.user_id', $user->id)->where(function ($q) use ($tenantId): void { $q->whereNull('p.tenant_id')->orWhere('p.tenant_id', $tenantId); })
            ->where('p.scope', 'tenant')->where('p.is_active', true)->get(['up.permission_id']) as $row) {
            $permissions[] = ['source_type' => 'legacy_user', 'permission_id' => $row->permission_id];
        }
        $valid = Permission::query()->where('scope', 'tenant')->where(function ($q) use ($tenantId): void { $q->whereNull('tenant_id')->orWhere('tenant_id', $tenantId); })->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $permissions = array_values(array_filter($permissions, fn ($p) => in_array((int) $p['permission_id'], $valid, true)));
        $roles = array_values(array_filter($roles, fn ($r) => Role::query()->where('id', $r['role_id'])->where('scope', 'tenant')->where('tenant_id', $tenantId)->where('is_active', true)->exists()));
        return ['user' => $user, 'groups' => $groups, 'roles' => $roles, 'permissions' => $permissions];
    }
}
