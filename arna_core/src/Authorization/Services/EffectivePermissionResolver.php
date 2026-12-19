<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Auth\Models\User;

/**
 * Resolves role grants and auditable user allow/deny overrides.
 * Mandatory tenant and ownership policies remain separate and non-overridable.
 */
final class EffectivePermissionResolver
{
    /**
     * Return the active user-override decision for an otherwise valid permission.
     * Null means no applicable override exists; false is an explicit deny.
     */
    public function overrideDecision(
        string $permissionSlug,
        User $user,
        int|string|null $tenantId = null,
        ?int $applicationId = null
    ): ?bool {
        if (!Schema::hasTable('user_permission_overrides')) {
            return null;
        }

        $permission = DB::table('permissions')
            ->where('slug', $permissionSlug)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->first();

        if (!$permission
            || ($permission->tenant_id !== null
                && ($tenantId === null || (string) $permission->tenant_id !== (string) $tenantId))
            || ($permission->application_id !== null
                && ($applicationId === null || (int) $permission->application_id !== $applicationId))) {
            return null;
        }

        $active = DB::table('user_permission_overrides')
            ->where('user_id', $user->id)
            ->where('permission_id', $permission->id)
            ->whereNull('revoked_at')
            ->where(function ($query) use ($tenantId): void {
                if ($tenantId === null) {
                    $query->whereNull('tenant_id');
                } else {
                    $query->whereNull('tenant_id')->orWhere('tenant_id', $tenantId);
                }
            })
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));

        if ((clone $active)->where('effect', 'deny')->exists()) {
            return false;
        }

        if ((clone $active)->where('effect', 'allow')->exists()) {
            return true;
        }

        return null;
    }

    public function allows(
        string $permissionSlug,
        ?User $user = null,
        int|string|null $tenantId = null,
        ?string $applicationSlug = null
    ): bool {
        $user ??= auth()->user();

        if (!$user || !$user->is_active || ! $this->tenantMembershipIsActive($user, $tenantId)) {
            return false;
        }

        $permission = DB::table('permissions')
            ->where('slug', $permissionSlug)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->first();

        if (!$permission) {
            return false;
        }

        if ($permission->tenant_id !== null
            && ($tenantId === null || (int) $permission->tenant_id !== (int) $tenantId)) {
            return false;
        }

        if ($applicationSlug !== null && $permission->application_id !== null) {
            $applicationId = DB::table('platform_applications')
                ->where('slug', $applicationSlug)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->value('id');

            if (!$applicationId || (int) $permission->application_id !== (int) $applicationId) {
                return false;
            }
        }

        // A denial is absolute among user overrides, independent of insertion order.
        if (Schema::hasTable('user_permission_overrides')) {
            $activeOverrides = DB::table('user_permission_overrides')
                ->where('user_id', $user->id)
                ->where('permission_id', $permission->id)
                ->whereNull('revoked_at')
                ->where(function ($query) use ($tenantId): void {
                    if ($tenantId === null) {
                        $query->whereNull('tenant_id');
                    } else {
                        $query->whereNull('tenant_id')->orWhere('tenant_id', $tenantId);
                    }
                })
                ->where(function ($query): void {
                    $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
                })
                ->where(function ($query): void {
                    $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
                });

            if ((clone $activeOverrides)->where('effect', 'deny')->exists()) {
                return false;
            }

            if ((clone $activeOverrides)->where('effect', 'allow')->exists()) {
                return true;
            }
        }

        $directGrant = DB::table('user_has_permissions')
            ->where('user_id', $user->id)
            ->where('permission_id', $permission->id)
            ->exists();

        if ($directGrant) {
            return true;
        }

        $applicationId = $applicationSlug === null ? null : DB::table('platform_applications')
            ->where('slug', $applicationSlug)->where('is_active', true)->whereNull('deleted_at')->value('id');

        $roleGrant = Schema::hasTable('user_role_assignments')
            ? DB::table('user_has_roles as ur')
            ->join('user_role_assignments as ura', function ($join): void {
                $join->on('ura.user_id', '=', 'ur.user_id')->on('ura.role_id', '=', 'ur.role_id');
            })
            ->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->join('role_has_permissions as rhp', 'rhp.role_id', '=', 'r.id')
            ->where('ur.user_id', $user->id)
            ->where('rhp.permission_id', $permission->id)
            ->where('r.is_active', true)
            ->whereNull('r.deleted_at')
            ->when($applicationId !== null, function ($query) use ($applicationId): void {
                $query->where(function ($scope) use ($applicationId): void {
                    $scope->whereNull('r.application_id')->orWhere('r.application_id', $applicationId);
                });
            })
            ->where(function ($query) use ($tenantId): void {
                if ($tenantId === null) {
                    $query->whereNull('r.tenant_id')->whereNull('ur.tenant_id');
                } else {
                    $query->where(function ($scope) use ($tenantId): void {
                        $scope->whereNull('r.tenant_id')->orWhere('r.tenant_id', $tenantId);
                    })->where(function ($scope) use ($tenantId): void {
                        $scope->whereNull('ur.tenant_id')->orWhere('ur.tenant_id', $tenantId);
                    });
                }
            })
            ->where(function ($query): void {
                $query->whereNull('ur.starts_at')->orWhere('ur.starts_at', '<=', now());
            })
            ->where(function ($query): void {
                $query->whereNull('ur.expires_at')->orWhere('ur.expires_at', '>', now());
            })
            ->whereNull('ur.revoked_at')
            ->where('ura.status', 'active')
            ->whereNull('ura.revoked_at')
            ->where(fn ($q) => $q->whereNull('ura.starts_at')->orWhere('ura.starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ura.expires_at')->orWhere('ura.expires_at', '>', now()))
            ->where(function ($scope): void {
                $scope->where(fn ($q) => $q->where('ura.scope_type', 'platform')->whereNull('ura.tenant_id')->whereNull('ura.application_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'tenant')->whereNotNull('ura.tenant_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'application')->whereNotNull('ura.application_id')->where(function ($tenant) {
                        $tenant->where('r.slug', 'platform_admin')->orWhereNotNull('ura.tenant_id');
                    }))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'department')->whereNotNull('ura.tenant_id')->whereNotNull('ura.department_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'financial_entity')->whereNotNull('ura.tenant_id')->whereNotNull('ura.financial_entity_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'hr_unit')->whereNotNull('ura.tenant_id')->whereNotNull('ura.hr_unit_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'governance_body')->whereNotNull('ura.tenant_id')->whereNotNull('ura.governance_body_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'position')->whereNotNull('ura.tenant_id')->whereNotNull('ura.position_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'committee')->whereNotNull('ura.tenant_id')->whereNotNull('ura.committee_id')->whereNotNull('ura.mandate'));
            })
            ->where(function ($scope): void {
                $scope->where(fn ($q) => $q->where('r.slug', 'super_admin')->where('ura.scope_type', 'platform'))
                    ->orWhere(fn ($q) => $q->where('r.slug', 'platform_admin')->where('ura.scope_type', 'application'))
                    ->orWhere(fn ($q) => $q->where('r.slug', 'manager')->where('ura.scope_type', 'department'))
                    ->orWhere(fn ($q) => $q->whereIn('r.slug', ['finance_manager', 'cfo', 'cashier'])->where('ura.scope_type', 'financial_entity'))
                    ->orWhere(fn ($q) => $q->where('r.slug', 'hr_manager')->where('ura.scope_type', 'hr_unit'))
                    ->orWhere(fn ($q) => $q->where('r.slug', 'committee')->where('ura.scope_type', 'committee'))
                    ->orWhere(fn ($q) => $q->whereNotIn('r.slug', ['super_admin', 'platform_admin', 'manager', 'finance_manager', 'cfo', 'cashier', 'hr_manager', 'committee'])
                        ->whereColumn('ura.scope_type', 'r.scope'));
            })
            ->exists()
            : false;

        return $directGrant || $roleGrant;
    }

    private function tenantMembershipIsActive(User $user, int|string|null $tenantId): bool
    {
        if ($tenantId === null) {
            return true;
        }

        return DB::table('tenant_memberships')
            ->where('user_id', $user->id)
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->exists();
    }
}
