<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        if ($userId === (int) $actor->id) {
            throw ValidationException::withMessages(['user_id' => 'Self-enrollment in tenant groups is not permitted.']);
        }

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

    public function assignUserRole(User $actor, int $userId, int $roleId, string $reason, ?\DateTimeInterface $validFrom = null, ?\DateTimeInterface $validUntil = null, array $scope = []): UserRoleAssignment
    {
        $tenant = $this->tenantForActor($actor);
        $this->assertReasonAndWindow($reason, $validFrom, $validUntil);
        if ($userId === (int) $actor->id) {
            throw ValidationException::withMessages(['user_id' => 'Direct self-role grants are not permitted.']);
        }

        $record = DB::transaction(function () use ($tenant, $actor, $userId, $roleId, $reason, $validFrom, $validUntil, $scope) {
            $this->assertTenantMember($tenant, $userId, true);
            $membership = DB::table('tenant_memberships')->where('tenant_id', $tenant->id)
                ->where('user_id', $userId)->where('status', 'active')->lockForUpdate()->first();
            abort_if($membership === null, 404);
            $role = $this->eligibleRole($tenant, $roleId);

            // Atomically ensure and lock the canonical membership pivot before checking the scope ledger.
            DB::table('user_has_roles')->insertOrIgnore([
                'user_id' => $userId, 'role_id' => $role->id,
                'assigned_at' => now(), 'assigned_by' => $actor->id,
            ]);
            DB::table('user_has_roles')->where('user_id', $userId)->where('role_id', $role->id)
                ->update(['assigned_at' => now(), 'assigned_by' => $actor->id]);
            DB::table('user_has_roles')->where('user_id', $userId)->where('role_id', $role->id)
                ->lockForUpdate()->first();

            $priorAssignments = UserRoleAssignment::query()->where('tenant_id', $tenant->id)
                ->where('user_id', $userId)->where('role_id', $role->id)
                ->where('status', 'active')->lockForUpdate()->get();
            foreach ($priorAssignments as $prior) {
                if ($prior->expires_at === null || $prior->expires_at->gt(now())) {
                    abort(409, 'An effective assignment for this role already exists in the tenant.');
                }
                $prior->forceFill(['status' => 'expired', 'expired_at' => now()])->save();
            }

            $scopeType = match ($role->slug) {
                'manager', 'department_head' => 'department',
                'finance_manager', 'cashier', 'cfo' => 'financial_entity',
                'hr_manager' => 'hr_unit',
                'committee', 'committee_chair' => 'committee',
                default => $role->scope,
            };
            $scopeFields = [
                'application_id' => $role->application_id,
                'department_id' => $scope['department_id'] ?? null,
                'financial_entity_id' => $scope['financial_entity_id'] ?? null,
                'hr_unit_id' => $scope['hr_unit_id'] ?? null,
                'committee_id' => $scope['committee_id'] ?? null,
                'mandate' => $scope['mandate'] ?? null,
            ];
            $requiredField = match ($scopeType) {
                'department' => 'department_id',
                'financial_entity' => 'financial_entity_id',
                'hr_unit' => 'hr_unit_id',
                'committee' => 'committee_id',
                default => null,
            };
            if ($requiredField !== null && empty($scopeFields[$requiredField])) {
                throw ValidationException::withMessages([$requiredField => 'This scope is required for the selected role.']);
            }
            if ($scopeType === 'committee') {
                $mandate = $scopeFields['mandate'];
                if (!is_array($mandate) || empty($mandate['authority']) || empty($mandate['starts_at']) || empty($mandate['ends_at'])
                    || now()->parse($mandate['starts_at'])->gte(now()->parse($mandate['ends_at']))) {
                    throw ValidationException::withMessages(['mandate' => 'A valid committee mandate is required.']);
                }
            }

            $scopeTargetExists = match ($scopeType) {
                'financial_entity' => DB::table('legal_entities')->where('id', $scopeFields['financial_entity_id'])
                    ->where('tenant_id', $tenant->id)->where('status', 'active')->exists(),
                'committee' => DB::table('governance_bodies')->where('id', $scopeFields['committee_id'])
                    ->where('tenant_id', $tenant->id)->where('body_type', 'committee')->where('is_active', true)
                    ->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', now()->toDateString()))
                    ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>', now()->toDateString()))->exists(),
                'department' => Schema::hasTable('departments') && DB::table('departments')
                    ->where('id', $scopeFields['department_id'])->where('tenant_id', $tenant->id)
                    ->where('is_active', true)->exists(),
                'hr_unit' => Schema::hasTable('hr_units') && DB::table('hr_units')
                    ->where('id', $scopeFields['hr_unit_id'])->where('tenant_id', $tenant->id)
                    ->where('is_active', true)->exists(),
                'application' => $role->application_id !== null && DB::table('platform_applications')
                    ->where('id', $role->application_id)->where('is_active', true)->exists(),
                default => true,
            };
            if (!$scopeTargetExists) {
                throw ValidationException::withMessages(['scope' => 'The requested scope target is missing, inactive, or not owned by this tenant.']);
            }

            return UserRoleAssignment::query()->create([
                'user_id' => $userId, 'role_id' => $role->id,
                'tenant_id' => $tenant->id, 'scope_type' => $scopeType,
                'scope_id' => match ($scopeType) {
                    'department' => $scopeFields['department_id'],
                    'financial_entity' => $scopeFields['financial_entity_id'],
                    'hr_unit' => $scopeFields['hr_unit_id'],
                    'committee' => $scopeFields['committee_id'],
                    'application' => $role->application_id,
                    default => $tenant->id,
                },
                ...$scopeFields,
                'status' => 'active',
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
            abort_if(TenantGroupMembership::query()->effective()->where('tenant_id', $tenant->id)
                ->where('group_id', $group->id)->where('user_id', $actor->id)->exists(), 403,
                'A group member cannot grant roles to a group they belong to.');
            $role = $this->eligibleRole($tenant, $roleId);
            if ($role->scope !== 'tenant' || in_array($role->slug, ['manager', 'department_head', 'finance_manager', 'cashier', 'cfo', 'hr_manager', 'committee', 'committee_chair'], true)) {
                throw ValidationException::withMessages(['role_id' => 'Department, financial, HR and committee leadership roles require an individually scoped assignment.']);
            }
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
                if ($subjectId === (int) $actor->id) {
                    throw ValidationException::withMessages(['subject_id' => 'Direct self-permission grants are not permitted.']);
                }
                $this->assertTenantMember($tenant, $subjectId, true, true);
                $userIds = [$subjectId];
            } else {
                $group = TenantGroup::query()->where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($subjectId);
                abort_unless($group->is_active && $group->deleted_at === null, 404);
                abort_if(TenantGroupMembership::query()->effective()->where('tenant_id', $tenant->id)
                    ->where('group_id', $group->id)->where('user_id', $actor->id)->exists(), 403,
                    'A group member cannot grant permissions to a group they belong to.');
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
        if ($assignmentType !== TenantPolicyAssignment::TYPE_PERMISSION) {
            throw ValidationException::withMessages(['assignment_type' => 'Tenant-wide role grants are disabled; assign roles directly or through an approved group scope.']);
        }

        [$record, $userIds] = DB::transaction(function () use ($tenant, $actor, $assignmentType, $targetId, $reason, $validFrom, $validUntil) {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedTenant->is_active && $lockedTenant->deleted_at === null, 403);
            $target = $this->eligiblePermission($tenant, $targetId);
            if (!preg_match('/(?:^|\\.)(?:view|read|list|access|overview|dashboard)$/', $target->slug)) {
                throw ValidationException::withMessages(['permission_id' => 'Tenant policies may grant read-only permissions only.']);
            }

            $query = TenantPolicyAssignment::query()->where('tenant_id', $tenant->id)->where('assignment_type', $assignmentType)
                ->where('permission_id', $target->id);
            $this->expirePrior($query);

            $record = TenantPolicyAssignment::query()->create([
                'tenant_id' => $tenant->id, 'assignment_type' => $assignmentType,
                'role_id' => null,
                'permission_id' => $target->id,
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
            $revocation['revocation_reason'] = trim($reason);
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
            ->whereIn('scope', ['tenant', 'application'])->where('is_active', true)->whereNull('deleted_at')->first();
        abort_if($role === null, 404, 'An active tenant-scoped role owned by this tenant is required.');

        $invalidPermission = DB::table('role_has_permissions as rp')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role_id', $role->id)
            ->where(function ($query) use ($tenant, $role): void {
                $query->where('p.is_active', false)->orWhereNotNull('p.deleted_at')
                    ->orWhere(function ($scope) use ($role): void {
                        if ($role->scope === 'application') {
                            $scope->where('p.scope', '<>', 'tenant')
                                ->where(function ($wrongApplication) use ($role): void {
                                    $wrongApplication->where('p.scope', '<>', 'application')
                                        ->orWhere('p.application_id', '<>', $role->application_id);
                                });
                        } else {
                            $scope->where('p.scope', '<>', 'tenant');
                        }
                    })
                    ->orWhere(fn ($permission) => $permission->where('p.scope', 'tenant')
                        ->whereNotNull('p.tenant_id')->where('p.tenant_id', '<>', $tenant->id));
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
