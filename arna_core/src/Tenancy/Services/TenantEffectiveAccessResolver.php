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
            ->where('a.status', 'active')->whereNull('a.revoked_at')->whereNull('a.expired_at')
            ->where(fn ($q) => $q->whereNull('a.starts_at')->orWhere('a.starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('a.expires_at')->orWhere('a.expires_at', '>', $now))
            ->whereIn('r.scope', ['tenant', 'application'])->where('r.tenant_id', $tenant->id)
            ->where(function ($scope) use ($now, $tenant): void {
                // CFO grants require an active legal entity in this tenant.
                $scope->where(fn ($q) => $q->where('r.slug', 'cfo')
                    ->where('r.scope', 'tenant')->where('a.scope_type', 'financial_entity')->whereColumn('a.scope_id', 'a.financial_entity_id')
                    ->whereNotNull('a.financial_entity_id')
                    ->whereExists(fn ($entity) => $entity->selectRaw('1')->from('legal_entities as le')
                        ->whereColumn('le.id', 'a.financial_entity_id')->whereColumn('le.tenant_id', 'a.tenant_id')->where('le.status', 'active')))
                    ->orWhere(fn ($q) => $q->where('r.slug', 'finance_manager')->where('r.scope', 'application')
                        ->where('a.scope_type', 'application')->whereColumn('a.application_id', 'r.application_id')->whereColumn('a.scope_id', 'r.application_id')
                        ->whereExists(fn ($app) => $app->selectRaw('1')->from('platform_applications as pa')
                            ->whereColumn('pa.id', 'r.application_id')->where('pa.slug', 'finance')->where('pa.is_active', true)))
                    ->orWhere(fn ($q) => $q->where('r.slug', 'hr_manager')->where('r.scope', 'application')
                        ->where('a.scope_type', 'application')->whereColumn('a.application_id', 'r.application_id')->whereColumn('a.scope_id', 'r.application_id')
                        ->whereExists(fn ($app) => $app->selectRaw('1')->from('platform_applications as pa')
                            ->whereColumn('pa.id', 'r.application_id')->where('pa.slug', 'hr')->where('pa.is_active', true)))
                    ->orWhere(fn ($q) => $q->where('r.slug', 'department_head')
                        ->where('r.scope', 'tenant')->where('a.scope_type', 'department')
                        ->whereColumn('a.scope_id', 'a.department_id')->whereNotNull('a.department_id')
                        ->whereExists(fn ($department) => $department->selectRaw('1')->from('organization_units as ou')
                            ->whereColumn('ou.id', 'a.department_id')->whereColumn('ou.tenant_id', 'a.tenant_id')
                            ->where('ou.unit_type', 'department')->where('ou.status', 'active')->whereNull('ou.deleted_at')))
                    ->orWhere(fn ($q) => $q->where('r.slug', 'committee_chair')
                        ->where('r.scope', 'tenant')->where('a.scope_type', 'committee')->whereColumn('a.scope_id', 'a.committee_id')->whereNotNull('a.committee_id')->whereNotNull('a.mandate')
                        ->whereNotNull('a.mandate->authority')->where('a.mandate->authority', '!=', '')
                        ->whereNotNull('a.mandate->starts_at')->where('a.mandate->starts_at', '<=', $now->toIso8601String())
                        ->whereNotNull('a.mandate->ends_at')->where('a.mandate->ends_at', '>', $now->toIso8601String())
                        ->whereExists(fn ($body) => $body->selectRaw('1')->from('governance_bodies as gb')
                            ->whereColumn('gb.id', 'a.committee_id')->whereColumn('gb.tenant_id', 'a.tenant_id')
                            ->where('gb.body_type', 'committee')->where('gb.is_active', true)->whereNull('gb.deleted_at')
                            ->where(fn ($dates) => $dates->whereNull('gb.effective_from')->orWhere('gb.effective_from', '<=', now()->toDateString()))
                            ->where(fn ($dates) => $dates->whereNull('gb.effective_until')->orWhere('gb.effective_until', '>', now()->toDateString()))))
                    ->orWhere(fn ($q) => $q->whereNotIn('r.slug', ['department_head', 'finance_manager', 'cfo', 'hr_manager', 'committee_chair'])
                        ->where('r.scope', 'tenant')->where('a.scope_type', 'tenant')->whereColumn('a.scope_id', 'a.tenant_id'))
                    ->orWhere(fn ($q) => $q->whereNotIn('r.slug', ['finance_manager', 'hr_manager'])
                        ->where('r.scope', 'application')->where('a.scope_type', 'application')->whereColumn('a.application_id', 'r.application_id')->whereColumn('a.scope_id', 'r.application_id'));
            })
            ->where('r.is_active', true)->whereNull('r.deleted_at')
            ->select('r.id', 'r.slug', 'r.name_am', 'r.name_en', 'r.application_id', 'a.id as assignment_id', 'a.scope_type', 'a.scope_id', 'a.financial_entity_id', 'a.department_id', 'a.committee_id', 'a.hr_unit_id')->get();
        foreach ($directRoles as $role) {
            $roles[] = ['id' => (int) $role->id, 'slug' => $role->slug, 'name_am' => $role->name_am,
                'name_en' => $role->name_en, 'application_id' => $role->application_id, 'scope_type' => $role->scope_type,
                'scope_id' => $role->scope_id, 'financial_entity_id' => $role->financial_entity_id,
                'department_id' => $role->department_id, 'committee_id' => $role->committee_id,
                'hr_unit_id' => $role->hr_unit_id, 'source_type' => 'user', 'source_id' => (int) $role->assignment_id];
        }

        $groupRoles = DB::table('tenant_group_memberships as gm')
            ->join('tenant_groups as g', 'g.id', '=', 'gm.group_id')
            ->join('tenant_group_role_assignments as ga', function ($join): void {
                $join->on('ga.tenant_id', '=', 'gm.tenant_id')->on('ga.group_id', '=', 'gm.group_id');
            })
            ->join('roles as r', 'r.id', '=', 'ga.role_id')
            ->where('gm.tenant_id', $tenant->id)->where('gm.user_id', $user->id)
            ->where('gm.status', 'active')->whereNull('gm.revoked_at')->where('ga.status', 'active')->whereNull('ga.revoked_at')
            ->where('gm.valid_from', '<=', $now)->where(fn ($q) => $q->whereNull('gm.valid_until')->orWhere('gm.valid_until', '>', $now))
            ->where('ga.valid_from', '<=', $now)->where(fn ($q) => $q->whereNull('ga.valid_until')->orWhere('ga.valid_until', '>', $now))
            ->where('g.is_active', true)->whereNull('g.deleted_at')
            ->where('r.scope', 'tenant')->where('r.slug', 'employee')->where('r.tenant_id', $tenant->id)->where('r.is_active', true)->whereNull('r.deleted_at')
            ->select('r.id', 'r.slug', 'r.name_am', 'r.name_en', 'r.application_id', 'ga.id as assignment_id', 'g.id as group_id')->get();
        foreach ($groupRoles as $role) {
            $roles[] = ['id' => (int) $role->id, 'slug' => $role->slug, 'name_am' => $role->name_am,
                'name_en' => $role->name_en, 'application_id' => $role->application_id, 'scope_type' => 'tenant',
                'scope_id' => (int) $tenant->id, 'source_type' => 'group', 'source_id' => (int) $role->assignment_id,
                'group_id' => (int) $role->group_id];
        }

        $permissionGrants = [];
        foreach ($roles as $role) {
            $rolePermissions = DB::table('role_has_permissions as rp')
                ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('rp.role_id', $role['id'])
                ->where(function ($scope) use ($tenant, $role): void {
                    $scope->where(fn ($q) => $q->where('p.scope', 'tenant')->where(fn ($tenantScope) => $tenantScope->where('p.tenant_id', $tenant->id)->orWhereNull('p.tenant_id')));
                    if (!empty($role['application_id'])) {
                        $scope->orWhere(fn ($q) => $q->where('p.scope', 'application')->where('p.application_id', $role['application_id']));
                    }
                })
                ->where('p.is_active', true)->whereNull('p.deleted_at')
                ->select('p.id', 'p.slug', 'p.name_am', 'p.name_en')->get();
            foreach ($rolePermissions as $permission) {
                $permissionGrants[] = $this->grant($permission, 'role', $role['source_id'], $role['id']);
            }
        }

        $direct = DB::table('scoped_permission_assignments as a')
            ->join('permissions as p', 'p.id', '=', 'a.permission_id')
            ->where('a.tenant_id', $tenant->id)->where('a.subject_type', 'user')->where('a.subject_id', $user->id)
            ->where('a.scope_type', 'tenant')->where('a.status', 'active')->whereNull('a.revoked_at')->where('a.valid_from', '<=', $now)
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
            ->where('gm.status', 'active')->whereNull('gm.revoked_at')->where('a.scope_type', 'tenant')->where('a.status', 'active')->whereNull('a.revoked_at')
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
            ->where('a.tenant_id', $tenant->id)->where('a.assignment_type', 'permission')->where('a.status', 'active')->whereNull('a.revoked_at')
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
