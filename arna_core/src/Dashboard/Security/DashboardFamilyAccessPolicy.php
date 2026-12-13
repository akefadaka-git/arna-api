<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Security;

use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardPermissionGate;
use MaaleArna\Arna\Core\Exceptions\TenantException;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;

final class DashboardFamilyAccessPolicy
{
    public function __construct(
        private readonly DashboardPermissionGate $permissions,
        private readonly TenantContextService $tenantContext,
    ) {}

    public function visibleWidgets(User $user, array $manifest, bool $strictTenant = false): array
    {
        $tenant = $this->tenantContext->getTenant();
        $tenantId = $tenant?->id !== null ? (int) $tenant->id : null;
        if ($tenantId === null) {
            if ($strictTenant) throw TenantException::required();
            return [];
        }

        // Gate 1: active membership, approved family audience and family entry permission.
        if (!$user->activeTenants()->where('tenants.id', $tenantId)->exists()) {
            if ($strictTenant) throw TenantException::accessDenied();
            return [];
        }

        $familyAudience = $user->roles()
            ->where('roles.is_active', true)
            ->where('roles.tenant_id', $tenantId)
            ->whereIn('roles.slug', $manifest['audiences'])
            ->exists();

        if (!$familyAudience || !$this->permissions->hasTenantPermission(
            $manifest['entry_permission'],
            $user,
            $tenantId,
        )) {
            return [];
        }

        // Gate 2: each widget's own audience, scope and domain permission.
        $visible = [];
        foreach ($manifest['widgets'] as $widget) {
            $scope = $widget['scope'];
            if ($scope['legal_entity'] === 'required' || $scope['currency'] === 'required') {
                // Until trusted server-side entity/currency resolvers exist, fail closed.
                continue;
            }

            $widgetTenantId = null;
            if ($scope['tenant'] === 'required') {
                $widgetTenantId = $tenantId;
                $audience = $user->roles()
                    ->where('roles.is_active', true)
                    ->where('roles.tenant_id', $tenantId)
                    ->whereIn('roles.slug', $widget['audiences'])
                    ->exists();
                $allowed = $audience && $this->permissions->hasTenantPermission(
                    $widget['permission'],
                    $user,
                    $tenantId,
                );
            } else {
                $audience = $user->roles()
                    ->where('roles.is_active', true)
                    ->whereNull('roles.tenant_id')
                    ->whereIn('roles.slug', $widget['audiences'])
                    ->exists();
                $allowed = $audience && $this->permissions->hasPlatformPermission(
                    $widget['permission'],
                    $user,
                );
            }

            if ($allowed) {
                $visible[] = ['definition' => $widget, 'tenant_id' => $widgetTenantId];
            }
        }

        if ($strictTenant && $visible === []) {
            // Do not disclose whether the family exists or which widgets are private.
            throw TenantException::accessDenied();
        }

        return $visible;
    }
}
