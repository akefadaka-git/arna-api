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

        // Explicit user denials take precedence over all ordinary grants.
        if (Schema::hasTable('user_permission_overrides')) {
            $override = DB::table('user_permission_overrides')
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
                })
                ->orderByDesc('id')
                ->first();

            if ($override && $override->effect === 'deny') {
                return false;
            }

            if ($override && $override->effect === 'allow') {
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

        $roleGrant = DB::table('user_has_roles as ur')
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
            ->exists();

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
