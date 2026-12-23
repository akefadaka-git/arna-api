<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantEffectiveAccessResolver;

/**
 * Owner-frozen audience boundary for the ARNA Executive Overview.
 *
 * CEO and President are tenant roles and must come from the tenant assignment
 * ledger. Finance Manager remains an application-scoped role bound to the
 * current tenant and the Finance application.
 */
final class ExecutiveOverviewAccessPolicy
{
    /** @var list<string> */
    public const ROLE_SLUGS = ['ceo', 'president', 'finance_manager'];

    public function allows(User $user, int $tenantId): bool
    {
        $tenantContext = app(TenantContextService::class);
        if (! $tenantContext->hasTenant() || (int) $tenantContext->getTenantId() !== $tenantId) {
            return false;
        }

        $access = app(TenantEffectiveAccessResolver::class)->resolveForCurrentTenant($user);
        $approvedTenantRoleIds = collect($access['roles'])
            ->filter(static fn (array $role): bool => in_array($role['slug'], ['ceo', 'president'], true))
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id);

        $tenantRolePermission = $approvedTenantRoleIds->isNotEmpty()
            && collect($access['permissions'])->contains(
                static function (array $permission) use ($approvedTenantRoleIds): bool {
                    if ($permission['slug'] !== 'dashboard.executive.view') {
                        return false;
                    }

                    return collect($permission['sources'])->contains(
                        static fn (array $source): bool => $source['type'] === 'role'
                            && $source['role_id'] !== null
                            && $approvedTenantRoleIds->contains((int) $source['role_id'])
                    );
                }
            );

        if ($tenantRolePermission) {
            return true;
        }

        // Finance Manager is application-scoped rather than a tenant role.
        // Its role must still be explicitly bound to this tenant and Finance.
        return $user->roles()
            ->where('roles.is_active', true)
            ->where('roles.scope', 'application')
            ->where('roles.tenant_id', $tenantId)
            ->where('roles.slug', 'finance_manager')
            ->whereHas('application', static fn ($application) => $application
                ->where('slug', 'finance')
                ->where('is_active', true))
            ->whereHas('permissions', static function ($permissionQuery) use ($tenantId): void {
                $permissionQuery
                    ->where('permissions.slug', 'dashboard.executive.view')
                    ->where('permissions.scope', 'tenant')
                    ->where('permissions.is_active', true)
                    ->where(function ($tenantScope) use ($tenantId): void {
                        $tenantScope->whereNull('permissions.tenant_id')
                            ->orWhere('permissions.tenant_id', $tenantId);
                    });
            })
            ->exists();
    }
}
