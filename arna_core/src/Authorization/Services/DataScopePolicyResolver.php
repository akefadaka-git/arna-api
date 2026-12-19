<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Services;

use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;

/**
 * Evaluates configured row/data scopes after the ordinary action permission.
 * Callers must supply record attributes loaded from trusted server-side models,
 * never from untrusted request fields.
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
    public function allows(
        User $user,
        string $permissionSlug,
        int $tenantId,
        array $context
    ): bool {
        if (!$user->is_active || (int) ($context['record_tenant_id'] ?? 0) !== $tenantId) {
            return false;
        }

        $membership = DB::table('tenant_memberships')->where('user_id', $user->id)
            ->where('tenant_id', $tenantId)->where('status', 'active')->exists();
        if (!$membership) {
            return false;
        }

        $permission = DB::table('permissions')->where('slug', $permissionSlug)
            ->where('is_active', true)->whereNull('deleted_at')->first();
        if (!$permission) {
            return false;
        }
        $permissionId = (int) $permission->id;
        if ($permission->tenant_id !== null && (int) $permission->tenant_id !== $tenantId) {
            return false;
        }

        $roleIds = DB::table('user_role_assignments as ura')
            ->join('roles as r', 'r.id', '=', 'ura.role_id')
            ->where('ura.user_id', $user->id)
            ->where('ura.status', 'active')
            ->whereNull('ura.revoked_at')
            ->where('r.is_active', true)->whereNull('r.deleted_at')
            ->where(function ($q) use ($tenantId): void {
                $q->whereNull('r.tenant_id')->orWhere('r.tenant_id', $tenantId);
            })
            ->where(function ($q) use ($tenantId): void {
                $q->whereNull('ura.tenant_id')->orWhere('ura.tenant_id', $tenantId);
            })
            ->where(function ($q): void {
                $q->whereNull('ura.starts_at')->orWhere('ura.starts_at', '<=', now());
            })
            ->where(function ($q): void {
                $q->whereNull('ura.expires_at')->orWhere('ura.expires_at', '>', now());
            })
            ->where(function ($scope): void {
                $scope->where(fn ($q) => $q->where('r.slug', 'super_admin')->where('ura.scope_type', 'platform')
                        ->whereNull('ura.tenant_id')->whereNull('ura.application_id'))
                    ->orWhere(fn ($q) => $q->where('r.slug', 'platform_admin')->where('ura.scope_type', 'application')
                        ->whereNotNull('ura.application_id')->whereNull('ura.tenant_id'))
                    ->orWhere(fn ($q) => $q->where('r.slug', 'manager')->where('ura.scope_type', 'department')
                        ->whereNotNull('ura.department_id')->whereNotNull('ura.tenant_id'))
                    ->orWhere(fn ($q) => $q->whereIn('r.slug', ['finance_manager', 'cashier'])->where('ura.scope_type', 'financial_entity')
                        ->whereNotNull('ura.financial_entity_id')->whereNotNull('ura.tenant_id'))
                    ->orWhere(fn ($q) => $q->where('r.slug', 'hr_manager')->where('ura.scope_type', 'hr_unit')
                        ->whereNotNull('ura.hr_unit_id')->whereNotNull('ura.tenant_id'))
                    ->orWhere(fn ($q) => $q->where('r.slug', 'committee')->where('ura.scope_type', 'committee')
                        ->whereNotNull('ura.committee_id')->whereNotNull('ura.tenant_id')->whereNotNull('ura.mandate'))
                    ->orWhere(fn ($q) => $q->whereNotIn('r.slug', ['super_admin', 'platform_admin', 'manager', 'finance_manager', 'cashier', 'hr_manager', 'committee'])
                        ->whereColumn('ura.scope_type', 'r.scope')
                        ->where(function ($validScope): void {
                            $validScope->where(fn ($tenant) => $tenant->where('r.scope', 'tenant')->whereNotNull('ura.tenant_id'))
                                ->orWhere(fn ($application) => $application->where('r.scope', 'application')
                                    ->whereNotNull('ura.tenant_id')->whereNotNull('ura.application_id'))
                                ->orWhere(fn ($platform) => $platform->where('r.scope', 'platform')
                                    ->whereNull('ura.tenant_id')->whereNull('ura.application_id'));
                        }));
            })
            ->where(function ($q): void {
                $now = now()->toIso8601String();
                $q->where('ura.scope_type', '!=', 'committee')
                    ->orWhere(function ($mandate) use ($now): void {
                        $mandate->whereNotNull('ura.mandate->authority')
                            ->where('ura.mandate->authority', '!=', '')
                            ->whereNotNull('ura.mandate->starts_at')
                            ->where('ura.mandate->starts_at', '<=', $now)
                            ->whereNotNull('ura.mandate->ends_at')
                            ->where('ura.mandate->ends_at', '>', $now);
                    });
            })
            ->when($permission->application_id !== null, function ($q) use ($permission): void {
                $q->where(function ($appScope) use ($permission): void {
                    $appScope->where(function ($nonPlatform) use ($permission): void {
                        $nonPlatform->where('r.slug', '!=', 'platform_admin')
                            ->where(function ($app) use ($permission): void {
                                $app->whereNull('ura.application_id')
                                    ->orWhere('ura.application_id', $permission->application_id);
                            });
                    })->orWhere(function ($platform) use ($permission): void {
                        $platform->where('r.slug', 'platform_admin')
                            ->where('ura.application_id', $permission->application_id);
                    });
                });
            })
            ->where(function ($q) use ($permission): void {
                if ($permission->application_id === null) {
                    $q->where('r.slug', '!=', 'platform_admin');
                }
            })
            ->pluck('r.id')->map(fn ($id): int => (int) $id)->unique()->values()->all();

        $policies = DB::table('access_data_scope_policies')
            ->where('permission_id', $permissionId)
            ->where('tenant_id', $tenantId)
            ->whereNull('revoked_at')
            ->where(function ($q): void {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($q): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->where(function ($q) use ($user, $roleIds): void {
                $q->where(function ($userQuery) use ($user): void {
                    $userQuery->where('subject_type', 'user')->where('subject_id', $user->id);
                });
                if ($roleIds !== []) {
                    $q->orWhere(function ($roleQuery) use ($roleIds): void {
                        $roleQuery->where('subject_type', 'role')->whereIn('subject_id', $roleIds);
                    });
                }
            })
            ->get();

        $matches = $policies->filter(fn ($policy): bool => $this->scopeMatches($policy->scope, $user, $context));

        if ($matches->contains(fn ($policy): bool => $policy->effect === 'deny')) {
            return false;
        }

        return $matches->contains(fn ($policy): bool => $policy->effect === 'allow');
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
