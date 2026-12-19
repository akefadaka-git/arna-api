<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;

/**
 * Evaluates configured row/data scopes after the ordinary action permission.
 * Role subjects are resolved only from effective first-class lifecycle
 * assignments; legacy pivot membership alone never grants a data scope.
 */
final class DataScopePolicyResolver
{
    /**
     * @param array{
     *   record_tenant_id?: int|string|null,
     *   record_owner_id?: int|string|null,
     *   assigned_user_id?: int|string|null,
     *   user_department_id?: int|string|null,
     *   record_department_id?: int|string|null,
     *   user_organization_unit_id?: int|string|null,
     *   record_organization_unit_id?: int|string|null
     * } $context
     */
    public function allows(User $user, string $permissionSlug, int $tenantId, array $context): bool
    {
        return $this->decision($user, $permissionSlug, $tenantId, $context) === DataScopeDecision::ALLOW;
    }

    /** @param array<string, int|string|null> $context */
    public function decision(User $user, string $permissionSlug, int $tenantId, array $context): DataScopeDecision
    {
        if (!$user->is_active || (int) ($context['record_tenant_id'] ?? 0) !== $tenantId
            || !$this->hasActiveMembership($user, $tenantId)) {
            return DataScopeDecision::DENY;
        }
        $policies = $this->applicablePolicies($user, $permissionSlug, $tenantId);
        if ($policies->isEmpty()) {
            return DataScopeDecision::NOT_CONFIGURED;
        }
        $matches = $policies->filter(fn ($policy): bool => $this->scopeMatches($policy->scope, $user, $context));
        if ($matches->contains(fn ($policy): bool => $policy->effect === 'deny')) {
            return DataScopeDecision::DENY;
        }
        return $matches->contains(fn ($policy): bool => $policy->effect === 'allow')
            ? DataScopeDecision::ALLOW : DataScopeDecision::DENY;
    }

    /**
     * Apply supported task scopes in SQL before pagination and limits. Task rows
     * have owner/assignee fields only; department and organization scopes do not
     * match this resource until those dimensions exist on the task model.
     */
    public function applyTaskQuery(Builder $query, User $user, string $permissionSlug, int $tenantId): DataScopeDecision
    {
        if (!$user->is_active || !$this->hasActiveMembership($user, $tenantId)) {
            $query->whereRaw('1 = 0');
            return DataScopeDecision::DENY;
        }
        $policies = $this->applicablePolicies($user, $permissionSlug, $tenantId);
        if ($policies->isEmpty()) {
            return DataScopeDecision::NOT_CONFIGURED;
        }
        $allows = $policies->where('effect', 'allow')->values();
        $denies = $policies->where('effect', 'deny')->values();
        if ($allows->isEmpty()) {
            $query->whereRaw('1 = 0');
            return DataScopeDecision::DENY;
        }
        $query->where(function (Builder $scopeQuery) use ($allows, $user): void {
            $this->whereTaskScopes($scopeQuery, $allows->pluck('scope')->all(), $user);
        });
        if ($denies->isNotEmpty()) {
            $this->excludeTaskScopes($query, $denies->pluck('scope')->all(), $user);
        }
        return DataScopeDecision::ALLOW;
    }

    private function hasActiveMembership(User $user, int $tenantId): bool
    {
        return DB::table('tenant_memberships')->where('user_id', $user->id)
            ->where('tenant_id', $tenantId)->where('status', 'active')->exists();
    }

    private function applicablePolicies(User $user, string $permissionSlug, int $tenantId): Collection
    {
        $permission = DB::table('permissions')->where('slug', $permissionSlug)
            ->where('is_active', true)->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $tenantId))
            ->first(['id', 'application_id']);
        if ($permission === null) {
            return collect();
        }
        $roleIds = $this->effectiveTenantRoleIds(
            $user, $tenantId,
            $permission->application_id === null ? null : (int) $permission->application_id
        );
        return DB::table('access_data_scope_policies')
            ->where('permission_id', $permission->id)
            ->where('tenant_id', $tenantId)
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where(function ($q) use ($user, $roleIds): void {
                $q->where(fn ($u) => $u->where('subject_type', 'user')->where('subject_id', $user->id));
                if ($roleIds !== []) {
                    $q->orWhere(fn ($r) => $r->where('subject_type', 'role')->whereIn('subject_id', $roleIds));
                }
            })->get();
    }

    /** @param list<string> $scopes */
    private function excludeTaskScopes(Builder $query, array $scopes, User $user): void
    {
        foreach (array_unique($scopes) as $scope) {
            if ($scope === 'own') {
                $query->where('tasks.created_by', '!=', $user->getKey());
            } elseif ($scope === 'assigned') {
                $query->where(fn (Builder $q) => $q->whereNull('tasks.assigned_to_user_id')
                    ->orWhere('tasks.assigned_to_user_id', '!=', $user->getKey()));
            } elseif ($scope === 'tenant') {
                $query->whereRaw('1 = 0');
            }
        }
    }

    /** @param list<string> $scopes */
    private function whereTaskScopes(Builder $query, array $scopes, User $user): void
    {
        $supported = array_values(array_intersect($scopes, ['own', 'assigned', 'tenant']));
        if ($supported === []) {
            $query->whereRaw('1 = 0');
            return;
        }
        $query->where(function (Builder $matches) use ($supported, $user): void {
            foreach ($supported as $scope) {
                if ($scope === 'own') {
                    $matches->orWhere('tasks.created_by', $user->getKey());
                } elseif ($scope === 'assigned') {
                    $matches->orWhere('tasks.assigned_to_user_id', $user->getKey());
                } else {
                    $matches->orWhereRaw('1 = 1');
                }
            }
        });
    }

    /**
     * The child lifecycle row is authoritative. The pivot join merely confirms
     * that its canonical membership row still exists and has not been revoked.
     *
     * Tenant-scoped data policies deliberately require an assignment explicitly
     * bound to this tenant; platform-only assignments do not silently become
     * tenant data-scope grants.
     *
     * @return list<int>
     */
    private function effectiveTenantRoleIds(User $user, int $tenantId, ?int $permissionApplicationId): array
    {
        $query = DB::table('user_role_assignments as ura')
            ->join('user_has_roles as ur', function ($join): void {
                $join->on('ur.user_id', '=', 'ura.user_id')
                    ->on('ur.role_id', '=', 'ura.role_id');
            })
            ->join('roles as r', 'r.id', '=', 'ura.role_id')
            ->where('ura.user_id', $user->id)
            ->where('ura.tenant_id', $tenantId)
            ->where('ur.tenant_id', $tenantId)
            ->where('ura.status', 'active')
            ->whereNull('ura.revoked_at')
            ->whereNull('ur.revoked_at')
            ->where('r.is_active', true)
            ->whereNull('r.deleted_at')
            ->where(fn ($q) => $q->whereNull('ura.starts_at')->orWhere('ura.starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ura.expires_at')->orWhere('ura.expires_at', '>', now()))
            ->where(fn ($q) => $q->whereNull('ur.starts_at')->orWhere('ur.starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ur.expires_at')->orWhere('ur.expires_at', '>', now()))
            ->where(fn ($q) => $q->whereNull('r.tenant_id')->orWhere('r.tenant_id', $tenantId))
            ->where(function ($applicationRole): void {
                $applicationRole->where('r.slug', 'platform_admin')
                    ->orWhere('r.scope', '!=', 'application')
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'application')
                        ->whereNotNull('r.application_id')
                        ->whereColumn('ura.application_id', 'r.application_id'));
            })
            ->where(function ($scope): void {
                $scope->where(fn ($q) => $q->where('ura.scope_type', 'tenant')->whereNotNull('ura.tenant_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'application')
                        ->whereNotNull('ura.application_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'department')
                        ->whereNotNull('ura.department_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'financial_entity')
                        ->whereNotNull('ura.financial_entity_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'hr_unit')
                        ->whereNotNull('ura.hr_unit_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'governance_body')
                        ->whereNotNull('ura.governance_body_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'position')
                        ->whereNotNull('ura.position_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'committee')
                        ->whereNotNull('ura.committee_id')->whereNotNull('ura.mandate'));
            })
            ->where(function ($roleScope): void {
                $roleScope->where(fn ($q) => $q->where('r.slug', 'manager')->where('ura.scope_type', 'department'))
                    ->orWhere(fn ($q) => $q->whereIn('r.slug', ['finance_manager', 'cfo', 'cashier'])
                        ->where('ura.scope_type', 'financial_entity'))
                    ->orWhere(fn ($q) => $q->where('r.slug', 'hr_manager')->where('ura.scope_type', 'hr_unit'))
                    ->orWhere(fn ($q) => $q->where('r.slug', 'committee')->where('ura.scope_type', 'committee'))
                    ->orWhere(fn ($q) => $q->whereNotIn('r.slug', [
                        'super_admin', 'platform_admin', 'manager', 'finance_manager',
                        'cfo', 'cashier', 'hr_manager', 'committee',
                    ])->whereColumn('ura.scope_type', 'r.scope'));
            })
            ->where(function ($mandate): void {
                $now = now()->toIso8601String();
                $mandate->where('ura.scope_type', '!=', 'committee')
                    ->orWhere(fn ($q) => $q->whereNotNull('ura.mandate->authority')
                        ->where('ura.mandate->authority', '!=', '')
                        ->whereNotNull('ura.mandate->starts_at')
                        ->where('ura.mandate->starts_at', '<=', $now)
                        ->whereNotNull('ura.mandate->ends_at')
                        ->where('ura.mandate->ends_at', '>', $now));
            });

        if ($permissionApplicationId !== null) {
            $query->where(function ($application) use ($permissionApplicationId): void {
                $application->whereNull('ura.application_id')
                    ->orWhere('ura.application_id', $permissionApplicationId);
            });
        }

        return $query->distinct()->pluck('ura.role_id')
            ->map(fn ($id): int => (int) $id)->all();
    }

    private function scopeMatches(string $scope, User $user, array $context): bool
    {
        return match ($scope) {
            'own' => isset($context['record_owner_id'])
                && (int) $context['record_owner_id'] === (int) $user->id,
            'assigned' => isset($context['assigned_user_id'])
                && (int) $context['assigned_user_id'] === (int) $user->id,
            'department' => isset($context['user_department_id'], $context['record_department_id'])
                && (int) $context['user_department_id'] === (int) $context['record_department_id'],
            'tenant' => isset($context['record_tenant_id']),
            'organization' => isset($context['user_organization_unit_id'], $context['record_organization_unit_id'])
                && (int) $context['user_organization_unit_id'] === (int) $context['record_organization_unit_id'],
            default => false,
        };
    }
}
