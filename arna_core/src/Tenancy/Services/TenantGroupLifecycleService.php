<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Services;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Authorization\Models\ScopedPermissionAssignment;
use MaaleArna\Arna\Core\Tenancy\Events\TenantAccessAssignmentChanged;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroup;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroupMembership;
use MaaleArna\Arna\Core\Tenancy\Models\TenantGroupRoleAssignment;
use MaaleArna\Arna\Core\Tenancy\Models\TenantPolicyAssignment;
use MaaleArna\Arna\Core\Tenancy\Models\TenantUserRoleAssignment;

final class TenantGroupLifecycleService
{
    private const MANAGE_ASSIGNMENTS = 'platform.access.assignments.manage';
    private const MANAGE_OVERRIDES = 'platform.access.overrides.manage';

    public function createGroup(Tenant $tenant, User $actor, array $attributes): TenantGroup
    {
        $this->authorizeTenantMutation($tenant, $actor);
        return DB::transaction(function () use ($tenant, $actor, $attributes): TenantGroup {
            $group = TenantGroup::query()->create([
                'tenant_id' => $tenant->id, 'name' => trim((string) $attributes['name']),
                'slug' => trim((string) $attributes['slug']), 'description' => $attributes['description'] ?? null,
                'is_active' => true, 'created_by' => $actor->id, 'updated_by' => $actor->id,
            ]);
            $this->recordAudit((int) $tenant->id, (int) $actor->id, 'group.created', 'group', (int) $group->id,
                'tenant', (int) $tenant->id, 'Created tenant group', $group->only(['name', 'slug', 'is_active']));
            TenantAccessAssignmentChanged::dispatch((int) $tenant->id, 'group', (int) $group->id);
            return $group;
        });
    }

    public function addMember(TenantGroup $group, User $user, User $actor): TenantGroupMembership
    {
        $tenant = $this->tenantForGroup($group);
        $this->authorizeTenantMutation($tenant, $actor);
        if (!$group->is_active || !$user->is_active || !$user->memberships()
            ->where('tenant_id', $tenant->id)->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['user_id' => 'The user must be active and an active member of this tenant.']);
        }

        return DB::transaction(function () use ($group, $user, $actor, $tenant): TenantGroupMembership {
            $membership = TenantGroupMembership::query()->lockForUpdate()->firstOrNew([
                'tenant_id' => $tenant->id, 'group_id' => $group->id, 'user_id' => $user->id,
            ]);
            $membership->fill([
                'added_by' => $actor->id, 'revoked_by' => null,
                'status' => TenantGroupMembership::STATUS_ACTIVE, 'joined_at' => now(),
                'revoked_at' => null, 'revocation_reason' => null,
            ])->save();
            $this->recordAudit((int) $tenant->id, (int) $actor->id, 'group.member.added', 'user', (int) $user->id,
                'group', (int) $group->id, 'Added tenant group member', $membership->only(['status', 'joined_at']));
            TenantAccessAssignmentChanged::dispatch((int) $tenant->id, 'user', (int) $user->id);
            return $membership;
        });
    }

    public function revokeMember(TenantGroup $group, User $user, User $actor, string $reason): void
    {
        $tenant = $this->tenantForGroup($group);
        $this->authorizeTenantMutation($tenant, $actor);
        DB::transaction(function () use ($group, $user, $actor, $tenant, $reason): void {
            $membership = TenantGroupMembership::query()->where('tenant_id', $tenant->id)
                ->where('group_id', $group->id)->where('user_id', $user->id)->lockForUpdate()->first();
            if ($membership === null || $membership->status !== TenantGroupMembership::STATUS_ACTIVE) {
                throw (new ModelNotFoundException())->setModel(TenantGroupMembership::class);
            }
            $membership->forceFill([
                'status' => TenantGroupMembership::STATUS_REVOKED, 'revoked_by' => $actor->id,
                'revoked_at' => now(), 'revocation_reason' => trim($reason),
            ])->save();
            $this->recordAudit((int) $tenant->id, (int) $actor->id, 'group.member.revoked', 'user', (int) $user->id,
                'group', (int) $group->id, trim($reason), ['status' => 'revoked']);
            TenantAccessAssignmentChanged::dispatch((int) $tenant->id, 'user', (int) $user->id);
        });
    }

    public function assignRoleToGroup(TenantGroup $group, Role $role, User $actor, string $reason,
        ?\DateTimeInterface $startsAt = null, ?\DateTimeInterface $endsAt = null): TenantGroupRoleAssignment
    {
        $tenant = $this->tenantForGroup($group);
        $this->authorizeTenantMutation($tenant, $actor);
        $this->assertTenantRole($tenant, $role);
        if (!$group->is_active || ($endsAt !== null && $startsAt !== null && $endsAt <= $startsAt)) {
            throw ValidationException::withMessages(['role_id' => 'The group must be active and the assignment window valid.']);
        }
        return DB::transaction(function () use ($tenant, $group, $role, $actor, $reason, $startsAt, $endsAt): TenantGroupRoleAssignment {
            $assignment = TenantGroupRoleAssignment::query()->create([
                'tenant_id' => $tenant->id, 'group_id' => $group->id, 'role_id' => $role->id,
                'assigned_by' => $actor->id, 'status' => 'active', 'reason' => trim($reason),
                'starts_at' => $startsAt, 'ends_at' => $endsAt,
            ]);
            $this->recordAudit((int) $tenant->id, (int) $actor->id, 'group.role.assigned', 'group', (int) $group->id,
                'role', (int) $role->id, trim($reason), $assignment->only(['status', 'starts_at', 'ends_at']));
            TenantAccessAssignmentChanged::dispatch((int) $tenant->id, 'group', (int) $group->id);
            return $assignment;
        });
    }

    public function grantScopedPermissionToUser(Tenant $tenant, User $subject, Permission $permission, User $actor,
        string $scopeType, ?int $scopeId, string $reason): ScopedPermissionAssignment
    {
        $this->authorizeTenantMutation($tenant, $actor, self::MANAGE_OVERRIDES);
        $this->assertTenantPermission($tenant, $permission, $scopeType, $scopeId);
        if (!$subject->is_active || !$subject->memberships()->where('tenant_id', $tenant->id)->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['user_id' => 'The target user is not an active tenant member.']);
        }
        return DB::transaction(function () use ($tenant, $subject, $permission, $actor, $scopeType, $scopeId, $reason): ScopedPermissionAssignment {
            $assignment = ScopedPermissionAssignment::query()->create([
                'tenant_id' => $tenant->id, 'subject_type' => ScopedPermissionAssignment::SUBJECT_USER,
                'subject_id' => $subject->id, 'permission_id' => $permission->id, 'scope_type' => $scopeType,
                'scope_id' => $scopeId, 'granted_by' => $actor->id, 'reason' => trim($reason),
            ]);
            $this->recordAudit((int) $tenant->id, (int) $actor->id, 'user.permission.granted', 'user', (int) $subject->id,
                'permission', (int) $permission->id, trim($reason), $assignment->only(['scope_type', 'scope_id']));
            TenantAccessAssignmentChanged::dispatch((int) $tenant->id, 'user', (int) $subject->id);
            return $assignment;
        });
    }

    public function assignRoleToUser(Tenant $tenant, User $subject, Role $role, User $actor, string $reason): TenantUserRoleAssignment
    {
        $this->authorizeTenantMutation($tenant, $actor);
        $this->assertTenantRole($tenant, $role);
        if (!$subject->is_active || !$subject->memberships()->where('tenant_id', $tenant->id)->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['user_id' => 'The target user is not an active tenant member.']);
        }
        return DB::transaction(function () use ($tenant, $subject, $role, $actor, $reason): TenantUserRoleAssignment {
            $assignment = TenantUserRoleAssignment::query()->create([
                'tenant_id' => $tenant->id, 'user_id' => $subject->id, 'role_id' => $role->id,
                'assigned_by' => $actor->id, 'status' => 'active', 'reason' => trim($reason),
            ]);
            $this->recordAudit((int) $tenant->id, (int) $actor->id, 'user.role.assigned', 'user', (int) $subject->id,
                'role', (int) $role->id, trim($reason), $assignment->only(['status']));
            TenantAccessAssignmentChanged::dispatch((int) $tenant->id, 'user', (int) $subject->id);
            return $assignment;
        });
    }

    public function assignTenantRolePolicy(Tenant $tenant, Role $role, User $actor, string $reason): TenantPolicyAssignment
    {
        $this->authorizeTenantMutation($tenant, $actor);
        $this->assertTenantRole($tenant, $role);
        return DB::transaction(function () use ($tenant, $role, $actor, $reason): TenantPolicyAssignment {
            $assignment = TenantPolicyAssignment::query()->create([
                'tenant_id' => $tenant->id, 'assignment_type' => 'role', 'role_id' => $role->id,
                'assigned_by' => $actor->id, 'status' => 'active', 'reason' => trim($reason),
            ]);
            $this->recordAudit((int) $tenant->id, (int) $actor->id, 'tenant.role.policy.assigned', 'tenant', (int) $tenant->id,
                'role', (int) $role->id, trim($reason), $assignment->only(['status']));
            TenantAccessAssignmentChanged::dispatch((int) $tenant->id, 'tenant', (int) $tenant->id);
            return $assignment;
        });
    }

    public function grantScopedPermissionToGroup(TenantGroup $group, Permission $permission, User $actor,
        string $scopeType, ?int $scopeId, string $reason): ScopedPermissionAssignment
    {
        $tenant = $this->tenantForGroup($group);
        $this->authorizeTenantMutation($tenant, $actor, self::MANAGE_OVERRIDES);
        $this->assertTenantPermission($tenant, $permission, $scopeType, $scopeId);
        if (!$group->is_active) {
            throw ValidationException::withMessages(['group_id' => 'The target group is inactive.']);
        }
        return DB::transaction(function () use ($tenant, $group, $permission, $actor, $scopeType, $scopeId, $reason): ScopedPermissionAssignment {
            $assignment = ScopedPermissionAssignment::query()->create([
                'tenant_id' => $tenant->id, 'subject_type' => ScopedPermissionAssignment::SUBJECT_GROUP,
                'subject_id' => $group->id, 'permission_id' => $permission->id, 'scope_type' => $scopeType,
                'scope_id' => $scopeId, 'granted_by' => $actor->id, 'reason' => trim($reason),
            ]);
            $this->recordAudit((int) $tenant->id, (int) $actor->id, 'group.permission.granted', 'group', (int) $group->id,
                'permission', (int) $permission->id, trim($reason), $assignment->only(['scope_type', 'scope_id']));
            TenantAccessAssignmentChanged::dispatch((int) $tenant->id, 'group', (int) $group->id);
            return $assignment;
        });
    }

    public function grantTenantPermissionPolicy(Tenant $tenant, Permission $permission, User $actor, string $reason): TenantPolicyAssignment
    {
        $this->authorizeTenantMutation($tenant, $actor, self::MANAGE_OVERRIDES);
        $this->assertTenantPermission($tenant, $permission, 'tenant', (int) $tenant->id);
        return DB::transaction(function () use ($tenant, $permission, $actor, $reason): TenantPolicyAssignment {
            $assignment = TenantPolicyAssignment::query()->create([
                'tenant_id' => $tenant->id, 'assignment_type' => 'permission', 'permission_id' => $permission->id,
                'assigned_by' => $actor->id, 'status' => 'active', 'reason' => trim($reason),
            ]);
            $this->recordAudit((int) $tenant->id, (int) $actor->id, 'tenant.permission.policy.assigned', 'tenant', (int) $tenant->id,
                'permission', (int) $permission->id, trim($reason), $assignment->only(['status']));
            TenantAccessAssignmentChanged::dispatch((int) $tenant->id, 'tenant', (int) $tenant->id);
            return $assignment;
        });
    }

    public function deactivateGroup(TenantGroup $group, User $actor, string $reason): void
    {
        $tenant = $this->tenantForGroup($group);
        $this->authorizeTenantMutation($tenant, $actor);
        DB::transaction(function () use ($group, $actor, $tenant, $reason): void {
            $locked = TenantGroup::query()->whereKey($group->id)->where('tenant_id', $tenant->id)->lockForUpdate()->firstOrFail();
            if (!$locked->is_active) {
                return;
            }
            $locked->forceFill(['is_active' => false, 'updated_by' => $actor->id])->save();
            TenantGroupMembership::query()->where('tenant_id', $tenant->id)->where('group_id', $group->id)
                ->where('status', TenantGroupMembership::STATUS_ACTIVE)->update([
                    'status' => TenantGroupMembership::STATUS_REVOKED, 'revoked_by' => $actor->id,
                    'revoked_at' => now(), 'revocation_reason' => trim($reason), 'updated_at' => now(),
                ]);
            TenantGroupRoleAssignment::query()->where('tenant_id', $tenant->id)->where('group_id', $group->id)
                ->where('status', 'active')->update([
                    'status' => 'revoked', 'revoked_by' => $actor->id, 'revoked_at' => now(), 'updated_at' => now(),
                ]);
            ScopedPermissionAssignment::query()->where('tenant_id', $tenant->id)
                ->where('subject_type', ScopedPermissionAssignment::SUBJECT_GROUP)->where('subject_id', $group->id)
                ->whereNull('revoked_at')->update([
                    'revoked_by' => $actor->id, 'revoked_at' => now(), 'updated_at' => now(),
                ]);
            $this->recordAudit((int) $tenant->id, (int) $actor->id, 'group.deactivated', 'group', (int) $group->id,
                'tenant', (int) $tenant->id, trim($reason), ['is_active' => false]);
            TenantAccessAssignmentChanged::dispatch((int) $tenant->id, 'group', (int) $group->id);
        });
    }

    public function revokeGroupRoleAssignment(TenantGroupRoleAssignment $assignment, User $actor, string $reason): void
    {
        $tenant = Tenant::query()->whereKey($assignment->tenant_id)->where('is_active', true)->firstOrFail();
        $this->authorizeTenantMutation($tenant, $actor);
        DB::transaction(function () use ($assignment, $actor, $reason, $tenant): void {
            $locked = TenantGroupRoleAssignment::query()->whereKey($assignment->id)
                ->where('tenant_id', $tenant->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'active') {
                throw ValidationException::withMessages(['assignment' => 'The role assignment is not active.']);
            }
            $locked->forceFill(['status' => 'revoked', 'revoked_by' => $actor->id, 'revoked_at' => now()])->save();
            $this->recordAudit((int) $tenant->id, (int) $actor->id, 'group.role.revoked', 'group', (int) $locked->group_id,
                'role', (int) $locked->role_id, trim($reason), ['status' => 'revoked']);
            TenantAccessAssignmentChanged::dispatch((int) $tenant->id, 'group', (int) $locked->group_id);
        });
    }

    private function assertTenantRole(Tenant $tenant, Role $role): void
    {
        if (!$role->is_active || $role->scope !== 'tenant' || (int) $role->tenant_id !== (int) $tenant->id
            || $role->permissions()->where(function ($query) use ($tenant): void {
                $query->where('permissions.scope', '!=', 'tenant')
                    ->orWhere('permissions.is_active', false)
                    ->orWhere(function ($tenantScope) use ($tenant): void {
                        $tenantScope->whereNotNull('permissions.tenant_id')
                            ->where('permissions.tenant_id', '!=', $tenant->id);
                    });
            })->exists()) {
            throw ValidationException::withMessages(['role_id' => 'Only active same-tenant roles containing tenant-compatible permissions may be assigned.']);
        }
    }

    private function assertTenantPermission(Tenant $tenant, Permission $permission, string $scopeType, ?int $scopeId): void
    {
        if (!$permission->is_active || $permission->scope !== 'tenant'
            || ($permission->tenant_id !== null && (int) $permission->tenant_id !== (int) $tenant->id)
            || !in_array($scopeType, ['tenant', 'resource'], true)
            || ($scopeType === 'tenant' && $scopeId !== (int) $tenant->id)
            || ($scopeType === 'resource' && $scopeId === null)) {
            throw ValidationException::withMessages(['permission_id' => 'Only active tenant-scoped permissions and valid scopes may be assigned.']);
        }
    }

    private function recordAudit(int $tenantId, int $actorId, string $action, string $subjectType, int $subjectId,
        string $targetType, int $targetId, string $reason, array $afterState): void
    {
        DB::table('access_assignment_events')->insert([
            'tenant_id' => $tenantId, 'actor_id' => $actorId, 'action' => $action,
            'subject_type' => $subjectType, 'subject_id' => $subjectId,
            'target_type' => $targetType, 'target_id' => $targetId,
            'request_id' => request()->headers->get('X-Request-ID'), 'reason' => $reason,
            'after_state' => json_encode($afterState, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    private function tenantForGroup(TenantGroup $group): Tenant
    {
        $tenant = Tenant::query()->whereKey($group->tenant_id)->where('is_active', true)->first();
        if ($tenant === null || $group->trashed()) {
            throw (new ModelNotFoundException())->setModel(Tenant::class);
        }
        return $tenant;
    }

    private function authorizeTenantMutation(Tenant $tenant, User $actor, string $permission = self::MANAGE_ASSIGNMENTS): void
    {
        $isMember = $actor->is_active && $tenant->is_active
            && $actor->memberships()->where('tenant_id', $tenant->id)->where('status', 'active')->exists();
        $hasTenantGrant = app(AuthorizationService::class)
            ->hasPermission($permission, $actor, (int) $tenant->id);
        if (!$isMember || !$hasTenantGrant) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Tenant-scoped assignment authority is required.');
        }
    }
}
