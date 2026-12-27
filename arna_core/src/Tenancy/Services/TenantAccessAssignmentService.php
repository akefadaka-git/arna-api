<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Tenancy\Models\ScopedPermissionAssignment;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroup;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroupMembership;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroupRoleAssignment;
use MaaleArna\Arna\Core\Tenancy\Models\TenantPolicyAssignment;
use MaaleArna\Arna\Core\Authorization\Models\UserRoleAssignment;

final class TenantAccessAssignmentService
{
    public function __construct(
        private readonly TenantContextService $tenantContext,
        private readonly AuthorizationService $authorization,
    ) {
    }

    public function createGroup(User $actor, string $name, string $slug): TenantGroup
    {
        $tenant = $this->tenantForActor($actor);

        return TenantGroup::query()->create([
            'tenant_id' => $tenant->id,
            'name' => trim($name),
            'slug' => strtolower(trim($slug)),
            'is_active' => true,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
    }

    public function addGroupMember(User $actor, int $groupId, int $userId, string $reason, ?\DateTimeInterface $validFrom = null, ?\DateTimeInterface $validUntil = null): TenantGroupMembership
    {
        $tenant = $this->tenantForActor($actor);
        $this->assertReasonAndWindow($reason, $validFrom, $validUntil);

        $record = DB::transaction(function () use ($tenant, $actor, $groupId, $userId, $reason, $validFrom, $validUntil) {
            $group = TenantGroup::query()->where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($groupId);
            abort_unless($group->is_active && $group->deleted_at === null, 404);
            $this->assertTenantMember($tenant, $userId, true, true);
            $this->expirePrior(TenantGroupMembership::query()->where('tenant_id', $tenant->id)
                ->where('group_id', $group->id)->where('user_id', $userId));

            return TenantGroupMembership::query()->create([
                'tenant_id' => $tenant->id, 'group_id' => $group->id, 'user_id' => $userId,
                ...$this->lifecycleValues($actor, $reason, $validFrom, $validUntil),
            ]);
        });

        $this->clearUserCaches([$userId]);
        return $record;
    }

    public function assignUserRole(User $actor, int $userId, int $roleId, string $reason, ?\DateTimeInterface $validFrom = null, ?\DateTimeInterface $validUntil = null): UserRoleAssignment
    {
        $tenant = $this->tenantForActor($actor);
        $this->assertReasonAndWindow($reason, $validFrom, $validUntil);

        $record = DB::transaction(function () use ($tenant, $actor, $userId, $roleId, $reason, $validFrom, $validUntil) {
            $this->assertTenantMember($tenant, $userId, true);
            $role = $this->eligibleRole($tenant, $roleId);

            UserRoleAssignment::query()->where('tenant_id', $tenant->id)
                ->where('user_id', $userId)->where('role_id', $role->id)
                ->where('status', 'active')->update([
                    'status' => 'revoked', 'revoked_at' => now(),
                    'revoked_by' => $actor->id, 'updated_at' => now(),
                ]);

            DB::table('user_has_roles')->updateOrInsert(
                ['user_id' => $userId, 'role_id' => $role->id],
                ['assigned_at' => now(), 'assigned_by' => $actor->id]
            );

            return UserRoleAssignment::query()->create([
                'user_id' => $userId, 'role_id' => $role->id,
                'tenant_id' => $tenant->id, 'scope_type' => 'tenant',
                'scope_id' => $tenant->id, 'status' => 'active',
                'starts_at' => $validFrom ?? now(), 'expires_at' => $validUntil,
                'assigned_by' => $actor->id, 'reason' => trim($reason),
            ]);
        });

        $this->clearUserCaches([$userId]);
        return $record;
    }

    public function assignGroupRole(User $actor, int $groupId, int $roleId, string $reason, ?\DateTimeInterface $validFrom = null, ?\DateTimeInterface $validUntil = null): TenantGroupRoleAssignment
    {
        $tenant = $this->tenantForActor($actor);
        $this->assertReasonAndWindow($reason, $validFrom, $validUntil);

        [$record, $userIds] = DB::transaction(function () use ($tenant, $actor, $groupId, $roleId, $reason, $validFrom, $validUntil) {
            $group = TenantGroup::query()->where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($groupId);
            abort_unless($group->is_active && $group->deleted_at === null, 404);
            $role = $this->eligibleRole($tenant, $roleId);
            $this->expirePrior(TenantGroupRoleAssignment::query()->where('tenant_id', $tenant->id)
                ->where('group_id', $group->id)->where('role_id', $role->id));
            $record = TenantGroupRoleAssignment::query()->create([
                'tenant_id' => $tenant->id, 'group_id' => $group->id, 'role_id' => $role->id,
                ...$this->lifecycleValues($actor, $reason, $validFrom, $validUntil),
            ]);
            $userIds = TenantGroupMembership::query()->effective()->where('tenant_id', $tenant->id)
                ->where('group_id', $group->id)->pluck('user_id')->all();

            return [$record, $userIds];
        });

        $this->clearUserCaches($userIds);
        return $record;
    }

    public function assignScopedPermission(User $actor, string $subjectType, int $subjectId, int $permissionId, string $reason, ?\DateTimeInterface $validFrom = null, ?\DateTimeInterface $validUntil = null): ScopedPermissionAssignment
    {
        $tenant = $this->tenantForActor($actor);
        $this->assertReasonAndWindow($reason, $validFrom, $validUntil);
        if (! in_array($subjectType, [ScopedPermissionAssignment::SUBJECT_USER, ScopedPermissionAssignment::SUBJECT_GROUP], true)) {
            throw ValidationException::withMessages(['subject_type' => 'Only user and group subjects are supported.']);
        }

        [$record, $userIds] = DB::transaction(function () use ($tenant, $actor, $subjectType, $subjectId, $permissionId, $reason, $validFrom, $validUntil) {
            if ($subjectType === ScopedPermissionAssignment::SUBJECT_USER) {
                $this->assertTenantMember($tenant, $subjectId, true, true);
                $userIds = [$subjectId];
            } else {
                $group = TenantGroup::query()->where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($subjectId);
                abort_unless($group->is_active && $group->deleted_at === null, 404);
                $userIds = TenantGroupMembership::query()->effective()->where('tenant_id', $tenant->id)
                    ->where('group_id', $group->id)->pluck('user_id')->all();
            }

            $permission = $this->eligibleScopedPermission($tenant, $permissionId);
            $query = ScopedPermissionAssignment::query()->where('tenant_id', $tenant->id)
                ->where('subject_type', $subjectType)->where('subject_id', $subjectId)
                ->where('permission_id', $permission->id)->where('scope_type', ScopedPermissionAssignment::SCOPE_TENANT);
            $this->expirePrior($query);

            $record = ScopedPermissionAssignment::query()->create([
                'tenant_id' => $tenant->id, 'subject_type' => $subjectType, 'subject_id' => $subjectId,
                'permission_id' => $permission->id, 'scope_type' => ScopedPermissionAssignment::SCOPE_TENANT,
                ...$this->lifecycleValues($actor, $reason, $validFrom, $validUntil),
            ]);

            return [$record, $userIds];
        });

        $this->clearUserCaches($userIds);
        return $record;
    }

    public function assignTenantPolicy(User $actor, string $assignmentType, int $targetId, string $reason, ?\DateTimeInterface $validFrom = null, ?\DateTimeInterface $validUntil = null): TenantPolicyAssignment
    {
        $tenant = $this->tenantForActor($actor);
        $this->assertReasonAndWindow($reason, $validFrom, $validUntil);
        if (! in_array($assignmentType, [TenantPolicyAssignment::TYPE_ROLE, TenantPolicyAssignment::TYPE_PERMISSION], true)) {
            throw ValidationException::withMessages(['assignment_type' => 'Only role and permission policies are supported.']);
        }

        [$record, $userIds] = DB::transaction(function () use ($tenant, $actor, $assignmentType, $targetId, $reason, $validFrom, $validUntil) {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedTenant->is_active && $lockedTenant->deleted_at === null, 403);
            $target = $assignmentType === TenantPolicyAssignment::TYPE_ROLE
                ? $this->eligibleRole($tenant, $targetId)
                : $this->eligiblePermission($tenant, $targetId);

            $query = TenantPolicyAssignment::query()->where('tenant_id', $tenant->id)->where('assignment_type', $assignmentType)
                ->where($assignmentType === TenantPolicyAssignment::TYPE_ROLE ? 'role_id' : 'permission_id', $target->id);
            $this->expirePrior($query);

            $record = TenantPolicyAssignment::query()->create([
                'tenant_id' => $tenant->id, 'assignment_type' => $assignmentType,
                'role_id' => $assignmentType === TenantPolicyAssignment::TYPE_ROLE ? $target->id : null,
                'permission_id' => $assignmentType === TenantPolicyAssignment::TYPE_PERMISSION ? $target->id : null,
                ...$this->lifecycleValues($actor, $reason, $validFrom, $validUntil),
            ]);
            $userIds = DB::table('tenant_memberships')->where('tenant_id', $tenant->id)
                ->where('status', 'active')->pluck('user_id')->all();

            return [$record, $userIds];
        });

        $this->clearUserCaches($userIds);
        return $record;
    }

    public function revoke(User $actor, string $kind, int $id, string $reason): Model
    {
        $tenant = $this->tenantForActor($actor);
        if (mb_strlen(trim($reason)) < 5) {
            throw ValidationException::withMessages(['reason' => 'A meaningful revocation reason is required.']);
        }

        [$record, $userIds] = DB::transaction(function () use ($tenant, $actor, $kind, $id, $reason) {
            [$class, $usersColumn] = match ($kind) {
                'group_member' => [TenantGroupMembership::class, 'user_id'],
                'user_role' => [UserRoleAssignment::class, 'user_id'],
                'group_role' => [TenantGroupRoleAssignment::class, null],
                'scoped_permission' => [ScopedPermissionAssignment::class, null],
                'tenant_policy' => [TenantPolicyAssignment::class, null],
                default => throw ValidationException::withMessages(['kind' => 'Unsupported assignment type.']),
            };

            $record = $class::query()->where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($id);
            if ($record->status !== 'active') {
                throw ValidationException::withMessages(['assignment' => 'Only active assignments can be revoked.']);
            }

            if ($kind === 'group_role') {
                $userIds = TenantGroupMembership::query()->effective()->where('tenant_id', $tenant->id)
                    ->where('group_id', $record->group_id)->pluck('user_id')->all();
            } elseif ($kind === 'scoped_permission') {
                $userIds = $record->subject_type === 'user' ? [$record->subject_id] :
                    TenantGroupMembership::query()->effective()->where('tenant_id', $tenant->id)
                        ->where('group_id', $record->subject_id)->pluck('user_id')->all();
            } elseif ($kind === 'tenant_policy') {
                $userIds = DB::table('tenant_memberships')->where('tenant_id', $tenant->id)
                    ->where('status', 'active')->pluck('user_id')->all();
            } else {
                $userIds = [$record->{$usersColumn}];
            }

            $revocation = [
                'status' => 'revoked', 'revoked_at' => now(), 'revoked_by' => $actor->id,
                'updated_at' => now(),
            ];
            if ($kind !== 'user_role') {
                $revocation['revocation_reason'] = trim($reason);
            }
            $record->forceFill($revocation)->save();

            return [$record, $userIds];
        });

        $this->clearUserCaches($userIds);
        return $record;
    }

    private function tenantForActor(User $actor): Tenant
    {
        $tenant = $this->tenantContext->requireTenant();
        abort_unless($tenant->is_active && $tenant->deleted_at === null, 403);
        abort_unless($actor->is_active && $actor->deleted_at === null, 403);
        $this->assertTenantMember($tenant, (int) $actor->id, true);

        return $tenant;
    }

    private function assertTenantMember(Tenant $tenant, int $userId, bool $lock = false, bool $conceal = false): void
    {
        $query = DB::table('tenant_memberships')->where('tenant_id', $tenant->id)
            ->where('user_id', $userId)->where('status', 'active');

        if ($lock) {
            // Use a concrete locking read rather than EXISTS so InnoDB locks
            // the tenant-membership row that serializes concurrent grants.
            $membership = $query->lockForUpdate()->first();
            abort_unless($membership !== null, $conceal ? 404 : 403);
        } else {
            abort_unless($query->exists(), $conceal ? 404 : 403);
        }

        abort_unless(User::query()->whereKey($userId)->where('is_active', true)->whereNull('deleted_at')->exists(), $conceal ? 404 : 403);
    }

    private function eligibleRole(Tenant $tenant, int $roleId): Role
    {
        $role = Role::query()->whereKey($roleId)->where('tenant_id', $tenant->id)
            ->where('scope', 'tenant')->where('is_active', true)->whereNull('deleted_at')->first();
        abort_if($role === null, 404, 'An active tenant-scoped role owned by this tenant is required.');

        $invalidPermission = DB::table('role_has_permissions as rp')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role_id', $role->id)
            ->where(function ($query) use ($tenant): void {
                $query->where('p.is_active', false)->orWhereNotNull('p.deleted_at')
                    ->orWhere('p.scope', '<>', 'tenant')
                    ->orWhere(fn ($permission) => $permission->whereNotNull('p.tenant_id')->where('p.tenant_id', '<>', $tenant->id));
            })->exists();
        if ($invalidPermission) {
            throw ValidationException::withMessages(['role_id' => 'The role contains a permission that is inactive or outside this tenant.']);
        }

        return $role;
    }

    private function eligibleScopedPermission(Tenant $tenant, int $permissionId): Permission
    {
        $permission = Permission::query()->whereKey($permissionId)
            ->where('scope', 'tenant')->where('is_active', true)->whereNull('deleted_at')
            ->where(function ($query) use ($tenant): void {
                $query->whereNull('tenant_id')->orWhere('tenant_id', $tenant->id);
            })->first();
        abort_if($permission === null, 404, 'An active shared or tenant-owned permission is required.');

        return $permission;
    }

    private function eligiblePermission(Tenant $tenant, int $permissionId): Permission
    {
        $permission = Permission::query()->whereKey($permissionId)->where('tenant_id', $tenant->id)
            ->where('scope', 'tenant')->where('is_active', true)->whereNull('deleted_at')->first();
        abort_if($permission === null, 404, 'An active permission owned by this tenant is required.');

        return $permission;
    }

    private function lifecycleValues(User $actor, string $reason, ?\DateTimeInterface $validFrom, ?\DateTimeInterface $validUntil): array
    {
        return [
            'status' => 'active', 'assigned_at' => now(), 'assigned_by' => $actor->id,
            'reason' => trim($reason), 'valid_from' => $validFrom ?? now(), 'valid_until' => $validUntil,
        ];
    }

    private function assertReasonAndWindow(string $reason, ?\DateTimeInterface $validFrom, ?\DateTimeInterface $validUntil): void
    {
        if (mb_strlen(trim($reason)) < 5) {
            throw ValidationException::withMessages(['reason' => 'A meaningful assignment reason is required.']);
        }
        if ($validUntil !== null && $validUntil <= ($validFrom ?? now())) {
            throw ValidationException::withMessages(['valid_until' => 'The end of the validity window must be later than its start.']);
        }
    }

    private function expirePrior($query): void
    {
        $now = now();

        // The caller holds a lock on the stable parent row (tenant member,
        // group, or tenant), serializing attempts for this assignment target.
        // Expire elapsed rows first, then reject any still-active lifecycle row.
        (clone $query)->where('status', 'active')->whereNotNull('valid_until')->where('valid_until', '<=', $now)
            ->update(['status' => 'expired', 'expired_at' => $now, 'updated_at' => $now]);

        if ((clone $query)->where('status', 'active')->exists()) {
            abort(409, 'An active assignment already exists for this tenant subject and target.');
        }
    }

    private function clearUserCaches(array $userIds): void
    {
        foreach (array_unique(array_filter(array_map('intval', $userIds))) as $userId) {
            $user = User::query()->find($userId);
            if ($user !== null) {
                $this->authorization->clearUserCache($user);
            }
        }
    }
}
