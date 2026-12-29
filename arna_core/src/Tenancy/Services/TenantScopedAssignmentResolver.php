<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Services;

use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;

/** Resolves tenant-scoped assignment records after the caller validates trusted tenant context. */
final class TenantScopedAssignmentResolver
{
    public function hasPermission(User $user, string $slug, int|string|null $tenantId, ?int $applicationId = null): bool
    {
        if ($tenantId === null || ! $user->is_active || $user->deleted_at !== null) {
            return false;
        }

        $tenantId = (int) $tenantId;
        if (! DB::table('tenants')->where('id', $tenantId)->where('is_active', true)->whereNull('deleted_at')->exists()
            || ! DB::table('tenant_memberships')->where('tenant_id', $tenantId)->where('user_id', $user->id)->where('status', 'active')->exists()) {
            return false;
        }

        $now = now()->toDateTimeString();

        if ($this->permissionAssignments('user', (int) $user->id, $slug, $tenantId, $applicationId, $now)->exists()) {
            return true;
        }

        $activeGroups = DB::table('tenant_group_memberships as gm')
            ->join('tenant_memberships as tm', function ($join): void {
                $join->on('tm.tenant_id', '=', 'gm.tenant_id')->on('tm.user_id', '=', 'gm.user_id');
            })
            ->join('tenant_groups as g', function ($join): void {
                $join->on('g.tenant_id', '=', 'gm.tenant_id')->on('g.id', '=', 'gm.group_id');
            })
            ->where('gm.tenant_id', $tenantId)->where('gm.user_id', $user->id)
            ->where('gm.status', 'active')->where('tm.status', 'active')
            ->where('g.is_active', true)->whereNull('g.deleted_at');

        if ($this->permissionAssignments('group', null, $slug, $tenantId, $applicationId, $now, $activeGroups)->exists()) {
            return true;
        }

        $policyPermission = DB::table('tenant_policy_assignments as a')
            ->join('permissions as p', 'p.id', '=', 'a.permission_id')
            ->where('a.tenant_id', $tenantId)->where('a.assignment_type', 'permission');
        $this->applyWindow($policyPermission, 'a', $now);
        $this->applyPermission($policyPermission, $slug, $tenantId, $applicationId);
        if ($policyPermission->exists()) {
            return true;
        }

        $directRole = DB::table('tenant_user_role_assignments as a')
            ->join('roles as r', 'r.id', '=', 'a.role_id')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'r.id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('a.tenant_id', $tenantId)->where('a.user_id', $user->id);
        $this->applyWindow($directRole, 'a', $now);
        $this->applyRolePermission($directRole, $slug, $tenantId, $applicationId);
        if ($directRole->exists()) {
            return true;
        }

        $groupRole = DB::table('tenant_group_role_assignments as a')
            ->join('tenant_group_memberships as gm', function ($join): void {
                $join->on('gm.tenant_id', '=', 'a.tenant_id')->on('gm.group_id', '=', 'a.group_id');
            })
            ->join('tenant_memberships as tm', function ($join): void {
                $join->on('tm.tenant_id', '=', 'gm.tenant_id')->on('tm.user_id', '=', 'gm.user_id');
            })
            ->join('tenant_groups as g', function ($join): void {
                $join->on('g.tenant_id', '=', 'a.tenant_id')->on('g.id', '=', 'a.group_id');
            })
            ->join('roles as r', 'r.id', '=', 'a.role_id')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'r.id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('a.tenant_id', $tenantId)->where('gm.user_id', $user->id)
            ->where('gm.status', 'active')->where('tm.status', 'active')
            ->where('g.is_active', true)->whereNull('g.deleted_at');
        $this->applyWindow($groupRole, 'a', $now);
        $this->applyRolePermission($groupRole, $slug, $tenantId, $applicationId);
        if ($groupRole->exists()) {
            return true;
        }

        $policyRole = DB::table('tenant_policy_assignments as a')
            ->join('roles as r', 'r.id', '=', 'a.role_id')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'r.id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('a.tenant_id', $tenantId)->where('a.assignment_type', 'role');
        $this->applyWindow($policyRole, 'a', $now);
        $this->applyRolePermission($policyRole, $slug, $tenantId, $applicationId);

        return $policyRole->exists();
    }

    private function permissionAssignments(string $subjectType, ?int $subjectId, string $slug, int $tenantId, ?int $applicationId, string $now, mixed $activeGroups = null): mixed
    {
        $query = DB::table('scoped_permission_assignments as a')
            ->join('permissions as p', 'p.id', '=', 'a.permission_id')
            ->where('a.tenant_id', $tenantId)->where('a.subject_type', $subjectType)
            ->where('a.scope_type', 'tenant');
        if ($subjectId !== null) {
            $query->where('a.subject_id', $subjectId);
        } elseif ($activeGroups !== null) {
            $query->joinSub($activeGroups->select('gm.group_id')->distinct(), 'active_group_membership', function ($join): void {
                $join->on('active_group_membership.group_id', '=', 'a.subject_id');
            });
        }
        $this->applyWindow($query, 'a', $now);
        $this->applyPermission($query, $slug, $tenantId, $applicationId);

        return $query;
    }

    private function applyWindow(mixed $query, string $alias, string $now): void
    {
        $query->where($alias.'.status', 'active')->whereNull($alias.'.revoked_at')
            ->where(fn ($q) => $q->whereNull($alias.'.starts_at')->orWhere($alias.'.starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull($alias.'.ends_at')->orWhere($alias.'.ends_at', '>', $now));
    }

    private function applyPermission(mixed $query, string $slug, int $tenantId, ?int $applicationId): void
    {
        $query->where('p.slug', $slug)->where('p.is_active', true)->whereNull('p.deleted_at')
            ->where(function ($scope) use ($tenantId, $applicationId): void {
                $scope->where(fn ($tenant) => $tenant->where('p.scope', 'tenant')
                    ->where(fn ($q) => $q->whereNull('p.tenant_id')->orWhere('p.tenant_id', $tenantId)));

                if ($applicationId !== null) {
                    $scope->orWhere(fn ($application) => $application->where('p.scope', 'application')
                        ->where(fn ($q) => $q->whereNull('p.tenant_id')->orWhere('p.tenant_id', $tenantId))
                        ->where('p.application_id', $applicationId));
                }
            });
    }

    private function applyRolePermission(mixed $query, string $slug, int $tenantId, ?int $applicationId): void
    {
        $query->where('r.scope', 'tenant')->where('r.tenant_id', $tenantId)
            ->where('r.is_active', true)->whereNull('r.deleted_at');
        $this->applyPermission($query, $slug, $tenantId, $applicationId);
    }
}
