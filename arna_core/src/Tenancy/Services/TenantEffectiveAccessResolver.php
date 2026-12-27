<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Services;

use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;

final class TenantEffectiveAccessResolver
{
    public function __construct(private readonly TenantContextService $tenantContext)
    {
    }

    /**
     * Resolve current tenant roles and permissions with source attribution.
     * Tenant identity is always read from the trusted context service.
     *
     * @return array{tenant_id:int,user_id:int,roles:array<int,array<string,mixed>>,permissions:array<int,array<string,mixed>>}
     */
    public function resolveForCurrentTenant(User $user): array
    {
        return $this->resolveForTenant($user, $this->tenantContext->requireTenant());
    }

    private function resolveForTenant(User $user, Tenant $tenant): array
    {
        abort_unless($tenant->is_active && $tenant->deleted_at === null, 403);
        abort_unless($user->is_active && $user->deleted_at === null, 403);

        $member = DB::table('tenant_memberships')->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)->where('status', 'active')->exists();
        abort_unless($member, 403, 'An active membership in the resolved tenant is required.');

        $now = now();
        $roles = [];

        $directRoles = DB::table('user_has_roles as membership')
            ->join('user_role_assignments as a', function ($join): void {
                $join->on('a.user_id', '=', 'membership.user_id')->on('a.role_id', '=', 'membership.role_id');
            })
            ->join('roles as r', 'r.id', '=', 'membership.role_id')
            ->where('membership.user_id', $user->id)->where('a.tenant_id', $tenant->id)
            ->where('a.status', 'active')->whereNull('a.revoked_at')
            ->where(fn ($q) => $q->whereNull('a.starts_at')->orWhere('a.starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('a.expires_at')->orWhere('a.expires_at', '>', $now))
            ->where('r.scope', 'tenant')->where('r.tenant_id', $tenant->id)
            ->where(function ($scope): void {
                $scope->where(fn ($q) => $q->whereIn('r.slug', ['manager', 'department_head'])->where('a.scope_type', 'department')->whereNotNull('a.department_id'))
                    ->orWhere(fn ($q) => $q->whereIn('r.slug', ['finance_manager', 'cashier', 'cfo'])->where('a.scope_type', 'financial_entity')->whereNotNull('a.financial_entity_id'))
                    ->orWhere(fn ($q) => $q->where('r.slug', 'hr_manager')->where('a.scope_type', 'hr_unit')->whereNotNull('a.hr_unit_id'))
                    ->orWhere(fn ($q) => $q->whereIn('r.slug', ['committee', 'committee_chair'])
                        ->where('a.scope_type', 'committee')->whereNotNull('a.committee_id')->whereNotNull('a.mandate')
                        ->whereNotNull('a.mandate->authority')->where('a.mandate->authority', '!=', '')
                        ->whereNotNull('a.mandate->starts_at')->where('a.mandate->starts_at', '<=', $now->toIso8601String())
                        ->whereNotNull('a.mandate->ends_at')->where('a.mandate->ends_at', '>', $now->toIso8601String()))
                    ->orWhere(fn ($q) => $q->whereNotIn('r.slug', ['manager', 'department_head', 'finance_manager', 'cashier', 'cfo', 'hr_manager', 'committee', 'committee_chair'])->where('a.scope_type', 'tenant'));
            })
            ->where('r.is_active', true)->whereNull('r.deleted_at')
            ->select('r.id', 'r.slug', 'r.name_am', 'r.name_en', 'a.id as assignment_id')->get();
        foreach ($directRoles as $role) {
            $roles[] = ['id' => (int) $role->id, 'slug' => $role->slug, 'name_am' => $role->name_am,
                'name_en' => $role->name_en, 'source_type' => 'user', 'source_id' => (int) $role->assignment_id];
        }

        $groupRoles = DB::table('tenant_group_memberships as gm')
            ->join('tenant_groups as g', 'g.id', '=', 'gm.group_id')
            ->join('tenant_group_role_assignments as ga', function ($join): void {
                $join->on('ga.tenant_id', '=', 'gm.tenant_id')->on('ga.group_id', '=', 'gm.group_id');
            })
            ->join('roles as r', 'r.id', '=', 'ga.role_id')
            ->where('gm.tenant_id', $tenant->id)->where('gm.user_id', $user->id)
            ->where('gm.status', 'active')->where('ga.status', 'active')
            ->where('gm.valid_from', '<=', $now)->where(fn ($q) => $q->whereNull('gm.valid_until')->orWhere('gm.valid_until', '>', $now))
            ->where('ga.valid_from', '<=', $now)->where(fn ($q) => $q->whereNull('ga.valid_until')->orWhere('ga.valid_until', '>', $now))
            ->where('g.is_active', true)->whereNull('g.deleted_at')
            ->where('r.scope', 'tenant')->where('r.tenant_id', $tenant->id)->where('r.is_active', true)->whereNull('r.deleted_at')
            ->select('r.id', 'r.slug', 'r.name_am', 'r.name_en', 'ga.id as assignment_id', 'g.id as group_id')->get();
        foreach ($groupRoles as $role) {
            $roles[] = ['id' => (int) $role->id, 'slug' => $role->slug, 'name_am' => $role->name_am,
                'name_en' => $role->name_en, 'source_type' => 'group', 'source_id' => (int) $role->assignment_id,
                'group_id' => (int) $role->group_id];
        }

        $permissionGrants = [];
        foreach ($roles as $role) {
            $rolePermissions = DB::table('role_has_permissions as rp')
                ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('rp.role_id', $role['id'])->where('p.scope', 'tenant')
                ->where(fn ($q) => $q->where('p.tenant_id', $tenant->id)->orWhereNull('p.tenant_id'))
                ->where('p.is_active', true)->whereNull('p.deleted_at')
                ->select('p.id', 'p.slug', 'p.name_am', 'p.name_en')->get();
            foreach ($rolePermissions as $permission) {
                $permissionGrants[] = $this->grant($permission, 'role', $role['source_id'], $role['id']);
            }
        }

        $direct = DB::table('scoped_permission_assignments as a')
            ->join('permissions as p', 'p.id', '=', 'a.permission_id')
            ->where('a.tenant_id', $tenant->id)->where('a.subject_type', 'user')->where('a.subject_id', $user->id)
            ->where('a.scope_type', 'tenant')->where('a.status', 'active')->where('a.valid_from', '<=', $now)
            ->where(fn ($q) => $q->whereNull('a.valid_until')->orWhere('a.valid_until', '>', $now))
            ->where('p.scope', 'tenant')->where(fn ($q) => $q->where('p.tenant_id', $tenant->id)->orWhereNull('p.tenant_id'))
            ->where('p.is_active', true)->whereNull('p.deleted_at')
            ->select('p.id', 'p.slug', 'p.name_am', 'p.name_en', 'a.id as assignment_id')->get();
        foreach ($direct as $permission) {
            $permissionGrants[] = $this->grant($permission, 'user', (int) $permission->assignment_id);
        }

        $groupDirect = DB::table('scoped_permission_assignments as a')
            ->join('tenant_group_memberships as gm', function ($join): void {
                $join->on('gm.tenant_id', '=', 'a.tenant_id')->on('gm.group_id', '=', 'a.subject_id');
            })
            ->join('tenant_groups as g', 'g.id', '=', 'gm.group_id')
            ->join('permissions as p', 'p.id', '=', 'a.permission_id')
            ->where('a.tenant_id', $tenant->id)->where('a.subject_type', 'group')->where('gm.user_id', $user->id)
            ->where('gm.status', 'active')->where('a.scope_type', 'tenant')->where('a.status', 'active')
            ->where('gm.valid_from', '<=', $now)->where(fn ($q) => $q->whereNull('gm.valid_until')->orWhere('gm.valid_until', '>', $now))
            ->where('a.valid_from', '<=', $now)->where(fn ($q) => $q->whereNull('a.valid_until')->orWhere('a.valid_until', '>', $now))
            ->where('g.is_active', true)->whereNull('g.deleted_at')
            ->where('p.scope', 'tenant')->where(fn ($q) => $q->where('p.tenant_id', $tenant->id)->orWhereNull('p.tenant_id'))
            ->where('p.is_active', true)->whereNull('p.deleted_at')
            ->select('p.id', 'p.slug', 'p.name_am', 'p.name_en', 'a.id as assignment_id')->get();
        foreach ($groupDirect as $permission) {
            $permissionGrants[] = $this->grant($permission, 'group', (int) $permission->assignment_id);
        }

        $policyPermissions = DB::table('tenant_policy_assignments as a')
            ->join('permissions as p', 'p.id', '=', 'a.permission_id')
            ->where('a.tenant_id', $tenant->id)->where('a.assignment_type', 'permission')->where('a.status', 'active')
            ->where('a.valid_from', '<=', $now)->where(fn ($q) => $q->whereNull('a.valid_until')->orWhere('a.valid_until', '>', $now))
            ->where('p.scope', 'tenant')->where('p.tenant_id', $tenant->id)->where('p.is_active', true)->whereNull('p.deleted_at')
            ->select('p.id', 'p.slug', 'p.name_am', 'p.name_en', 'a.id as assignment_id')->get();
        foreach ($policyPermissions as $permission) {
            if (preg_match('/(?:^|\\.)(?:view|read|list|access|overview|dashboard)$/', $permission->slug)) {
                $permissionGrants[] = $this->grant($permission, 'tenant_policy', (int) $permission->assignment_id);
            }
        }

        $effective = [];
        foreach ($permissionGrants as $grant) {
            $id = $grant['id'];
            $effective[$id] ??= ['id' => $id, 'slug' => $grant['slug'], 'name_am' => $grant['name_am'],
                'name_en' => $grant['name_en'], 'sources' => []];
            $effective[$id]['sources'][] = $grant['source'];
        }

        return ['tenant_id' => (int) $tenant->id, 'user_id' => (int) $user->id,
            'roles' => $roles, 'permissions' => array_values($effective)];
    }

    private function grant(object $permission, string $type, int $sourceId, ?int $roleId = null): array
    {
        return ['id' => (int) $permission->id, 'slug' => $permission->slug,
            'name_am' => $permission->name_am, 'name_en' => $permission->name_en,
            'source' => ['type' => $type, 'id' => $sourceId, 'role_id' => $roleId]];
    }
}
