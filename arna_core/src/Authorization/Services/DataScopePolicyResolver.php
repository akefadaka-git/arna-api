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

        $permissionId = DB::table('permissions')->where('slug', $permissionSlug)
            ->where('is_active', true)->whereNull('deleted_at')->value('id');
        if (!$permissionId) {
            return false;
        }
        $permissionTenantId = DB::table('permissions')->where('id', $permissionId)->value('tenant_id');
        if ($permissionTenantId !== null && (int) $permissionTenantId !== $tenantId) {
            return false;
        }

        $roleIds = DB::table('user_has_roles as ur')
            ->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->where('ur.user_id', $user->id)
            ->where('r.is_active', true)->whereNull('r.deleted_at')
            ->where(function ($q) use ($tenantId): void {
                $q->whereNull('r.tenant_id')->orWhere('r.tenant_id', $tenantId);
            })
            ->whereNull('ur.revoked_at')
            ->where(function ($q) use ($tenantId): void {
                $q->whereNull('ur.tenant_id')->orWhere('ur.tenant_id', $tenantId);
            })
            ->where(function ($q): void {
                $q->whereNull('ur.starts_at')->orWhere('ur.starts_at', '<=', now());
            })
            ->where(function ($q): void {
                $q->whereNull('ur.expires_at')->orWhere('ur.expires_at', '>', now());
            })
            ->pluck('r.id')->map(fn ($id): int => (int) $id)->all();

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
